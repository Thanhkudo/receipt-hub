<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\DTOs\ParsedReceiptData;
use App\Support\Decimal;

/** Calculates the amount due after discounts printed below the receipt total. */
final class ReceiptPayableAmount
{
    public static function discountPosition(ParsedReceiptData $receipt): string
    {
        $discount = $receipt->discountAmount === null ? 0 : Decimal::cents($receipt->discountAmount);
        if ($discount <= 0) {
            return 'before_total';
        }

        $position = $receipt->paymentDetails['discount_position'] ?? null;
        if (in_array($position, ['before_total', 'after_total'], true)) {
            return $position;
        }

        if ($receipt->totalAmount !== null && $receipt->items !== []) {
            $lines = 0;
            $complete = true;
            foreach ($receipt->items as $item) {
                if ($item->lineTotal === null) {
                    $complete = false;
                    break;
                }
                $lines += Decimal::cents($item->lineTotal);
            }
            if ($complete) {
                $total = Decimal::cents($receipt->totalAmount);
                if (abs($lines - $discount - $total) <= 2) {
                    return 'before_total';
                }
                if (abs($lines - $total) <= 2) {
                    return 'after_total';
                }
            }
        }

        $ticket = $receipt->paymentDetails['discount_ticket_amount'] ?? null;
        return $ticket !== null && Decimal::cents($ticket) > 0 ? 'after_total' : 'before_total';
    }

    public static function calculate(ParsedReceiptData $receipt): ?string
    {
        if ($receipt->totalAmount === null) {
            return null;
        }

        $total = Decimal::cents($receipt->totalAmount);
        $discount = $receipt->discountAmount === null ? 0 : Decimal::cents($receipt->discountAmount);
        $due = self::discountPosition($receipt) === 'after_total' ? $total - $discount : $total;

        return Decimal::fromCents($due);
    }
}
