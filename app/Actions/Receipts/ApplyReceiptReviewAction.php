<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\DTOs\ParsedReceiptData;
use App\DTOs\ParsedReceiptItemData;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * Áp dụng các chỉnh sửa từ màn hình Đối soát (Review) lên dữ liệu hóa đơn AI đã trích xuất,
 * giữ nguyên văn bản gốc (rawText) và metadata quét ban đầu.
 */
final class ApplyReceiptReviewAction
{
    /**
     * Tạo bản sao ParsedReceiptData mới đã cập nhật các trường người dùng chỉnh sửa.
     */
    public function execute(ParsedReceiptData $original, array $data): ParsedReceiptData
    {
        $cashGiven = isset($data['cash_given']) && trim((string) $data['cash_given']) !== ''
            ? Decimal::normalize($data['cash_given'])
            : null;
        $changeAmount = isset($data['change_amount']) && trim((string) $data['change_amount']) !== ''
            ? Decimal::normalize($data['change_amount'])
            : null;
        $paymentMethod = $cashGiven !== null && $changeAmount !== null
            ? 'cash'
            : ($data['payment_method'] ?? null);
        $discountPosition = $data['discount_position'] ?? $original->paymentDetails['discount_position'] ?? null;

        return new ParsedReceiptData(
            $original->rawText,
            $data['receipt_code'] ?? null,
            $data['supplier_name'] ?? null,
            $data['supplier_address'] ?? null,
            $data['supplier_tax_id'] ?? null,
            empty($data['issued_at']) ? null : CarbonImmutable::parse($data['issued_at'])->format('Y-m-d H:i:s'),
            strtoupper($data['currency']),
            (bool) $data['is_taxable'],
            array_map(fn (array $item) => ParsedReceiptItemData::fromArray($item), $data['items']),
            isset($data['subtotal_net']) ? Decimal::normalize($data['subtotal_net']) : null,
            Decimal::normalize($data['tax_total']),
            Decimal::normalize($data['discount_amount']),
            Decimal::normalize($data['total_amount']),
            $original->taxBreakdown,
            array_replace($original->paymentDetails, [
                'method' => $paymentMethod,
                'cash_given' => $cashGiven,
                'change_amount' => $changeAmount,
                'discount_position' => $discountPosition,
                'discount_ticket_amount' => $discountPosition === 'after_total'
                    ? Decimal::normalize($data['discount_amount'])
                    : ($discountPosition === 'before_total' ? null : ($original->paymentDetails['discount_ticket_amount'] ?? null)),
            ]),
            array_replace($original->tseInfo, [
                'pos_terminal' => isset($data['pos_terminal']) && trim((string) $data['pos_terminal']) !== '' ? trim((string) $data['pos_terminal']) : null,
                'cashier_code' => isset($data['cashier_code']) && trim((string) $data['cashier_code']) !== '' ? trim((string) $data['cashier_code']) : null,
                'bon_number' => isset($data['bon_number']) && trim((string) $data['bon_number']) !== '' ? trim((string) $data['bon_number']) : null,
            ]),
            $original->parsedPayload,
            isset($data['supplier_id']) && $data['supplier_id'] !== '' ? (int) $data['supplier_id'] : null,
        );
    }
}
