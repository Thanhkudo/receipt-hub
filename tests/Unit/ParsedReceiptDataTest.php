<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\DTOs\ParsedReceiptData;
use App\Services\Receipts\ReceiptMathAudit;
use PHPUnit\Framework\TestCase;

final class ParsedReceiptDataTest extends TestCase
{
    public function test_absent_discount_and_tax_are_zero_when_receipt_has_no_such_lines(): void
    {
        $receipt = ParsedReceiptData::fromPayload([
            'raw_text' => 'Restaurant\nPho 10,00\nSUMME 10,00',
            'items' => [['raw_name' => 'Pho', 'normalized_name' => 'Pho', 'quantity' => '1', 'unit_price' => '10.00', 'line_total' => '10.00']],
            'total_amount' => '10.00', 'discount_amount' => null, 'tax_total' => null,
        ]);
        $this->assertSame('0.00', $receipt->discountAmount);
        $this->assertSame('0.00', $receipt->taxTotal);
        $this->assertFalse($receipt->isTaxable);
        $this->assertFalse((new ReceiptMathAudit)->check($receipt)['has_warning']);
    }

    public function test_unreadable_printed_discount_remains_null_for_review(): void
    {
        $receipt = ParsedReceiptData::fromPayload([
            'raw_text' => 'Discount-Ticket unreadable', 'items' => [],
            'total_amount' => '10.00', 'discount_amount' => null, 'tax_total' => '0.00',
        ]);
        $this->assertNull($receipt->discountAmount);
        $this->assertTrue((new ReceiptMathAudit)->check($receipt)['has_warning']);
    }

    public function test_marktkauf_wilhelmshaven_handles_payback_text_german_date_single_qty_unit_price_and_bar_payment(): void
    {
        $receipt = ParsedReceiptData::fromPayload([
            'raw_text' => "Marktkauf 7302 Wilhelmshaven\nFlutstr. 94\n26388 Wilhelmshaven\nG&G Paprika M 2,39 € x 2 4,78 A\nLAUCHZWIEBELN 0,59 A\nSUMME € 33,12\nBar € 40,00\nRückgeld Bar € -6,88\nMwSt A 7% NETTO 30,95 MwSt 2,17 UMSATZ 33,12\nFür Ihren Einkauf von 33,12 Euro auf\nrabattfähige Artikel hätten Sie\n16 PAYBACK °P erhalten!\n0010665031226008008402\n03.12.26 14:46",
            'receipt_code' => '0010665031226008008402',
            'supplier' => ['name' => 'Marktkauf 7302 Wilhelmshaven', 'address' => 'Flutstr. 94, 26388 Wilhelmshaven', 'tax_id' => 'DE266067317'],
            'issued_at' => '03.12.26 14:46',
            'currency' => 'EUR',
            'is_taxable' => true,
            'items' => [
                ['raw_name' => 'G&G Paprika M', 'normalized_name' => 'Paprika Mix', 'quantity' => '2', 'unit_price' => '2,39', 'tax_code' => 'A', 'line_total' => '4,78'],
                ['raw_name' => 'LAUCHZWIEBELN', 'normalized_name' => 'Lauchzwiebeln', 'quantity' => null, 'unit_price' => null, 'tax_code' => 'A', 'line_total' => '0,59'],
                ['raw_name' => 'BANANEN G+G', 'normalized_name' => 'Bananen', 'quantity' => '1', 'unit_price' => null, 'tax_code' => 'A', 'line_total' => '1,59'],
                ['raw_name' => 'G&G Weiz.Brötchen', 'normalized_name' => 'Weizenbrötchen', 'quantity' => '1', 'unit_price' => null, 'tax_code' => 'A', 'line_total' => '1,29'],
                ['raw_name' => 'Herz.Butt.sandw.', 'normalized_name' => 'Butter-Sandwich', 'quantity' => '1', 'unit_price' => null, 'tax_code' => 'A', 'line_total' => '1,49'],
                ['raw_name' => 'G&G Eier BDH', 'normalized_name' => 'Eier Bodenhaltung', 'quantity' => '1', 'unit_price' => null, 'tax_code' => 'A', 'line_total' => '2,49'],
                ['raw_name' => 'Herz.Eier FLH', 'normalized_name' => 'Eier Freilandhaltung', 'quantity' => '1', 'unit_price' => null, 'tax_code' => 'A', 'line_total' => '2,99'],
                ['raw_name' => 'KOHL Spitzkohl', 'normalized_name' => 'Spitzkohl', 'quantity' => '1', 'unit_price' => null, 'tax_code' => 'A', 'line_total' => '1,71'],
                ['raw_name' => 'RISPENTOMATEN', 'normalized_name' => 'Rispentomaten', 'quantity' => '1', 'unit_price' => null, 'tax_code' => 'A', 'line_total' => '3,74'],
                ['raw_name' => 'Herz.Avocados', 'normalized_name' => 'Avocados', 'quantity' => '3', 'unit_price' => '2,49', 'tax_code' => 'A', 'line_total' => '7,47'],
                ['raw_name' => 'Kalanchoe', 'normalized_name' => 'Kalanchoe', 'quantity' => '2', 'unit_price' => '2,49', 'tax_code' => 'A', 'line_total' => '4,98'],
            ],
            'subtotal_net' => '30,95',
            'tax_total' => '2,17',
            'discount_amount' => null,
            'total_amount' => '33,12',
            'tax_breakdown' => [['code' => 'A', 'rate' => '7', 'net' => '30,95', 'tax' => '2,17', 'gross' => '33,12']],
            'payment_details' => ['method' => 'Bar', 'cash_given' => '40,00', 'change_amount' => '-6,88'],
            'tse_info' => ['barcode' => '0010665031226008008402', 'tse_transaction_number' => '142385', 'pos_terminal' => '008', 'bon_number' => '8402'],
        ]);

        $this->assertSame('0.00', $receipt->discountAmount);
        $this->assertSame('2026-12-03 14:46:00', $receipt->issuedAt);
        $this->assertSame('cash', $receipt->paymentDetails['method']);
        $this->assertSame('40.00', $receipt->paymentDetails['cash_given']);
        $this->assertSame('-6.88', $receipt->paymentDetails['change_amount']);
        $this->assertTrue($receipt->isTaxable);
        $this->assertCount(11, $receipt->items);
        $this->assertSame('0.59', $receipt->items[1]->unitPrice);
        $this->assertSame('1.000', $receipt->items[1]->quantity);
        $this->assertSame('7.00', $receipt->items[1]->taxRate);
        $this->assertSame('3.74', $receipt->items[8]->unitPrice);
        $this->assertFalse((new ReceiptMathAudit)->check($receipt)['has_warning']);
    }

    public function test_invalid_issued_at_falls_back_to_null_and_payment_methods_normalize(): void
    {
        $cashFromGiven = ParsedReceiptData::fromPayload([
            'raw_text' => 'Bar 40,00', 'issued_at' => 'unreadable date', 'items' => [],
            'total_amount' => '10.00', 'discount_amount' => '0.00', 'tax_total' => '0.00',
            'payment_details' => ['method' => null, 'cash_given' => '40,00'],
        ]);
        $this->assertNull($cashFromGiven->issuedAt);
        $this->assertSame('cash', $cashFromGiven->paymentDetails['method']);

        $card = ParsedReceiptData::fromPayload([
            'raw_text' => 'EC-Karte', 'issued_at' => '03/12/2026 14:46', 'items' => [],
            'total_amount' => '10.00', 'discount_amount' => '0.00', 'tax_total' => '0.00',
            'payment_details' => ['method' => 'EC-Karte'],
        ]);
        $this->assertSame('2026-12-03 14:46:00', $card->issuedAt);
        $this->assertSame('card', $card->paymentDetails['method']);

        $cashOverridesCard = ParsedReceiptData::fromPayload([
            'raw_text' => 'Bar 40,00 Rueckgeld -6,88', 'items' => [],
            'total_amount' => '33.12', 'discount_amount' => '0.00', 'tax_total' => '2.17',
            'payment_details' => ['method' => 'card', 'cash_given' => '40,00', 'change_amount' => '-6,88'],
        ]);
        $this->assertSame('cash', $cashOverridesCard->paymentDetails['method']);
        $this->assertSame('40.00', $cashOverridesCard->paymentDetails['cash_given']);
        $this->assertSame('-6.88', $cashOverridesCard->paymentDetails['change_amount']);
    }

    public function test_post_summe_discount_ticket_passes_math_audit_and_fills_net_and_barcode(): void
    {
        $receipt = ParsedReceiptData::fromPayload([
            'raw_text' => "Marktkauf 7302 Wilhelmshaven\nSUMME € 71,14\nDiscount-Ticket € 5,00\nBar € 70,00\nRückgeld Bar € -3,86\nMwSt A 7% 8,84 0,62 9,46\nMwSt B 19% 51,83 9,85 61,68\n0010665241026001008060\nDatum Uhrzeit Pos Bed Bon\n24.10.26 14:46 001 036 8060",
            'receipt_code' => '8060',
            'supplier' => ['name' => 'Marktkauf 7302 Wilhelmshaven', 'address' => 'Flutstr. 94', 'tax_id' => 'DE266067317'],
            'issued_at' => '24.10.26 14:46',
            'currency' => 'EUR',
            'is_taxable' => true,
            'items' => [
                ['raw_name' => 'A-items', 'normalized_name' => 'A-items', 'quantity' => '1', 'unit_price' => '9.46', 'tax_code' => 'A', 'line_total' => '9.46'],
                ['raw_name' => 'B-items', 'normalized_name' => 'B-items', 'quantity' => '1', 'unit_price' => '61.68', 'tax_code' => 'B', 'line_total' => '61.68'],
            ],
            'subtotal_net' => null,
            'tax_total' => '10.47',
            'discount_amount' => '5.00',
            'total_amount' => '71.14',
            'tax_breakdown' => [
                ['code' => 'A', 'rate' => '7%', 'net' => '8.84', 'tax' => '0.62', 'gross' => '9.46'],
                ['code' => 'B', 'rate' => '19%', 'net' => '51.83', 'tax' => '9.85', 'gross' => '61.68'],
            ],
            'payment_details' => ['method' => 'Bar', 'cash_given' => '70.00', 'change_amount' => '-3.86', 'discount_ticket_amount' => '5.00'],
            'tse_info' => ['barcode' => '0010665241026001008060', 'tse_transaction_number' => '5325767', 'pos_terminal' => null, 'cashier_code' => null, 'bon_number' => '8060'],
        ]);

        $this->assertSame('0010665241026001008060', $receipt->receiptCode);
        $this->assertSame('60.67', $receipt->subtotalNet);
        $this->assertSame('cash', $receipt->paymentDetails['method']);
        $this->assertSame('001', $receipt->tseInfo['pos_terminal']);
        $this->assertSame('036', $receipt->tseInfo['cashier_code']);
        $this->assertSame('8060', $receipt->tseInfo['bon_number']);
        $audit = (new ReceiptMathAudit())->check($receipt);
        $this->assertFalse($audit['has_warning'], (string) $audit['note']);
    }

    public function test_currency_symbols_and_overlong_fields_normalize_safely(): void
    {
        $euro = ParsedReceiptData::fromPayload([
            'raw_text' => 'Test',
            'currency' => '€',
            'items' => [[
                'raw_name' => 'Pfand Rückgabe', 'normalized_name' => 'Pfand Rückgabe',
                'quantity' => '1', 'unit' => str_repeat('x', 50), 'unit_price' => '-1.50',
                'tax_code' => 'MWST-19-PERCENT-LONG', 'line_total' => '-1.50',
            ]],
            'total_amount' => '-1.50', 'discount_amount' => '0.00', 'tax_total' => '0.00',
        ]);
        $this->assertSame('EUR', $euro->currency);
        $this->assertSame(10, strlen((string) $euro->items[0]->taxCode));
        $this->assertSame(30, strlen((string) $euro->items[0]->unit));
        $this->assertSame('-1.50', $euro->items[0]->unitPrice);

        $vnd = ParsedReceiptData::fromPayload([
            'raw_text' => 'Phở 50000 ₫', 'currency' => '₫', 'items' => [],
            'total_amount' => '50000', 'discount_amount' => '0', 'tax_total' => '0',
        ]);
        $this->assertSame('VND', $vnd->currency);

        $inlineQty = ParsedReceiptData::fromPayload([
            'raw_text' => 'G&G Taschentü 1,65 € x 2 3,30 B',
            'items' => [[
                'raw_name' => 'G&G Taschentü 1,65 € x 2', 'normalized_name' => 'G&G Taschentücher',
                'quantity' => '2', 'unit_price' => '1.65', 'line_total' => '3.30',
            ]],
            'total_amount' => '3.30', 'discount_amount' => '0.00', 'tax_total' => '0.00',
        ]);
        $this->assertSame('G&G Taschentü', $inlineQty->items[0]->rawName);
    }
}
