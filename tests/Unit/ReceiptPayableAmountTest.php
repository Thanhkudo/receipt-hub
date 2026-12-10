<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\DTOs\ParsedReceiptData;
use App\Services\Receipts\ReceiptPayableAmount;
use PHPUnit\Framework\TestCase;

final class ReceiptPayableAmountTest extends TestCase
{
    public function test_voucher_after_total_is_subtracted_once(): void
    {
        $receipt = $this->receipt('71.14', '5.00', '71.14', [
            'discount_ticket_amount' => '5.00',
            'cash_given' => '70.00',
            'change_amount' => '-3.86',
        ]);

        $this->assertSame('after_total', ReceiptPayableAmount::discountPosition($receipt));
        $this->assertSame('66.14', ReceiptPayableAmount::calculate($receipt));
    }

    public function test_discount_already_in_printed_total_is_not_subtracted_again(): void
    {
        $receipt = $this->receipt('10.00', '2.00', '8.00', ['discount_ticket_amount' => '2.00']);

        $this->assertSame('before_total', ReceiptPayableAmount::discountPosition($receipt));
        $this->assertSame('8.00', ReceiptPayableAmount::calculate($receipt));
    }

    public function test_review_position_overrides_ambiguous_line_totals(): void
    {
        $receipt = $this->receipt('10.00', '2.00', '10.00', ['discount_position' => 'before_total']);

        $this->assertSame('10.00', ReceiptPayableAmount::calculate($receipt));
    }

    private function receipt(string $lineTotal, string $discount, string $printedTotal, array $payment = []): ParsedReceiptData
    {
        return ParsedReceiptData::fromPayload([
            'raw_text' => 'Test receipt',
            'items' => [[
                'raw_name' => 'Item', 'normalized_name' => 'Item',
                'quantity' => '1', 'unit_price' => $lineTotal, 'line_total' => $lineTotal,
            ]],
            'discount_amount' => $discount,
            'total_amount' => $printedTotal,
            'tax_total' => '0.00',
            'payment_details' => $payment,
        ]);
    }
}
