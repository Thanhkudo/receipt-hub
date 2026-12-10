<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\Models\Invoice;
use Illuminate\Support\Str;

/**
 * Dịch vụ phát hiện hóa đơn trùng lặp theo hàm băm ảnh SHA-256 hoặc theo cặp (chi nhánh + mã hóa đơn + nhà cung cấp).
 */
final class ReceiptDuplicateDetector
{
    /**
     * Tìm danh sách các hóa đơn đã lưu có khả năng trùng với ảnh hoặc mã bill hiện tại.
     *
     * @return array<int, array{id:int,reason:string,url:string}>
     */
    public function find(
        int $restaurantId,
        string $imageHash,
        ?string $receiptCode,
        ?string $supplierName,
        ?string $supplierTaxId = null,
    ): array {
        // 1. Tìm hóa đơn trùng tuyệt đối theo mã băm SHA-256 của tệp ảnh
        $matches = Invoice::query()->where('image_hash', $imageHash)->get(['id'])->map(
            fn (Invoice $invoice) => ['id' => $invoice->id, 'reason' => 'image_hash', 'url' => '/invoices/'.$invoice->id]
        )->all();

        // 2. Tìm hóa đơn trùng mã bill trong cùng chi nhánh (có kiểm tra thêm MST/tên NCC để tránh trùng giả mã ngắn)
        $code = trim((string) ($receiptCode ?? ''));
        if ($code !== '') {
            $candidates = Invoice::query()
                ->where('restaurant_id', $restaurantId)
                ->where('receipt_code', $code)
                ->get(['id', 'supplier_name', 'supplier_tax_id']);
            foreach ($candidates as $invoice) {
                if (in_array($invoice->id, array_column($matches, 'id'), true)) {
                    continue;
                }
                if ($this->sameSupplierOrUniqueCode($code, $supplierName, $supplierTaxId, $invoice->supplier_name, $invoice->supplier_tax_id)) {
                    $matches[] = ['id' => $invoice->id, 'reason' => 'receipt_code', 'url' => '/invoices/'.$invoice->id];
                }
            }
        }

        return $matches;
    }

    /**
     * Kiểm tra mã hóa đơn dài (>= 12 ký tự, VD barcode) hoặc trùng mã số thuế/tên nhà cung cấp để tránh báo trùng nhầm mã Bon ngắn.
     */
    private function sameSupplierOrUniqueCode(
        string $receiptCode,
        ?string $supplierName,
        ?string $supplierTaxId,
        ?string $existingName,
        ?string $existingTaxId,
    ): bool {
        if (strlen($receiptCode) >= 12) {
            return true;
        }
        $taxA = $this->normalizeTaxId($supplierTaxId);
        $taxB = $this->normalizeTaxId($existingTaxId);
        if ($taxA !== '' && $taxB !== '' && $taxA === $taxB) {
            return true;
        }
        $nameA = $this->normalizeName($supplierName);
        $nameB = $this->normalizeName($existingName);
        if ($nameA === '' || $nameB === '') {
            return true;
        }
        if ($nameA === $nameB) {
            return true;
        }
        $shorter = strlen($nameA) <= strlen($nameB) ? $nameA : $nameB;
        $longer = strlen($nameA) <= strlen($nameB) ? $nameB : $nameA;

        return strlen($shorter) >= 4 && str_contains($longer, $shorter);
    }

    /**
     * Chuẩn hóa mã số thuế (viết hoa, bỏ khoảng trắng và gạch ngang) để so sánh chính xác.
     */
    private function normalizeTaxId(?string $taxId): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', trim((string) ($taxId ?? ''))) ?? '');
    }

    /**
     * Chuẩn hóa tên nhà cung cấp về chữ thường không dấu để đối chiếu tên biến thể.
     */
    private function normalizeName(?string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', Str::ascii((string) ($name ?? ''))) ?? ''));
    }
}
