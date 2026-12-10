<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\DTOs\ParsedReceiptData;
use App\Support\Decimal;

/**
 * Dịch vụ đối soát toán học cho hóa đơn: kiểm tra khớp giữa tổng dòng hàng, giảm giá/voucher sau SUMME, thuế và tiền mặt.
 */
final class ReceiptMathAudit
{
    /**
     * Kiểm tra các phép cộng trừ trên hóa đơn (sai số cho phép <= 2 cent) và trả về cờ cảnh báo kèm ghi chú tiếng Việt.
     */
    public function check(ParsedReceiptData $receipt): array
    {
        $warnings = [];
        $lines = 0;

        // 1. Cộng dồn thành tiền của toàn bộ các dòng mặt hàng
        foreach ($receipt->items as $item) {
            if ($item->lineTotal === null) {
                $warnings[] = 'Có dòng hàng thiếu thành tiền.';

                continue;
            }
            $lines += Decimal::cents($item->lineTotal);
        }

        // 2. Kiểm tra đủ các trường tổng quan bắt buộc để thực hiện đối soát
        if ($receipt->totalAmount === null || $receipt->discountAmount === null || $receipt->taxTotal === null) {
            $warnings[] = 'Thiếu tổng tiền, thuế hoặc giảm giá để đối soát.';
        } else {
            // 3. Đối soát tổng dòng hàng với tổng bill (hỗ trợ cả giảm giá trước SUMME và voucher Discount-Ticket trừ sau SUMME)
            $total = Decimal::cents($receipt->totalAmount);
            $discount = Decimal::cents($receipt->discountAmount);
            $discountPosition = ReceiptPayableAmount::discountPosition($receipt);
            $matchesPreTotalDiscount = $discountPosition === 'before_total' && abs($lines - $discount - $total) <= 2;
            $matchesPostTotalVoucher = $discountPosition === 'after_total' && $discount > 0 && abs($lines - $total) <= 2;

            if ($warnings === [] && ! $matchesPreTotalDiscount && ! $matchesPostTotalVoucher) {
                $warnings[] = 'Tổng thanh toán không khớp tổng hóa đơn.';
            }

            // 4. Đối soát tổng trước thuế (net) + tiền thuế với tổng hóa đơn
            if ($receipt->subtotalNet !== null) {
                $netPlusTax = Decimal::cents($receipt->subtotalNet) + Decimal::cents($receipt->taxTotal);
                $netMatches = abs($netPlusTax - $total) <= 2
                    || ($discount > 0 && abs($netPlusTax - $discount - $total) <= 2);
                if (! $netMatches) {
                    $warnings[] = 'Tổng trước thuế cộng thuế không khớp tổng hóa đơn.';
                }
            }

            // 5. Đối soát tiền mặt: tiền khách đưa trừ tiền thừa phải khớp số tiền thực thanh toán
            $cashGiven = $receipt->paymentDetails['cash_given'] ?? null;
            $changeAmount = $receipt->paymentDetails['change_amount'] ?? null;
            if ($cashGiven !== null && $cashGiven !== '' && $changeAmount !== null && $changeAmount !== '') {
                $cashPaid = Decimal::cents($cashGiven) - abs(Decimal::cents($changeAmount));
                $expectedPayable = Decimal::cents(ReceiptPayableAmount::calculate($receipt));
                if (abs($cashPaid - $expectedPayable) > 2) {
                    $warnings[] = 'Tiền khách đưa trừ tiền thừa không khớp tổng thanh toán.';
                }
            }
        }

        return ['has_warning' => $warnings !== [], 'note' => $warnings === [] ? null : implode(' ', $warnings)];
    }
}
