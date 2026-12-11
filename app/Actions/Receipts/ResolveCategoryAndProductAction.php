<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\DTOs\ParsedReceiptItemData;
use App\DTOs\ResolvedReceiptItemData;
use App\Enums\CategoryScope;
use App\Enums\InvoiceType;
use App\Models\Product;
use App\Models\ProductAlias;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Đối chiếu một dòng hàng trên hóa đơn với danh mục nhóm hàng, sản phẩm và bảng tên viết tắt (alias).
 * Hỗ trợ chế độ chỉ đọc (khi quét) và chế độ lưu tự động (khi người dùng bấm xác nhận lưu bill).
 */
final class ResolveCategoryAndProductAction
{
    /** Bộ nhớ đệm tạm danh sách alias trong phạm vi một request/hóa đơn để tránh truy vấn lặp khi đối chiếu mờ nhiều dòng hàng. */
    /** @var Collection<int, ProductAlias>|null */
    private ?Collection $aliasPool = null;

    /**
     * Tìm sản phẩm & nhóm hàng phù hợp theo thứ tự ưu tiên:
     * 1. Sản phẩm người dùng chọn tay -> 2. Khớp alias (chính xác / mờ) -> 3. Khớp slug/tên sản phẩm -> 4. Gợi ý hoặc tự tạo mới.
     */
    public function resolve(ParsedReceiptItemData $item, ?string $supplierName, InvoiceType $type, bool $persist = false, ?int $sourceInvoiceId = null): ResolvedReceiptItemData
    {
        // 1. Ưu tiên cao nhất: sản phẩm người dùng đã chọn thủ công trên màn hình Review
        if ($item->selectedProductId !== null) {
            $selected = Product::query()->findOrFail($item->selectedProductId);
            if ($persist) {
                $this->saveAlias($item, $supplierName, $selected, true);
            }

            return $this->matched($item, $selected, 'selected');
        }

        // 2. Tra cứu theo bảng alias (khớp chính xác hoặc gần đúng OCR), bỏ qua nếu người dùng cố tình đổi nhóm hàng
        $key = $this->key($item->rawName);
        $supplierKey = $this->key($supplierName ?? '');
        $alias = $item->selectedCategoryId === null ? $this->findAlias($key, $supplierKey) : null;
        if ($alias !== null) {
            if ($persist && $alias->normalized_key !== $key) {
                $this->saveAlias($item, $supplierName, $alias->product);
            }

            return $this->matched($item, $alias->product, 'alias');
        }

        // 3. Tra cứu sản phẩm chuẩn hiện có theo slug hoặc tên không phân biệt hoa thường
        $slug = Str::slug($item->normalizedName);
        $productQuery = Product::query();
        if ($item->selectedCategoryId !== null) {
            $productQuery->where('category_id', $item->selectedCategoryId);
        }
        $product = (clone $productQuery)->where('slug', $slug)->first();
        if ($product === null) {
            $product = (clone $productQuery)->whereRaw('LOWER(name) = ?', [mb_strtolower($item->normalizedName)])->first();
        }
        if ($product !== null) {
            if ($persist) {
                $this->saveAlias($item, $supplierName, $product, $item->selectedCategoryId !== null);
            }

            return $this->matched($item, $product, 'product');
        }

        // 4. Tìm hoặc tự động tạo nhóm hàng (category) mới khi ở chế độ lưu ($persist = true)
        $categoryName = $item->categoryName ?? 'Chưa phân loại';
        $categorySlug = Str::slug($item->categorySlug ?: $categoryName) ?: 'chua-phan-loai';
        $category = $item->selectedCategoryId !== null
            ? ProductCategory::query()->findOrFail($item->selectedCategoryId)
            : ProductCategory::query()->where('slug', $categorySlug)->first();
        if ($category === null) {
            $category = ProductCategory::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($categoryName)])->first();
        }
        $isNewCategory = $category === null;
        if ($persist && $category === null) {
            $category = $this->createOrReuseOnDuplicate(
                fn (): ProductCategory => ProductCategory::query()->create([
                    'slug' => $categorySlug,
                    'name' => $categoryName,
                    'scope' => $type === InvoiceType::Buy ? CategoryScope::Buy : CategoryScope::Sell,
                    'is_auto_created' => true,
                ]),
                fn (): ?ProductCategory => ProductCategory::query()->where('slug', $categorySlug)->sharedLock()->first(),
            );
        }

        // 5. Tự động tạo sản phẩm mới kèm alias khi $persist = true (chống trùng slug đồng thời giữa nhiều người dùng)
        $productName = $item->normalizedName;
        if ($persist && $category !== null) {
            $productSlug = $slug ?: 'san-pham-'.substr(sha1($productName), 0, 10);
            $existing = Product::query()->where('slug', $productSlug)->first();
            if ($existing !== null && $existing->category_id !== $category->id) {
                $productSlug .= '-'.$category->id;
            }
            $product = $this->createProductSafely($category->id, $productSlug, $productName, $item, $sourceInvoiceId);
            $this->saveAlias($item, $supplierName, $product, $item->selectedCategoryId !== null);
        }

        return new ResolvedReceiptItemData($item, $product?->id, $category?->id, $productName,
            $category?->name ?? $categoryName, true, $isNewCategory, 'suggested');
    }

    /**
     * Đóng gói kết quả khi đã khớp được với một sản phẩm có sẵn trong DB.
     */
    private function matched(ParsedReceiptItemData $item, Product $product, string $source): ResolvedReceiptItemData
    {
        $product->loadMissing('category');

        return new ResolvedReceiptItemData($item, $product->id, $product->category_id, $product->name,
            $product->category->name, false, false, $source);
    }

    /**
     * Lưu ánh xạ tên viết tắt trên bill (raw_name) vào sản phẩm chuẩn để các lần quét sau tự nhận diện;
     * an toàn trước race condition khi 2 giao dịch cùng chèn một cặp `(normalized_key, supplier_key)` mới.
     */
    private function saveAlias(ParsedReceiptItemData $item, ?string $supplier, Product $product, bool $force = false): void
    {
        $supplierKey = $this->key($supplier ?? '');
        $identity = ['normalized_key' => $this->key($item->rawName), 'supplier_key' => $supplierKey];
        $values = ['product_id' => $product->id, 'raw_name' => $item->rawName, 'supplier_name' => $supplier];

        $existing = ProductAlias::query()->where($identity)->first();
        if ($existing !== null) {
            if ($force) {
                $existing->update($values);
                $this->aliasPool = null;
            }

            return;
        }

        $this->createOrReuseOnDuplicate(
            fn (): ProductAlias => ProductAlias::query()->create($identity + $values),
            function () use ($identity, $values, $force): ?ProductAlias {
                $concurrent = ProductAlias::query()->where($identity)->sharedLock()->first();
                if ($concurrent !== null && $force) {
                    $concurrent->update($values);
                }

                return $concurrent;
            },
        );
        $this->aliasPool = null;
    }

    /**
     * Tạo mới hoặc tái sử dụng sản phẩm an toàn trước race condition `products.slug`:
     * nếu giao dịch khác vừa tạo đúng slug cho cùng nhóm hàng thì tái sử dụng; nếu khác nhóm thì nối hậu tố `-categoryId`.
     */
    private function createProductSafely(int $categoryId, string $productSlug, string $productName, ParsedReceiptItemData $item, ?int $sourceInvoiceId = null): Product
    {
        $attributes = [
            'category_id' => $categoryId, 'name' => $productName, 'default_unit' => $item->unit,
            'default_tax_rate' => $item->taxRate, 'is_auto_created' => true,
            'source_invoice_id' => $sourceInvoiceId,
        ];

        $existing = Product::query()->where('slug', $productSlug)->first();
        $product = $existing ?? $this->createOrReuseOnDuplicate(
            fn (): Product => Product::query()->create(['slug' => $productSlug] + $attributes),
            fn (): ?Product => Product::query()->where('slug', $productSlug)->sharedLock()->first(),
        );

        if ($product->category_id === $categoryId) {
            return $product;
        }

        $scopedSlug = $productSlug.'-'.$categoryId;
        $existingScoped = Product::query()->where('slug', $scopedSlug)->first();

        return $existingScoped ?? $this->createOrReuseOnDuplicate(
            fn (): Product => Product::query()->create(['slug' => $scopedSlug] + $attributes),
            fn (): ?Product => Product::query()->where('slug', $scopedSlug)->sharedLock()->first(),
        );
    }

    /**
     * Thực thi thao tác chèn bản ghi trong SAVEPOINT và tự khớp lại bản ghi tồn tại nếu đụng độ unique constraint đồng thời.
     *
     * @template T
     *
     * @param  callable(): T  $create
     * @param  callable(): ?T  $findExisting
     * @return T
     */
    private function createOrReuseOnDuplicate(callable $create, callable $findExisting): mixed
    {
        try {
            return DB::transaction($create);
        } catch (UniqueConstraintViolationException|QueryException $exception) {
            if (! $this->isDuplicateKeyException($exception)) {
                throw $exception;
            }

            $existing = $findExisting();
            if ($existing !== null) {
                return $existing;
            }

            throw $exception;
        }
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
     * Tra cứu alias theo khóa chuẩn hóa, ưu tiên alias cùng nhà cung cấp;
     * có cơ chế tìm gần đúng (Levenshtein + tương đồng >= 85%) để khắc phục lỗi OCR lệch 1-2 ký tự.
     */
    private function findAlias(string $key, string $supplierKey): ?ProductAlias
    {
        if ($key === '') {
            return null;
        }

        // 1. Tìm chính xác theo normalized_key (ưu tiên đúng NCC -> alias dùng chung -> NCC khác, eager-load product.category)
        $exact = ProductAlias::query()
            ->with('product.category')
            ->where('normalized_key', $key)
            ->orderByRaw('CASE WHEN supplier_key = ? THEN 0 WHEN supplier_key = ? THEN 1 ELSE 2 END', [$supplierKey, ''])
            ->first();
        if ($exact !== null) {
            return $exact;
        }

        // 2. Tìm mờ dự phòng cho lỗi OCR lệch 1-2 ký tự (tái sử dụng bộ nhớ đệm alias trong cùng phiên hóa đơn để tránh N+1)
        $len = strlen($key);
        if ($len < 6 || $len > 255) {
            return null;
        }
        $maxDistance = $len >= 8 ? 2 : 1;
        $candidates = $this->aliasPool ??= ProductAlias::query()->with('product.category')->get();

        // 3. Chấm điểm từng ứng viên theo khoảng cách Levenshtein, tỷ lệ tương đồng (>= 85%) và độ ưu tiên nhà cung cấp
        $best = null;
        $bestScore = 0.0;
        $bestDistance = $maxDistance + 1;
        $bestSupplierRank = 3;
        foreach ($candidates as $candidate) {
            $candKey = (string) $candidate->normalized_key;
            $candLen = strlen($candKey);
            if ($candLen < 6 || $candLen > 255 || abs($candLen - $len) > $maxDistance) {
                continue;
            }
            $distance = levenshtein($key, $candKey);
            if ($distance > $maxDistance) {
                continue;
            }
            similar_text($key, $candKey, $percent);
            if ($percent < 85.0) {
                continue;
            }
            $supplierRank = $candidate->supplier_key === $supplierKey ? 0 : ($candidate->supplier_key === '' ? 1 : 2);
            $isBetter = $distance < $bestDistance
                || ($distance === $bestDistance && $percent > $bestScore)
                || ($distance === $bestDistance && $percent === $bestScore && $supplierRank < $bestSupplierRank);
            if ($isBetter) {
                $best = $candidate;
                $bestDistance = $distance;
                $bestScore = $percent;
                $bestSupplierRank = $supplierRank;
            }
        }

        return $best;
    }

    /**
     * Chuẩn hóa chuỗi thành khóa tìm kiếm không dấu, chữ thường, bỏ khoảng trắng thừa (tối đa 190 ký tự).
     */
    private function key(string $value): string
    {
        return mb_substr(mb_strtolower(trim(preg_replace('/\s+/u', ' ', Str::ascii($value)) ?? '')), 0, 190);
    }
}
