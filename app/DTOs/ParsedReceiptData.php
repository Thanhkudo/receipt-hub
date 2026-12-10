<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Support\Decimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * DTO bất biến chứa toàn bộ dữ liệu đã chuẩn hóa của một hóa đơn sau khi Vision AI trích xuất hoặc sau bước Review.
 */
final readonly class ParsedReceiptData
{
    /**
     * Khởi tạo đối tượng dữ liệu hóa đơn chuẩn hóa.
     *
     * @param list<ParsedReceiptItemData> $items Danh sách dòng mặt hàng trên hóa đơn.
     */
    public function __construct(
        public string $rawText,
        public ?string $receiptCode,
        public ?string $supplierName,
        public ?string $supplierAddress,
        public ?string $supplierTaxId,
        public ?string $issuedAt,
        public string $currency,
        public bool $isTaxable,
        public array $items,
        public ?string $subtotalNet,
        public ?string $taxTotal,
        public ?string $discountAmount,
        public ?string $totalAmount,
        public array $taxBreakdown,
        public array $paymentDetails,
        public array $tseInfo,
        public array $parsedPayload,
        public ?int $selectedSupplierId = null,
    ) {}

    /**
     * Chuyển đổi JSON thô từ Vision AI thành ParsedReceiptData chuẩn hóa:
     * tách Discount-Ticket, suy luận thuế/tiền tệ, đọc ngày giờ kiểu Đức/Việt, chuẩn hóa thanh toán và trích xuất Pos/Bed/Bon.
     */
    public static function fromPayload(array $payload): self
    {
        // 1. Kiểm tra cấu trúc bắt buộc (raw_text và mảng items) từ kết quả Vision AI
        if (! array_key_exists('raw_text', $payload) || ! is_string($payload['raw_text'])) {
            throw new InvalidArgumentException('Vision output must contain raw_text string.');
        }
        if (! is_array($payload['items'] ?? null)) {
            throw new InvalidArgumentException('Vision output needs items array.');
        }

        // 2. Tạo bảng tra cứu thuế suất theo mã thuế (VD: A -> 7%, B -> 19%) từ tax_breakdown
        $breakdown = is_array($payload['tax_breakdown'] ?? null) ? $payload['tax_breakdown'] : [];
        $rates = [];
        foreach ($breakdown as $row) {
            if (is_array($row) && isset($row['code'], $row['rate'])) {
                $rates[strtoupper((string) $row['code'])] = $row['rate'];
            }
        }

        // 3. Chuẩn hóa danh sách mặt hàng và tách riêng dòng voucher Discount-Ticket thành tiền giảm giá
        $items = [];
        $discountFromLine = 0;
        foreach ($payload['items'] as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException('Invalid receipt item.');
            }
            if (preg_match('/discount[ -]?ticket/i', (string) ($row['raw_name'] ?? ''))) {
                if (isset($row['line_total'])) {
                    $discountFromLine += abs(Decimal::cents($row['line_total']));
                }

                continue;
            }
            $items[] = ParsedReceiptItemData::fromArray($row, $rates);
        }

        // 4. Tính tiền giảm giá (bỏ qua dòng quảng cáo PAYBACK "rabattfähige Artikel", giữ null nếu bill có giảm giá nhưng mờ)
        $discount = isset($payload['discount_amount']) && trim((string) $payload['discount_amount']) !== ''
            ? Decimal::cents($payload['discount_amount'])
            : null;
        if (($discount === null || $discount === 0) && $discountFromLine > 0) {
            $discount = $discountFromLine;
        }
        // Không in giảm giá => 0; nếu có in nhưng đọc mờ phải giữ null để người dùng nhập ở bước Review.
        // Loại trừ dòng quảng cáo điểm thưởng PAYBACK như "rabattfähige Artikel".
        $discountSearchText = preg_replace('/rabattf[aä]hig\w*/iu', '', $payload['raw_text']) ?? $payload['raw_text'];
        if ($discount === null && ! preg_match('/discount|rabatt|gutschein|coupon|giảm giá/iu', $discountSearchText)) {
            $discount = 0;
        }

        // 5. Xác định tổng thuế và trạng thái hóa đơn có thuế hay không (dựa vào tax_total, dòng hàng và từ khóa trên raw_text)
        $taxTotalRaw = self::optional($payload['tax_total'] ?? null);
        $taxTotal = $taxTotalRaw !== null ? Decimal::normalize($taxTotalRaw) : null;
        $hasItemTax = false;
        foreach ($items as $item) {
            $hasItemTax = $hasItemTax || ($item->taxRate !== null && Decimal::cents($item->taxRate) > 0);
        }
        if ($taxTotal === null && $breakdown === [] && ! $hasItemTax
            && ! preg_match('/MwSt|VAT|Steuer|USt|thuế/iu', $payload['raw_text'])) {
            $taxTotal = '0.00';
        }
        $taxable = ($payload['is_taxable'] ?? false) === true
            || ($taxTotal !== null && Decimal::cents($taxTotal) > 0)
            || (bool) preg_match('/\b(MwSt|VAT|Steuer|USt|thuế)\b/iu', $payload['raw_text']);
        foreach ($items as $item) {
            $taxable = $taxable || ($item->taxRate !== null && Decimal::cents($item->taxRate) > 0);
        }

        // 6. Bổ sung Pos/Bed/Bon từ raw_text và chọn mã hóa đơn ưu tiên chuỗi Barcode dài thay cho số Bon ngắn
        $tse = is_array($payload['tse_info'] ?? null) ? $payload['tse_info'] : [];
        $tse = self::enrichPosBedBon($tse, $payload['raw_text']);
        $barcode = self::optional($tse['barcode'] ?? null);
        $bonNumber = self::optional($tse['bon_number'] ?? null);
        $rawCode = self::optional($payload['receipt_code'] ?? null);
        if ($barcode !== null && ($rawCode === null || ($bonNumber !== null && $rawCode === $bonNumber && strlen($barcode) > strlen($rawCode)))) {
            $code = $barcode;
        } else {
            $code = $rawCode
                ?? $barcode
                ?? self::optional($tse['tse_transaction_number'] ?? null)
                ?? $bonNumber;
        }

        // 7. Chuẩn hóa thông tin người bán và chi tiết thanh toán (tự suy luận tiền mặt nếu có tiền khách đưa & tiền thừa)
        $supplier = is_array($payload['supplier'] ?? null) ? $payload['supplier'] : [];
        $payment = is_array($payload['payment_details'] ?? null) ? $payload['payment_details'] : [];
        foreach (['cash_given', 'change_amount', 'discount_ticket_amount'] as $moneyKey) {
            if (array_key_exists($moneyKey, $payment)) {
                $payment[$moneyKey] = self::optionalDecimal($payment[$moneyKey]);
            }
        }
        if (array_key_exists('method', $payment)) {
            $payment['method'] = self::normalizePaymentMethod($payment['method']);
        }
        $hasCashGiven = isset($payment['cash_given']) && $payment['cash_given'] !== null;
        $hasChangeAmount = isset($payment['change_amount']) && $payment['change_amount'] !== null;
        if ($hasCashGiven && $hasChangeAmount) {
            $payment['method'] = 'cash';
        } elseif (($payment['method'] ?? null) === null && $hasCashGiven && Decimal::cents($payment['cash_given']) > 0) {
            $payment['method'] = 'cash';
        }

        // 8. Chuẩn hóa ngày phát hành, tiền trước thuế (tự cộng từ bảng thuế nếu thiếu) và tổng bill rồi đóng gói DTO
        $issuedAt = self::parseIssuedAt(self::optional($payload['issued_at'] ?? null));

        $subtotalNetRaw = self::optional($payload['subtotal_net'] ?? null);
        $subtotalNet = $subtotalNetRaw !== null ? Decimal::normalize($subtotalNetRaw) : self::sumBreakdownNet($breakdown);
        $totalAmountRaw = self::optional($payload['total_amount'] ?? null);

        return new self(
            $payload['raw_text'], self::truncate($code, 120),
            self::truncate(self::optional($supplier['name'] ?? null), 255),
            self::truncate(self::optional($supplier['address'] ?? null), 255),
            self::truncate(self::optional($supplier['tax_id'] ?? null), 100),
            $issuedAt, self::normalizeCurrency($payload['currency'] ?? null), $taxable, $items,
            $subtotalNet,
            $taxTotal, $discount === null ? null : Decimal::fromCents($discount),
            $totalAmountRaw !== null ? Decimal::normalize($totalAmountRaw) : null,
            $breakdown, $payment, $tse, $payload,
        );
    }

    /**
     * Cắt khoảng trắng và trả về null nếu chuỗi rỗng.
     */
    private static function optional(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    /**
     * Cắt ngắn chuỗi theo giới hạn độ dài cột DB (hỗ trợ UTF-8).
     */
    private static function truncate(?string $value, int $max): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $max);
    }

    /**
     * Bổ sung mã máy bán hàng (Pos), mã nhân viên (Bed) và số biên lai (Bon) từ raw_text nếu AI bỏ sót.
     */
    private static function enrichPosBedBon(array $tse, string $rawText): array
    {
        $pos = self::truncate(self::optional($tse['pos_terminal'] ?? null), 50);
        $bed = self::truncate(self::optional($tse['cashier_code'] ?? null), 50);
        $bon = self::truncate(self::optional($tse['bon_number'] ?? null), 50);

        if (($pos === null || $bed === null || $bon === null)
            && preg_match('/\bPos\s+Bed\s+Bon\b[^\r\n]*[\r\n]+[^\r\n]*\b(\d{1,6})\s+(\d{1,6})\s+(\d{1,10})\s*$/imu', $rawText, $m)) {
            $pos ??= $m[1];
            $bed ??= $m[2];
            $bon ??= $m[3];
        }

        $tse['pos_terminal'] = $pos;
        $tse['cashier_code'] = $bed;
        $tse['bon_number'] = $bon;

        return $tse;
    }

    /**
     * Chuẩn hóa ký hiệu hoặc tên tiền tệ (€, ₫, $, EUR, VND...) sang mã ISO 3 ký tự (mặc định EUR).
     */
    private static function normalizeCurrency(mixed $value): string
    {
        $raw = strtoupper(trim((string) ($value ?? '')));

        $mapped = match ($raw) {
            '€', 'EURO', 'EUR' => 'EUR',
            '₫', 'Đ', 'VND', 'VNĐ' => 'VND',
            '$', 'US$', 'USD' => 'USD',
            '£', 'GBP' => 'GBP',
            'CHF', 'FR', 'FR.' => 'CHF',
            default => $raw,
        };

        return preg_match('/^[A-Z]{3}$/', $mapped) === 1 ? $mapped : 'EUR';
    }

    /**
     * Chuẩn hóa giá trị tiền tệ tùy chọn sang chuỗi số thập phân; trả về null nếu trống hoặc không hợp lệ.
     */
    private static function optionalDecimal(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        try {
            return Decimal::normalize($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Cộng tổng tiền trước thuế (net) từ bảng chi tiết thuế (tax_breakdown) khi bill không in riêng dòng tổng net.
     */
    private static function sumBreakdownNet(array $breakdown): ?string
    {
        if ($breakdown === []) {
            return null;
        }
        $sum = 0;
        $count = 0;
        foreach ($breakdown as $row) {
            if (! is_array($row)) {
                return null;
            }
            $net = self::optionalDecimal($row['net'] ?? null);
            if ($net === null) {
                return null;
            }
            $sum += Decimal::cents($net);
            $count++;
        }

        return $count > 0 ? Decimal::fromCents($sum) : null;
    }

    /**
     * Phân tích ngày giờ phát hành theo định dạng ngày.tháng.năm (Đức/Việt) hoặc ISO, giữ nguyên giờ địa phương trên bill.
     */
    private static function parseIssuedAt(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // 1. Ưu tiên đọc định dạng ngày.tháng.năm hoặc ngày/tháng/năm kiểu Đức/Việt (VD: 03.12.26 14:46)
        if (preg_match('/^(\d{1,2})([.\/])(\d{1,2})\2(\d{2}|\d{4})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $value, $matches)) {
            $day = (int) $matches[1];
            $month = (int) $matches[3];
            $year = strlen($matches[4]) === 2 ? 2000 + (int) $matches[4] : (int) $matches[4];
            $hour = isset($matches[5]) && $matches[5] !== '' ? (int) $matches[5] : 0;
            $minute = isset($matches[6]) && $matches[6] !== '' ? (int) $matches[6] : 0;
            $second = isset($matches[7]) && $matches[7] !== '' ? (int) $matches[7] : 0;
            if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
                return null;
            }

            return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
        }

        // 2. Dự phòng parse bằng Carbon cho các chuỗi chuẩn ISO-8601
        try {
            return CarbonImmutable::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Chuẩn hóa phương thức thanh toán đa ngôn ngữ (Bar, EC-Karte, Tiền mặt, Chuyển khoản...) về cash / card / transfer.
     */
    private static function normalizePaymentMethod(mixed $value): ?string
    {
        $method = self::optional($value);
        if ($method === null) {
            return null;
        }
        $normalized = mb_strtolower(preg_replace('/\s+/u', ' ', $method) ?? $method);

        return match (true) {
            (bool) preg_match('/^(cash|bar|bargeld|barzahlung|tiền mặt|tien mat)$/u', $normalized) => 'cash',
            (bool) preg_match('/^(card|ec|ec[- ]?karte|girocard|karte|kartenzahlung|debit|credit|visa|mastercard|maestro|apple pay|google pay|thẻ|the)$/u', $normalized) => 'card',
            (bool) preg_match('/^(transfer|bank|bank transfer|überweisung|ueberweisung|sepa|chuyển khoản|chuyen khoan)$/u', $normalized) => 'transfer',
            default => $method,
        };
    }
}
