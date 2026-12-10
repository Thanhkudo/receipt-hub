<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\InvoiceType;
use App\Models\Restaurant;
use App\Services\Receipts\ReceiptDuplicateDetector;
use App\Services\Receipts\ReceiptMathAudit;
use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use App\Services\Vision\Prompts\ReceiptExtractionPrompt;
use Illuminate\Validation\ValidationException;

/**
 * Thực hiện quét ảnh hóa đơn bằng Vision AI ở chế độ chỉ đọc (chưa ghi vào DB):
 * kiểm tra định dạng/dung lượng ảnh, trích xuất dữ liệu, gợi ý NCC/sản phẩm, phát hiện trùng và kiểm toán tiền.
 */
final class ScanReceiptAction
{
    /**
     * Khởi tạo action cùng Vision provider và các dịch vụ đối chiếu chỉ đọc.
     */
    public function __construct(
        private ReceiptVisionProviderInterface $vision,
        private ReceiptExtractionPrompt $prompt,
        private ResolveCategoryAndProductAction $resolver,
        private ResolveSupplierAction $supplierResolver,
        private ReceiptDuplicateDetector $duplicates,
        private ReceiptMathAudit $math,
    ) {}

    /**
     * Quét ảnh hóa đơn từ đường dẫn cục bộ trên máy chủ và trả về gói dữ liệu tạm cho màn hình Đối soát.
     */
    public function execute(string $path, int $restaurantId, InvoiceType $type, ?string $language = null): array
    {
        // 1. Xác thực chi nhánh và kiểm tra tệp ảnh (tồn tại, giới hạn dung lượng, đúng MIME thực tế)
        Restaurant::query()->findOrFail($restaurantId);
        $maxMb = (int) config('vision.max_file_mb', 15);
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size === 0) {
            throw ValidationException::withMessages(['image' => 'Không đọc được tệp ảnh hóa đơn hoặc tệp bị rỗng. Vui lòng chọn lại ảnh.']);
        }
        if ($size > $maxMb * 1024 * 1024) {
            throw ValidationException::withMessages(['image' => "Dung lượng ảnh vượt quá giới hạn tối đa {$maxMb} MB. Vui lòng nén ảnh hoặc chụp lại."]);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw ValidationException::withMessages(['image' => 'Định dạng ảnh không được hỗ trợ. Chỉ chấp nhận ảnh JPG, PNG hoặc WebP.']);
        }

        // 2. Tính mã băm SHA-256 ảnh gốc và gửi lên Vision AI để bóc tách dữ liệu hóa đơn
        $bytes = file_get_contents($path);
        $hash = hash('sha256', $bytes);
        $receipt = $this->vision->analyze($bytes, $mime, $this->prompt->build($type, $language));

        // 3. Đối chiếu chỉ đọc (persist = false) với danh mục nhà cung cấp (chỉ bill Mua) và sản phẩm/alias
        $supplier = $type === InvoiceType::Buy
            ? $this->supplierResolver->resolve(
                $receipt->selectedSupplierId,
                $receipt->supplierName,
                $receipt->supplierAddress,
                $receipt->supplierTaxId,
                false,
            )
            : null;
        $effectiveSupplierName = $supplier?->name ?? $receipt->supplierName;
        $items = array_map(fn ($item) => $this->resolver->resolve($item, $effectiveSupplierName, $type), $receipt->items);

        // 4. Chạy kiểm tra trùng, đối soát toán học và đóng gói dữ liệu phiên quét tạm
        return [
            'receipt' => $receipt,
            'supplier' => $supplier,
            'items' => $items,
            'image_hash' => $hash,
            'duplicates' => $this->duplicates->find($restaurantId, $hash, $receipt->receiptCode, $effectiveSupplierName, $supplier?->taxId ?? $receipt->supplierTaxId),
            'math_audit' => $this->math->check($receipt),
            'ai_provider' => $this->vision->name(),
            'ai_model' => $this->vision->model(),
            'prompt_version' => ReceiptExtractionPrompt::VERSION,
            'scanned_at' => now()->toIso8601String(),
        ];
    }
}
