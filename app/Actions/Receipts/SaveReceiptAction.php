<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\DTOs\ParsedReceiptData;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\Restaurant;
use App\Services\Receipts\ReceiptDuplicateDetector;
use App\Services\Receipts\ReceiptMathAudit;
use App\Services\Receipts\ReceiptPayableAmount;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lưu chính thức hóa đơn và toàn bộ dòng hàng vào cơ sở dữ liệu trong một transaction,
 * đồng thời tự động đồng bộ nhà cung cấp (chỉ với bill Mua vào), nhóm hàng, sản phẩm và alias.
 */
final class SaveReceiptAction
{
    /**
     * Khởi tạo action cùng các dịch vụ phân giải danh mục, nhà cung cấp, phát hiện trùng và kiểm toán tiền.
     */
    public function __construct(
        private ResolveCategoryAndProductAction $resolver,
        private ResolveSupplierAction $supplierResolver,
        private ReceiptDuplicateDetector $duplicates,
        private ReceiptMathAudit $math,
    ) {}

    /**
     * Kiểm tra tính hợp lệ, chống lưu trùng và ghi hóa đơn + các dòng hàng vào DB trong transaction.
     *
     * @param array $scan Kết quả trả về từ ScanReceiptAction (có thể đã qua chỉnh sửa tại màn hình Review).
     */
    public function execute(array $scan, int $restaurantId, InvoiceType $type, string $imagePath, ?bool $isTaxableOverride = null, bool $allowDuplicate = false): Invoice
    {
        // 1. Kiểm tra dữ liệu quét, mã băm ảnh SHA-256, chi nhánh và các cột tiền bắt buộc trước khi mở transaction
        $receipt = $scan['receipt'] ?? null;
        if (! $receipt instanceof ParsedReceiptData || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($scan['image_hash'] ?? ''))) {
            throw ValidationException::withMessages(['receipt' => 'Dữ liệu quét không hợp lệ.']);
        }
        Restaurant::query()->findOrFail($restaurantId);
        if ($receipt->totalAmount === null || $receipt->taxTotal === null || $receipt->discountAmount === null) {
            throw ValidationException::withMessages(['receipt' => 'Cần xác nhận tổng tiền, thuế và giảm giá trước khi lưu.']);
        }
        foreach ($receipt->items as $item) {
            if ($item->unitPrice === null || $item->lineTotal === null) {
                throw ValidationException::withMessages(['items' => 'Cần xác nhận đơn giá và thành tiền của mọi dòng hàng.']);
            }
        }
        $payableAmount = ReceiptPayableAmount::calculate($receipt);
        if ($payableAmount === null || Decimal::cents($payableAmount) < 0) {
            throw ValidationException::withMessages(['discount_amount' => 'Giảm giá sau tổng bill không được lớn hơn tổng trên bill.']);
        }

        return DB::transaction(function () use ($scan, $receipt, $restaurantId, $type, $imagePath, $isTaxableOverride, $allowDuplicate, $payableAmount): Invoice {
            // 2. Khóa hàng chi nhánh (SELECT ... FOR UPDATE) để tuần tự hóa kiểm tra trùng bill trong cùng chi nhánh
            Restaurant::query()->whereKey($restaurantId)->lockForUpdate()->firstOrFail();

            $duplicates = $this->duplicates->find($restaurantId, $scan['image_hash'], $receipt->receiptCode, $receipt->supplierName, $receipt->supplierTaxId);
            if (! $allowDuplicate && $duplicates !== []) {
                throw ValidationException::withMessages([
                    'receipt' => 'Hóa đơn này có thể đã tồn tại (trùng với bill #'.$duplicates[0]['id'].'). Nếu chắc chắn đây là bill khác, hãy đánh dấu xác nhận lưu trùng trước khi lưu.',
                ]);
            }

            // 3. Chạy kiểm toán tiền và tự động khớp/tạo nhà cung cấp (chỉ áp dụng cho hóa đơn Mua vào)
            $audit = $this->math->check($receipt);
            $resolvedSupplier = $type === InvoiceType::Buy
                ? $this->supplierResolver->resolve(
                    $receipt->selectedSupplierId,
                    $receipt->supplierName,
                    $receipt->supplierAddress,
                    $receipt->supplierTaxId,
                    true,
                )
                : null;
            $supplierName = $receipt->supplierName ?? $resolvedSupplier?->name;

            // 4. Ghi bản ghi hóa đơn chính (invoices) kèm toàn bộ metadata gốc trong json_params
            $invoice = Invoice::query()->create([
                'restaurant_id' => $restaurantId, 'supplier_id' => $resolvedSupplier?->supplierId,
                'type' => $type, 'status' => InvoiceStatus::Confirmed,
                'is_taxable' => $isTaxableOverride ?? $receipt->isTaxable,
                'supplier_name' => $supplierName, 'supplier_address' => $receipt->supplierAddress ?? $resolvedSupplier?->address,
                'supplier_tax_id' => $receipt->supplierTaxId ?? $resolvedSupplier?->taxId, 'receipt_code' => $receipt->receiptCode,
                'issued_at' => $receipt->issuedAt, 'currency' => $receipt->currency,
                'subtotal_net' => $receipt->subtotalNet, 'tax_total' => $receipt->taxTotal,
                'discount_amount' => $receipt->discountAmount, 'total_amount' => $receipt->totalAmount,
                'payable_amount' => $payableAmount,
                'payment_method' => $receipt->paymentDetails['method'] ?? null,
                'image_path' => $imagePath, 'image_hash' => $scan['image_hash'],
                'ai_provider' => $scan['ai_provider'] ?? null, 'ai_model' => $scan['ai_model'] ?? null,
                'json_params' => [
                    'raw_text' => $receipt->rawText, 'parsed_payload' => $receipt->parsedPayload,
                    'tax_breakdown' => $receipt->taxBreakdown, 'payment_details' => $receipt->paymentDetails,
                    'tse_info' => $receipt->tseInfo,
                    'ai_meta' => ['provider' => $scan['ai_provider'] ?? null, 'model' => $scan['ai_model'] ?? null,
                        'prompt_version' => $scan['prompt_version'] ?? null, 'scanned_at' => $scan['scanned_at'] ?? null],
                ],
                'has_math_warning' => $audit['has_warning'], 'math_warning_note' => $audit['note'],
            ]);
            // 5. Đối chiếu/tự tạo danh mục sản phẩm & alias và lưu từng dòng hàng (invoice_items)
            foreach ($receipt->items as $index => $item) {
                $matched = $this->resolver->resolve($item, $supplierName, $type, true, $invoice->id);
                $invoice->items()->create([
                    'product_id' => $matched->productId, 'raw_name' => $item->rawName,
                    'quantity' => $item->quantity, 'unit' => $item->unit, 'unit_price' => $item->unitPrice,
                    'tax_code' => $item->taxCode, 'tax_rate' => $item->taxRate,
                    'line_total' => $item->lineTotal, 'sort_order' => $index,
                ]);
            }

            return $invoice->load('supplier', 'items.product.category');
        }, attempts: 3);
    }
}
