<?php

declare(strict_types=1);

namespace App\Services\Vision\Prompts;

use App\Enums\InvoiceType;
use App\Models\ProductCategory;

/**
 * Tạo nội dung prompt trích xuất hóa đơn (kèm ngữ cảnh danh mục hiện có) và JSON Schema đầu ra chuẩn cho Vision AI.
 */
final class ReceiptExtractionPrompt
{
    /** Phiên bản prompt hiện tại, được lưu vào invoices.json_params.ai_meta để truy vết. */
    public const VERSION = 'receipt-v3';

    /**
     * Xây dựng prompt hướng dẫn AI đọc nguyên văn raw_text và trích xuất chuẩn hóa theo hướng mua/bán & ngôn ngữ gợi ý.
     */
    public function build(InvoiceType $type, ?string $language = null): string
    {
        $categories = ProductCategory::query()->whereIn('scope', [$type->value, 'both'])
            ->orderBy('name')->get(['name', 'slug', 'scope'])->toArray();
        $context = json_encode($categories, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return <<<PROMPT
Read every visible line of this receipt in its original order and language. Return raw_text exactly as read, preserving line breaks, German and Vietnamese accents. Never invent obscured values; use null. Extract receipt_code, seller, date, items, totals, tax, payment and TSE identifiers. This is a {$type->value} receipt. Language hint: {$language}.
Use decimal strings with a dot. German comma is a decimal separator; e.g. 2,39 EUR x 2 = 4,78 means quantity 2.000, unit_price 2.39, line_total 4.78. When an item line has no explicit "x N" quantity, set quantity to "1.000" and unit_price equal to line_total.
Format issued_at as "YYYY-MM-DD HH:MM:SS" using the local date/time printed on the receipt (e.g. "03.12.26 14:46" -> "2026-12-03 14:46:00"); prefer the printed local Datum/Uhrzeit over UTC TSE timestamps.
For supplier.name, prefer the store/branch name printed in the top header (e.g. "Marktkauf 7302 Wilhelmshaven") over legal holding/parent company names in the footer. For receipt_code, prefer the long barcode number printed by the barcode over short Bon numbers. Extract the Pos / Bed / Bon metadata line into tse_info: pos_terminal (Pos), cashier_code (Bed / Bediener), and bon_number (Bon).
Normalize payment_details.method to "cash" (Bar/Bargeld/Tiền mặt), "card" (EC/Girocard/Karte/Visa/Mastercard/Thẻ), "transfer" (Überweisung/Chuyển khoản), or null.
Use the printed tax legend: A/AW often 7%, B/BW often 19%, but do not infer a rate if this receipt says otherwise. Verify each tax row so net + tax = gross, and sum all tax rows into subtotal_net and tax_total when multiple tax rates appear. Discount-Ticket is a discount/voucher (put its amount in discount_amount and payment_details.discount_ticket_amount), never an item; keep total_amount equal to the printed SUMME. If no discount/voucher was applied, set discount_amount to "0.00" (ignore loyalty promo text like "rabattfähige Artikel" / PAYBACK).
Keep each printed raw_name as ONLY the product name text exactly as printed on the receipt (do not include inline unit price, "x N" quantity, line total, or tax code such as "1,65 € x 2" or "4,78 A"). Set normalized_name to the EXACT same string as raw_name: NEVER expand abbreviations, NEVER translate, NEVER drop brand prefixes (like "G&G", "Herz.", "Bio"), and NEVER rewrite casing or punctuation (e.g. keep "G&G Paprika M", "LAUCHZWIEBELN", "Schlaufentrageta.", "G&G Eier BDH", "Herz.Eier FLH" verbatim as printed). Categorize non-food 7%-tax items such as flowers/plants (e.g. Kalanchoe) accurately rather than grouping them with groceries. Reuse a fitting category from this list before suggesting a new one: {$context}. Keep all tax rows in tax_breakdown. For unknown dates, amounts and identifiers use null; raw_text must always be a string. Only output the requested JSON object.
PROMPT;
    }

    /**
     * Định nghĩa cấu trúc JSON Schema nghiêm ngặt buộc Vision AI trả về đủ các trường hóa đơn cần thiết.
     */
    public static function schema(): array
    {
        $str = ['type' => ['string', 'null']];
        $requiredString = ['type' => 'string'];
        $object = static fn (array $properties): array => [
            'type' => 'object', 'properties' => $properties,
            'required' => array_keys($properties), 'additionalProperties' => false,
        ];
        $item = $object([
            'raw_name' => $requiredString, 'normalized_name' => $requiredString,
            'category_name' => $str, 'category_slug' => $str,
            'quantity' => $str, 'unit' => $str, 'unit_price' => $str,
            'tax_code' => $str, 'tax_rate' => $str, 'line_total' => $str,
        ]);

        return $object([
            'raw_text' => $requiredString, 'receipt_code' => $str,
            'supplier' => $object(['name' => $str, 'address' => $str, 'tax_id' => $str]),
            'issued_at' => $str, 'currency' => $requiredString,
            'is_taxable' => ['type' => 'boolean'],
            'items' => ['type' => 'array', 'items' => $item],
            'subtotal_net' => $str, 'tax_total' => $str,
            'discount_amount' => $str, 'total_amount' => $str,
            'tax_breakdown' => ['type' => 'array', 'items' => $object([
                'code' => $str, 'rate' => $str, 'net' => $str, 'tax' => $str, 'gross' => $str,
            ])],
            'payment_details' => $object([
                'method' => $str, 'cash_given' => $str, 'change_amount' => $str, 'discount_ticket_amount' => $str,
            ]),
            'tse_info' => $object([
                'barcode' => $str, 'tse_transaction_number' => $str, 'pos_terminal' => $str, 'cashier_code' => $str, 'bon_number' => $str,
            ]),
        ]);
    }
}
