<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\DTOs\ResolvedSupplierData;
use App\Models\Supplier;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Nhận diện và chuẩn hóa nhà cung cấp (chỉ dùng cho hóa đơn Mua vào - buy).
 * Tự khớp theo thứ tự: chọn tay -> tên/slug -> mã số thuế -> khớp tên gần đúng -> gợi ý/tự tạo mới.
 */
final class ResolveSupplierAction
{
    /**
     * Đối chiếu thông tin nhà cung cấp trích xuất từ bill; khi $persist = true sẽ tạo mới hoặc bổ sung trường còn thiếu.
     */
    public function resolve(
        ?int $selectedSupplierId,
        ?string $name,
        ?string $address,
        ?string $taxId,
        bool $persist = false,
    ): ResolvedSupplierData {
        // 1. Làm sạch và chuẩn hóa tên, địa chỉ, mã số thuế đầu vào
        $cleanName = $this->optional($name, 255);
        $cleanAddress = $this->optional($address, 255);
        $cleanTaxId = $this->optional($taxId, 100);
        $normTax = Supplier::normalizeTaxId($cleanTaxId);

        // 2. Ưu tiên cao nhất: nhà cung cấp người dùng chọn thủ công ở màn hình Review
        if ($selectedSupplierId !== null) {
            $selected = Supplier::query()->findOrFail($selectedSupplierId);
            if ($persist) {
                $this->backfillMissing($selected, $cleanAddress, $cleanTaxId, $normTax);
            }

            return $this->matched($selected, 'selected');
        }

        // 3. Không có cả tên lẫn MST -> không thể định danh nhà cung cấp
        if ($cleanName === null && $normTax === null) {
            return new ResolvedSupplierData(null, null, $cleanAddress, null, false, 'none');
        }

        // 4. Khớp chính xác theo slug hoặc tên nhà cung cấp
        if ($cleanName !== null) {
            $slug = Str::slug($cleanName);
            $byName = ($slug !== '' ? Supplier::query()->where('slug', $slug)->first() : null)
                ?? Supplier::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($cleanName)])->first();
            if ($byName !== null) {
                if ($persist) {
                    $this->backfillMissing($byName, $cleanAddress, $cleanTaxId, $normTax);
                }

                return $this->matched($byName, 'name');
            }
        }

        // 5. Khớp theo mã số thuế đã chuẩn hóa (kết hợp địa chỉ/tên để phân biệt nhiều chi nhánh cùng MST)
        if ($normTax !== null) {
            $byTax = $this->matchByTaxId($normTax, $cleanName, $cleanAddress);
            if ($byTax !== null) {
                if ($persist) {
                    $this->backfillMissing($byTax, $cleanAddress, $cleanTaxId, $normTax);
                }

                return $this->matched($byTax, 'tax_id');
            }
        }

        // 6. Khớp mờ theo tên để khắc phục sai lệch OCR nhỏ (<= 2 ký tự, tương đồng >= 88%)
        if ($cleanName !== null) {
            $fuzzy = $this->fuzzyMatchByName($cleanName);
            if ($fuzzy !== null) {
                if ($persist) {
                    $this->backfillMissing($fuzzy, $cleanAddress, $cleanTaxId, $normTax);
                }

                return $this->matched($fuzzy, 'name');
            }
        }

        // 7. Chưa có trong danh mục -> gợi ý mới (hoặc tự tạo bản ghi kèm chống trùng khóa song song khi $persist = true)
        $targetName = $cleanName ?? ('NCC '.$normTax);
        $supplier = null;
        $isNew = true;
        $source = 'suggested';
        if ($persist) {
            [$supplier, $isNew] = $this->createSupplierSafely($targetName, $cleanAddress, $cleanTaxId, $normTax);
            if (! $isNew) {
                $source = 'name';
            }
        }

        return new ResolvedSupplierData(
            $supplier?->id,
            $supplier?->name ?? $targetName,
            $supplier?->address ?? $cleanAddress,
            $supplier?->tax_id ?? $cleanTaxId,
            $isNew,
            $source,
        );
    }

    /**
     * Tạo nhà cung cấp mới an toàn trước race condition khi nhiều người dùng cùng lưu 1 NCC mới ở cùng mili-giây:
     * dùng SAVEPOINT bắt lỗi trùng khóa `suppliers.slug`, tái sử dụng bản ghi vừa được người khác tạo hoặc tăng hậu tố slug.
     *
     * @return array{0: Supplier, 1: bool} [Supplier, $wasCreated]
     */
    private function createSupplierSafely(string $targetName, ?string $cleanAddress, ?string $cleanTaxId, ?string $normTax): array
    {
        $baseSlug = Str::slug($targetName) ?: 'ncc-'.substr(sha1($targetName), 0, 10);
        $slug = $baseSlug;
        $suffix = 2;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            while (Supplier::query()->where('slug', $slug)->exists()) {
                $slug = mb_substr($baseSlug, 0, 240).'-'.$suffix++;
            }

            try {
                $created = DB::transaction(fn (): Supplier => Supplier::query()->create([
                    'name' => $targetName,
                    'slug' => $slug,
                    'tax_id' => $cleanTaxId,
                    'normalized_tax_id' => $normTax,
                    'address' => $cleanAddress,
                    'is_auto_created' => true,
                    'is_active' => true,
                ]));

                return [$created, true];
            } catch (UniqueConstraintViolationException|QueryException $exception) {
                if (! $this->isDuplicateKeyException($exception)) {
                    throw $exception;
                }

                // Giao dịch khác vừa chèn đúng slug này: dùng sharedLock() để đọc bản ghi mới nhất (tránh snapshot cũ của REPEATABLE READ)
                $concurrent = Supplier::query()->where('slug', $slug)->sharedLock()->first();
                if ($concurrent !== null && $this->isSameSupplier($concurrent, $targetName, $normTax)) {
                    $this->backfillMissing($concurrent, $cleanAddress, $cleanTaxId, $normTax);

                    return [$concurrent, false];
                }

                $slug = mb_substr($baseSlug, 0, 240).'-'.$suffix++;
            }
        }

        // Dự phòng cuối cùng bằng hậu tố ngẫu nhiên ngắn để đảm bảo luôn lưu được
        $fallback = DB::transaction(fn (): Supplier => Supplier::query()->create([
            'name' => $targetName,
            'slug' => mb_substr($baseSlug, 0, 235).'-'.Str::lower(Str::random(6)),
            'tax_id' => $cleanTaxId,
            'normalized_tax_id' => $normTax,
            'address' => $cleanAddress,
            'is_auto_created' => true,
            'is_active' => true,
        ]));

        return [$fallback, true];
    }

    /** Kiểm tra hai nhà cung cấp có cùng thực thể để tái sử dụng khi đụng độ tạo đồng thời hay không. */
    private function isSameSupplier(Supplier $existing, string $targetName, ?string $normTax): bool
    {
        if ($normTax !== null && $existing->normalized_tax_id !== null) {
            return $existing->normalized_tax_id === $normTax;
        }

        return $this->key($existing->name) === $this->key($targetName);
    }

    /** Kiểm tra ngoại lệ CSDL có phải lỗi vi phạm ràng buộc duy nhất (duplicate key) hay không. */
    private function isDuplicateKeyException(\Throwable $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }
        if (! $exception instanceof QueryException) {
            return false;
        }
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return in_array($sqlState, ['23000', '23505'], true) || in_array($driverCode, [1062, 19], true);
    }

    /**
     * Tìm nhà cung cấp có cùng mã số thuế chuẩn hóa, ưu tiên khớp thêm địa chỉ, tên cửa hàng hoặc pháp nhân công ty mẹ.
     */
    private function matchByTaxId(string $normTax, ?string $cleanName, ?string $cleanAddress): ?Supplier
    {
        $candidates = Supplier::query()->where('normalized_tax_id', $normTax)->orderBy('id')->get();
        if ($candidates->isEmpty()) {
            return null;
        }
        $addrKey = $this->key($cleanAddress ?? '');
        $nameKey = $this->key($cleanName ?? '');

        // 1. Ưu tiên khớp ứng viên cùng MST và trùng/bao hàm địa chỉ cửa hàng
        if ($addrKey !== '') {
            foreach ($candidates as $candidate) {
                $candAddr = $this->key($candidate->address ?? '');
                if ($candAddr !== '' && ($candAddr === $addrKey || str_contains($candAddr, $addrKey) || str_contains($addrKey, $candAddr))) {
                    return $candidate;
                }
            }
        }

        // 2. Tiếp theo ưu tiên ứng viên cùng MST và tên gần giống/chứa nhau
        if ($nameKey !== '') {
            foreach ($candidates as $candidate) {
                $candName = $this->key($candidate->name);
                if ($candName !== '' && (str_contains($candName, $nameKey) || str_contains($nameKey, $candName))) {
                    return $candidate;
                }
            }
        }

        // 3. Nếu bill bị mất tiêu đề/địa chỉ hoặc NCC cũ chưa có địa chỉ thì dùng lại NCC có cùng MST
        if ($addrKey === '' || $nameKey === '') {
            return $candidates->first();
        }
        foreach ($candidates as $candidate) {
            if ($this->key($candidate->address ?? '') === '') {
                return $candidate;
            }
        }

        // 4. Trường hợp cùng MST và AI đọc nhầm tên pháp nhân công ty mẹ (GmbH/KG/Stiftung...) ở chân bill
        if ($candidates->count() === 1 && preg_match('/\b(gmbh|kg|ag|ohg|ug|stiftung|co\.)\b/iu', (string) $cleanName)) {
            return $candidates->first();
        }

        return null;
    }

    /**
     * Tìm gần đúng nhà cung cấp theo tên (sai khác tối đa 2 ký tự, tương đồng >= 88%) để tránh tạo trùng khi OCR sai nhẹ.
     */
    private function fuzzyMatchByName(string $cleanName): ?Supplier
    {
        $key = $this->key($cleanName);
        $len = strlen($key);
        if ($len < 6 || $len > 255) {
            return null;
        }
        $best = null;
        $bestScore = 0.0;
        $bestDistance = 3;
        foreach (Supplier::query()->orderBy('id')->get() as $candidate) {
            $candKey = $this->key($candidate->name);
            $candLen = strlen($candKey);
            if ($candLen < 6 || $candLen > 255 || abs($candLen - $len) > 2) {
                continue;
            }
            $distance = levenshtein($key, $candKey);
            if ($distance > 2) {
                continue;
            }
            similar_text($key, $candKey, $percent);
            if ($percent < 88.0) {
                continue;
            }
            if ($distance < $bestDistance || ($distance === $bestDistance && $percent > $bestScore)) {
                $best = $candidate;
                $bestDistance = $distance;
                $bestScore = $percent;
            }
        }

        return $best;
    }

    /**
     * Tự động bổ sung địa chỉ hoặc mã số thuế nếu bản ghi nhà cung cấp hiện tại còn trống.
     */
    private function backfillMissing(Supplier $supplier, ?string $address, ?string $taxId, ?string $normTax): void
    {
        $updates = [];
        if ($supplier->address === null && $address !== null) {
            $updates['address'] = $address;
        }
        if ($supplier->tax_id === null && $taxId !== null) {
            $updates['tax_id'] = $taxId;
            $updates['normalized_tax_id'] = $normTax;
        }
        if ($updates !== []) {
            $supplier->update($updates);
        }
    }

    /**
     * Đóng gói kết quả khi đã khớp được với một nhà cung cấp có sẵn.
     */
    private function matched(Supplier $supplier, string $source): ResolvedSupplierData
    {
        return new ResolvedSupplierData(
            $supplier->id,
            $supplier->name,
            $supplier->address,
            $supplier->tax_id,
            false,
            $source,
        );
    }

    /**
     * Cắt khoảng trắng và giới hạn độ dài chuỗi; trả về null nếu rỗng.
     */
    private function optional(?string $value, int $max): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /**
     * Chuẩn hóa chuỗi thành khóa không dấu viết thường để so khớp.
     */
    private function key(string $value): string
    {
        return mb_substr(mb_strtolower(trim(preg_replace('/\s+/u', ' ', Str::ascii($value)) ?? '')), 0, 190);
    }
}
