<?php

declare(strict_types=1);

namespace App\Services\Vision\Providers;

use App\DTOs\ParsedReceiptData;
use App\DTOs\VisionCredential;
use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use App\Support\Decimal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Driver trích xuất hóa đơn sử dụng Veryfi OCR API v8 (`POST /api/v8/partner/documents/`).
 *
 * - Hỗ trợ gói miễn phí Veryfi Free (100 hóa đơn/tháng), phản hồi đồng bộ trực tiếp trong 1 HTTP request.
 * - Khai thác sẵn các trường chuẩn của Veryfi (`ocr_text`, `vendor`, `line_items` kèm `normalized_description`,
 *   `tax_lines`, `barcodes`, `payment`, `discount`, `auto_delete`) và kết hợp đọc bổ sung các thông tin đặc thù
 *   *Kassenbon* Đức (`Pos / Bed / Bon`, `Steuernummer / USt-ID`, `Discount-Ticket`, `Bar / Rückgeld`) từ `ocr_text`.
 */
final class VeryfiReceiptProvider implements ReceiptVisionProviderInterface
{
    public function __construct(
        private ?VisionCredential $credential = null,
    ) {}

    /** Trả về tên định danh driver ('veryfi'). */
    public function name(): string
    {
        return 'veryfi';
    }

    /** Trả về tên phiên bản API / mô hình Veryfi đang dùng để lưu vết kiểm toán. */
    public function model(): string
    {
        $configured = trim((string) ($this->credential?->model ?? ''));

        return $configured !== '' ? $configured : (string) config('vision.veryfi.model', 'veryfi-ocr-v8');
    }

    /**
     * Gửi ảnh hóa đơn (base64) tới Veryfi API v8 và ánh xạ JSON trả về sang DTO `ParsedReceiptData`.
     */
    public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
    {
        // 1. Kiểm tra đủ 3 thông tin xác thực Veryfi (CLIENT-ID, Username, API Key)
        $clientId = $this->credential !== null
            ? $this->credential->extraString('client_id')
            : trim((string) config('vision.veryfi.client_id'));
        $username = $this->credential !== null
            ? $this->credential->extraString('username')
            : trim((string) config('vision.veryfi.username'));
        $apiKey = trim((string) ($this->credential?->apiKey ?? config('vision.veryfi.api_key')));
        $defaultEndpoint = (string) config('vision.veryfi.endpoint', 'https://api.veryfi.com/api/v8/partner/documents');
        $endpoint = rtrim($this->credential !== null ? $this->credential->extraString('endpoint', $defaultEndpoint) : $defaultEndpoint, '/').'/';
        $autoDelete = $this->credential !== null
            ? $this->credential->extraBool('auto_delete', (bool) config('vision.veryfi.auto_delete', true))
            : (bool) config('vision.veryfi.auto_delete', true);

        if ($clientId === '' || $username === '' || $apiKey === '') {
            throw new RuntimeException('Hệ thống Veryfi chưa được cấu hình đầy đủ (cần Client ID, Username và API Key).');
        }

        // 2. Gửi ảnh hóa đơn (base64) đồng bộ lên Veryfi API v8 kèm cơ chế retry khi lỗi mạng hoặc 429/503
        $ext = match (strtolower($mimeType)) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        $body = [
            'file_name' => 'receipt.'.$ext,
            'file_data' => base64_encode($imageBytes),
            'auto_delete' => $autoDelete,
        ];

        try {
            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'CLIENT-ID' => $clientId,
                'AUTHORIZATION' => "apikey {$username}:{$apiKey}",
            ])
                ->retry(
                    2,
                    app()->runningUnitTests() ? 0 : 1200,
                    fn (\Throwable $e): bool => $e instanceof ConnectionException
                        || ($e instanceof \Illuminate\Http\Client\RequestException && in_array($e->response->status(), [429, 503], true)),
                    throw: false,
                )
                ->timeout(max(15, (int) config('vision.timeout', 60)))
                ->post($endpoint, $body);
        } catch (ConnectionException $exception) {
            Log::warning('Veryfi OCR connection failed', ['error' => $exception->getMessage()]);
            throw new RuntimeException('Không kết nối được tới Veryfi OCR (quá thời gian chờ hoặc lỗi mạng). Vui lòng thử lại sau ít giây.', 0, $exception);
        }

        // 3. Ghi log nội bộ và chuyển mã lỗi HTTP sang thông báo tiếng Việt rõ ràng
        if (! $response->successful()) {
            $status = $response->status();
            $apiMessage = trim((string) ($response->json('error') ?? $response->json('message') ?? $response->json('detail') ?? ''));
            Log::warning('Veryfi OCR HTTP error', ['status' => $status, 'message' => $apiMessage]);
            throw new RuntimeException($this->friendlyHttpError($status, $apiMessage));
        }

        // 4. Kiểm tra JSON trả về và ánh xạ sang cấu trúc chuẩn ParsedReceiptData
        $data = $response->json();
        if (! is_array($data)) {
            throw new RuntimeException('Veryfi trả về dữ liệu không hợp lệ. Vui lòng thử chụp lại ảnh rõ nét hơn.');
        }

        return ParsedReceiptData::fromPayload($this->mapVeryfiResponseToPayload($data));
    }

    /**
     * Chuyển đổi JSON phản hồi của Veryfi API v8 sang mảng payload chuẩn của `ParsedReceiptData`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mapVeryfiResponseToPayload(array $data): array
    {
        $rawText = is_string($data['ocr_text'] ?? null) ? $data['ocr_text'] : '';
        $vendor = is_array($data['vendor'] ?? null) ? $data['vendor'] : [];

        // 1. Thông tin nhà cung cấp (tên, địa chỉ, mã số thuế VAT/Steuernummer)
        $supplierName = $this->cleanString($vendor['name'] ?? $vendor['raw_name'] ?? null);
        $supplierAddress = $this->cleanMultilineAddress($vendor['address'] ?? $vendor['raw_address'] ?? null);
        $supplierTaxId = $this->cleanString($vendor['vat_number'] ?? $vendor['reg_number'] ?? null)
            ?? $this->extractTaxIdFromText($rawText);

        // 2. Thời gian hóa đơn (Veryfi trả định dạng "YYYY-MM-DD HH:MM:SS"; dự phòng đọc dòng Datum Uhrzeit trên ocr_text)
        $issuedAt = $this->extractIssuedAt($data['date'] ?? null, $rawText);

        // 3. Bảng phân tích thuế (`tax_lines` từ Veryfi hoặc dự phòng đọc bảng MwSt trên ocr_text)
        $taxBreakdown = $this->extractTaxBreakdown($data['tax_lines'] ?? [], $rawText);
        $taxRateByCode = [];
        foreach ($taxBreakdown as $row) {
            if (is_string($row['code'] ?? null) && $row['code'] !== '' && is_string($row['rate'] ?? null)) {
                $taxRateByCode[strtoupper($row['code'])] = $row['rate'];
            }
        }

        // 4. Danh sách dòng mặt hàng & tách riêng dòng giảm giá / Discount-Ticket nếu có
        [$items, $voucherFromItems] = $this->extractItems($data['line_items'] ?? [], $taxRateByCode);

        // 5. Đơn vị tiền tệ, tiền trước thuế (xử lý bill châu Âu/Đức giá đã gồm thuế), tổng thuế, giảm giá và tổng bill
        $currency = $this->detectCurrency($data['currency_code'] ?? null, $rawText);
        $totalAmount = $this->normalizeMoney($data['total'] ?? null);
        $subtotalNet = $this->normalizeMoney($data['subtotal'] ?? null);
        $taxTotal = $this->normalizeMoney($data['tax'] ?? null);

        $breakdownNet = $taxBreakdown !== [] ? $this->sumColumn($taxBreakdown, 'net') : null;
        $breakdownTax = $taxBreakdown !== [] ? $this->sumColumn($taxBreakdown, 'tax') : null;

        if ($taxTotal === null && $breakdownTax !== null) {
            $taxTotal = $breakdownTax;
        }
        $taxTotal ??= '0.00';

        // Trên bill châu Âu/Đức (giá Brutto đã gồm VAT), Veryfi thường trả subtotal = total (VD: 71.14) trong khi tax > 0 (VD: 10.47).
        // Nếu subtotal + tax không khớp total thì ưu tiên lấy tổng NETTO từ tax_breakdown (VD: 8.84 + 51.83 = 60.67) hoặc total - tax.
        $subtotalNet = $this->resolvePreTaxSubtotal($subtotalNet, $taxTotal, $totalAmount, $breakdownNet);

        $discountFromVeryfi = $this->normalizePositiveMoney($data['discount'] ?? null);
        $discountFromText = $this->extractDiscountTicketFromText($rawText);
        $discountAmount = $discountFromVeryfi ?? $voucherFromItems ?? $discountFromText ?? '0.00';

        // 6. Thông tin thanh toán (payment + Bar / Rückgeld) và mã định danh POS / TSE / Barcode
        $paymentDetails = $this->extractPaymentDetails(
            is_array($data['payment'] ?? null) ? $data['payment'] : [],
            $rawText,
            $discountFromText ?? $voucherFromItems,
        );
        $tseInfo = $this->extractTseAndPosFromText($rawText, is_array($data['barcodes'] ?? null) ? $data['barcodes'] : []);
        $receiptCode = $tseInfo['barcode']
            ?? $this->cleanString($data['invoice_number'] ?? null)
            ?? $tseInfo['tse_transaction_number']
            ?? $tseInfo['bon_number'];

        $hasPositiveTax = Decimal::cents($taxTotal) > 0
            || $taxBreakdown !== []
            || collect($items)->contains(fn (array $it): bool => is_string($it['tax_rate'] ?? null) && Decimal::cents($it['tax_rate']) > 0);

        return [
            'raw_text' => $rawText,
            'receipt_code' => $receiptCode,
            'supplier' => [
                'name' => $supplierName,
                'address' => $supplierAddress,
                'tax_id' => $supplierTaxId,
            ],
            'issued_at' => $issuedAt,
            'currency' => $currency,
            'is_taxable' => $hasPositiveTax,
            'items' => $items,
            'subtotal_net' => $subtotalNet,
            'tax_total' => $taxTotal,
            'discount_amount' => $discountAmount,
            'total_amount' => $totalAmount,
            'tax_breakdown' => $taxBreakdown,
            'payment_details' => $paymentDetails,
            'tse_info' => $tseInfo,
        ];
    }

    /**
     * Ánh xạ danh sách `line_items` của Veryfi, ưu tiên dùng `normalized_description` và tách dòng giảm giá/voucher.
     *
     * @param  mixed  $rawItems
     * @param  array<string, string>  $taxRateByCode
     * @return array{0: list<array<string, mixed>>, 1: ?string}
     */
    private function extractItems(mixed $rawItems, array $taxRateByCode): array
    {
        if (! is_array($rawItems)) {
            return [[], null];
        }

        $items = [];
        $voucherAmount = null;

        foreach ($rawItems as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $rawDesc = $this->cleanString($entry['description'] ?? null);
            $rawTextLine = is_string($entry['text'] ?? null) ? trim($entry['text']) : '';
            if ($rawDesc === null) {
                $rawDesc = $rawTextLine !== '' ? trim(strtok($rawTextLine, "\n") ?: '') : null;
            }
            if ($rawDesc === null || $rawDesc === '') {
                continue;
            }

            $itemType = strtolower((string) ($entry['type'] ?? ''));
            $lineTotal = $this->normalizeMoney($entry['total'] ?? null);
            $unitPrice = $this->normalizeMoney($entry['price'] ?? null);
            $qty = Decimal::normalize($entry['quantity'] ?? 1, 3) ?? '1.000';
            $unit = $this->cleanString($entry['unit_of_measure'] ?? null);

            // Tách dòng Discount-Ticket / Voucher / dòng giảm giá sang discount_amount
            if ($itemType === 'discount' || preg_match('/^\s*(discount[\s-]*ticket|gutschein|voucher)\b/iu', $rawDesc)) {
                if ($lineTotal !== null) {
                    $voucherAmount = Decimal::normalize(ltrim($lineTotal, '-'), 2);
                }
                continue;
            }

            $cleanRaw = trim((string) preg_replace('/\s+[AB]W?\s*$/', '', $rawDesc));
            if ($cleanRaw === '') {
                $cleanRaw = $rawDesc;
            }
            // Giữ nguyên tên sản phẩm đúng như in trên bill (không dùng normalized_description do Veryfi tự viết lại)
            $normalized = $cleanRaw;
            $categoryName = $this->cleanString($entry['category'] ?? null);

            if ($unitPrice === null && $lineTotal !== null && (float) $qty === 1.0) {
                $unitPrice = $lineTotal;
            }

            $taxCode = null;
            $probe = $rawTextLine !== '' ? $rawTextLine : $rawDesc;
            if (preg_match('/\b(AW|BW|A|B)\s*$/', $probe, $m)) {
                $taxCode = strtoupper($m[1]);
            }

            $taxRate = $this->normalizeRate($entry['tax_rate'] ?? null);
            if ($taxRate === null && $taxCode !== null) {
                $taxRate = $taxRateByCode[$taxCode] ?? $taxRateByCode[$taxCode[0]] ?? null;
            }

            $items[] = [
                'raw_name' => $cleanRaw,
                'normalized_name' => $normalized,
                'category_name' => $categoryName,
                'category_slug' => null,
                'quantity' => $qty,
                'unit' => $unit,
                'unit_price' => $unitPrice,
                'tax_code' => $taxCode,
                'tax_rate' => $taxRate,
                'line_total' => $lineTotal,
            ];
        }

        return [$items, $voucherAmount];
    }

    /**
     * Đọc bảng phân tích thuế từ `tax_lines` của Veryfi hoặc dự phòng regex bảng `MwSt` trên `ocr_text`.
     * Tự động bổ sung ký hiệu thuế (`A`/`B`) từ `ocr_text` khi Veryfi trả `name = null` để map thuế suất cho từng dòng hàng.
     *
     * @return list<array<string, ?string>>
     */
    private function extractTaxBreakdown(mixed $taxLines, string $rawText): array
    {
        // Đọc bảng chú giải mã thuế -> thuế suất từ ocr_text (VD: "A 7%", "B 19%")
        $textRows = [];
        $codeByRate = [];
        if ($rawText !== '' && preg_match_all('/\b([AB])\s+(\d{1,2}(?:[,.]\d{1,2})?)\s*%\s+(\d+[,.]\d{2})\s+(\d+[,.]\d{2})\s+(\d+[,.]\d{2})\b/u', $rawText, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $code = strtoupper($m[1]);
                $rate = Decimal::normalize($m[2], 2);
                $textRows[] = [
                    'code' => $code,
                    'rate' => $rate,
                    'net' => Decimal::normalize($m[3], 2),
                    'tax' => Decimal::normalize($m[4], 2),
                    'gross' => Decimal::normalize($m[5], 2),
                ];
                if ($rate !== null) {
                    $codeByRate[$rate] = $code;
                }
            }
        }
        if ($codeByRate === [] && $rawText !== '' && preg_match_all('/(?:^|\n)\s*([AB])\s+(\d{1,2}(?:[,.]\d{1,2})?)\s*%/u', $rawText, $legendMatches, PREG_SET_ORDER)) {
            foreach ($legendMatches as $m) {
                $rate = Decimal::normalize($m[2], 2);
                if ($rate !== null) {
                    $codeByRate[$rate] = strtoupper($m[1]);
                }
            }
        }

        $rows = [];
        if (is_array($taxLines)) {
            foreach ($taxLines as $line) {
                if (! is_array($line)) {
                    continue;
                }
                $rate = $this->normalizeRate($line['rate'] ?? null);
                $code = $this->cleanString($line['name'] ?? null);
                if (($code === null || ! preg_match('/^[AB]W?$/i', $code)) && $rate !== null && isset($codeByRate[$rate])) {
                    $code = $codeByRate[$rate];
                }
                $net = $this->normalizeMoney($line['base'] ?? null);
                $tax = $this->normalizeMoney($line['total'] ?? null);
                $gross = ($net !== null && $tax !== null)
                    ? Decimal::fromCents(Decimal::cents($net) + Decimal::cents($tax))
                    : null;

                if ($rate !== null || $net !== null || $tax !== null) {
                    $rows[] = ['code' => $code, 'rate' => $rate, 'net' => $net, 'tax' => $tax, 'gross' => $gross];
                }
            }
        }

        return $rows !== [] ? $rows : $textRows;
    }

    /**
     * Xác định chính xác tiền trước thuế (`subtotal_net`) cho cả bill Mỹ (giá chưa thuế) và bill Đức/châu Âu (giá Brutto đã gồm thuế).
     */
    private function resolvePreTaxSubtotal(?string $subtotalNet, string $taxTotal, ?string $totalAmount, ?string $breakdownNet): ?string
    {
        if ($subtotalNet === null) {
            return $breakdownNet;
        }

        if ($totalAmount === null || Decimal::cents($taxTotal) <= 0) {
            return $subtotalNet;
        }

        $totalCents = Decimal::cents($totalAmount);
        $taxCents = Decimal::cents($taxTotal);
        $subCents = Decimal::cents($subtotalNet);

        // Nếu subtotal + tax đã khớp tổng bill (trong sai số 2 xu) thì giữ nguyên
        if (abs(($subCents + $taxCents) - $totalCents) <= 2) {
            return $subtotalNet;
        }

        // Ưu tiên tổng NETTO từ bảng tax_lines nếu (breakdownNet + tax) khớp tổng bill
        if ($breakdownNet !== null && abs((Decimal::cents($breakdownNet) + $taxCents) - $totalCents) <= 2) {
            return $breakdownNet;
        }

        // Trường hợp Veryfi trả subtotal bằng đúng tổng Brutto (VD: 71.14 == 71.14) -> suy ra tiền trước thuế = total - tax
        if (abs($subCents - $totalCents) <= 2 && $totalCents >= $taxCents) {
            return Decimal::fromCents($totalCents - $taxCents);
        }

        return $subtotalNet;
    }

    /**
     * Trích xuất phương thức thanh toán, tiền khách đưa (`Bar`) và tiền thừa (`Rückgeld`).
     *
     * @param  array<string, mixed>  $payment
     * @return array<string, ?string>
     */
    private function extractPaymentDetails(array $payment, string $rawText, ?string $discountTicket): array
    {
        $method = null;
        $rawType = strtolower((string) ($payment['type'] ?? ''));
        if ($rawType !== '') {
            if (str_contains($rawType, 'cash') || str_contains($rawType, 'bar')) {
                $method = 'cash';
            } elseif (preg_match('/card|visa|master|amex|debit|credit|ec|giro|discover|maestro/i', $rawType)) {
                $method = 'card';
            } elseif (preg_match('/bank|transfer|wire|sepa|ach/i', $rawType)) {
                $method = 'transfer';
            }
        }

        $cashGiven = null;
        $changeAmount = null;
        if ($rawText !== '') {
            if (preg_match('/(?:^|\n)\s*Bar\b[^\n\d-]*(\d+[,.]\d{2})\b/iu', $rawText, $m)) {
                $cashGiven = Decimal::normalize($m[1], 2);
                $method ??= 'cash';
            }
            if (preg_match('/R[uü]ckgeld[\s\S]{0,40}?(-?\d+[,.]\d{2})/iu', $rawText, $m)) {
                $changeAmount = Decimal::normalize($m[1], 2);
                $method = 'cash';
            } elseif ($method === null && preg_match('/\b(EC-Karte|Girocard|Kartenzahlung|Mastercard|Visa)\b/iu', $rawText)) {
                $method = 'card';
            } elseif ($method === null && preg_match('/\b(Überweisung|Chuyển khoản)\b/iu', $rawText)) {
                $method = 'transfer';
            }
        }

        if ($cashGiven !== null && $changeAmount !== null) {
            $method = 'cash';
        }

        return [
            'method' => $method,
            'cash_given' => $cashGiven,
            'change_amount' => $changeAmount,
            'discount_ticket_amount' => $discountTicket ?? '0.00',
        ];
    }

    /**
     * Đọc mã vạch từ mảng `barcodes` của Veryfi cùng thông tin `Pos / Bed / Bon` và `TSE` trên `ocr_text`.
     *
     * @param  array<int, mixed>  $barcodes
     * @return array<string, ?string>
     */
    private function extractTseAndPosFromText(string $rawText, array $barcodes): array
    {
        $barcode = null;
        foreach ($barcodes as $entry) {
            $val = is_array($entry) ? $this->cleanString($entry['data'] ?? $entry['value'] ?? null) : null;
            if ($val !== null) {
                $barcode = $val;
                break;
            }
        }

        $tseTx = null;
        $pos = null;
        $cashier = null;
        $bon = null;

        if ($rawText !== '') {
            if ($barcode === null && preg_match('/(?:^|\n)\s*(\d{16,26})\s*(?:\n|$)/', $rawText, $m)) {
                $barcode = $m[1];
            }
            if (preg_match('/TSE[\s-]*Transaktionsnummer\s*[:#]?\s*(\d+)/iu', $rawText, $m)) {
                $tseTx = $m[1];
            }

            // Dạng bảng 2 dòng trên bill EDEKA / Marktkauf (có thể kèm "Datum Uhrzeit" ở đầu dòng):
            if (preg_match('/Pos\s+Bed(?:iener)?\s+Bon[^\n]*\n(?:[^\n]*?\b\d{2}\.\d{2}\.\d{2,4}\s+\d{2}:\d{2}(?::\d{2})?\s+)?[^\n\d]*(\d{1,6})\s+(\d{1,6})\s+(\d{1,10})\b/iu', $rawText, $m)) {
                $pos = $m[1];
                $cashier = $m[2];
                $bon = $m[3];
            } else {
                if (preg_match('/\bPos\.?[ \t]*[:#-]?[ \t]*(\d{1,6})\b(?!\.)/iu', $rawText, $m)) {
                    $pos = $m[1];
                }
                if (preg_match('/\bBed(?:iener)?\.?[ \t]*[:#-]?[ \t]*(\d{1,6})\b(?!\.)/iu', $rawText, $m)) {
                    $cashier = $m[1];
                }
                if (preg_match('/\bBon(?:nummer|-Nr\.?)?[ \t]*[:#-]?[ \t]*(\d{1,10})\b(?!\.)/iu', $rawText, $m)) {
                    $bon = $m[1];
                }
            }
        }

        return [
            'barcode' => $barcode,
            'tse_transaction_number' => $tseTx,
            'pos_terminal' => $pos,
            'cashier_code' => $cashier,
            'bon_number' => $bon,
        ];
    }

    /** Chuẩn hóa ngày giờ từ trường `date` của Veryfi hoặc dự phòng dòng `Datum Uhrzeit` trên `ocr_text`. */
    private function extractIssuedAt(mixed $dateField, string $rawText): ?string
    {
        $val = $this->cleanString($dateField);
        if ($val !== null) {
            return $val;
        }

        if ($rawText !== '' && preg_match('/\b(\d{2})\.(\d{2})\.(\d{2,4})\s+(\d{2}:\d{2})(?::(\d{2}))?\b/', $rawText, $m)) {
            $year = strlen($m[3]) === 2 ? '20'.$m[3] : $m[3];
            $sec = $m[5] ?? '00';

            return "{$year}-{$m[2]}-{$m[1]} {$m[4]}:{$sec}";
        }

        return null;
    }

    /** Xác định mã tiền tệ ISO 3 ký tự từ `currency_code` của Veryfi hoặc ký hiệu tiền tệ trong `ocr_text`. */
    private function detectCurrency(mixed $currencyCode, string $rawText): string
    {
        $code = $this->cleanString($currencyCode);
        if ($code !== null && strlen($code) === 3) {
            return strtoupper($code);
        }
        if (str_contains($rawText, 'EUR') || str_contains($rawText, '€')) {
            return 'EUR';
        }
        if (str_contains($rawText, 'VND') || str_contains($rawText, '₫')) {
            return 'VND';
        }

        return 'EUR';
    }

    /** Đọc mã số thuế (`Steuernummer`, `USt-ID`, `MST`) từ `ocr_text` khi Veryfi không có `vat_number`. */
    private function extractTaxIdFromText(string $rawText): ?string
    {
        if ($rawText === '') {
            return null;
        }
        if (preg_match('/(?:Steuernummer|USt-?Id(?:Nr\.?)?|MST|Mã số thuế)\s*[:#]?\s*([A-Z]{2}\s*\d{8,12}|[\d\/-]{9,18})/iu', $rawText, $m)) {
            return trim($m[1]);
        }

        return null;
    }

    /** Đọc giá trị `Discount-Ticket` / voucher trên `ocr_text`. */
    private function extractDiscountTicketFromText(string $rawText): ?string
    {
        if ($rawText === '') {
            return null;
        }
        if (preg_match('/Discount[\s-]*Ticket[^\n\d]*(\d+[,.]\d{2})/iu', $rawText, $m)) {
            return Decimal::normalize($m[1], 2);
        }

        return null;
    }

    /** Chuẩn hóa chuỗi văn bản một dòng; trả về null nếu rỗng. */
    private function cleanString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $trimmed === '' ? null : $trimmed;
    }

    /** Gộp địa chỉ nhiều dòng thành một chuỗi phân cách bằng dấu phẩy. */
    private function cleanMultilineAddress(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return trim((string) preg_replace('/\s*\n\s*/', ', ', $trimmed));
    }

    /** Chuẩn hóa số tiền về chuỗi thập phân 2 chữ số lẻ. */
    private function normalizeMoney(mixed $value): ?string
    {
        if (is_int($value) || is_float($value) || (is_string($value) && trim($value) !== '')) {
            return Decimal::normalize($value, 2);
        }

        return null;
    }

    /** Chuẩn hóa số tiền giảm giá không âm (chuyển trị tuyệt đối nếu API trả số âm; bỏ qua nếu bằng 0). */
    private function normalizePositiveMoney(mixed $value): ?string
    {
        $norm = $this->normalizeMoney($value);
        if ($norm === null || Decimal::cents($norm) === 0) {
            return null;
        }

        return Decimal::cents($norm) < 0 ? Decimal::normalize(ltrim($norm, '-'), 2) : $norm;
    }

    /** Chuẩn hóa thuế suất (tự quy đổi tỷ lệ thập phân như `0.07` thành `7.00`). */
    private function normalizeRate(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $rate = (float) $value;
            if ($rate > 0 && $rate < 1) {
                $rate *= 100;
            }

            return Decimal::normalize($rate, 2);
        }
        if (is_string($value) && preg_match('/(\d{1,2}(?:[,.]\d{1,2})?)/', $value, $m)) {
            return Decimal::normalize($m[1], 2);
        }

        return null;
    }

    /** Cộng tổng một cột tiền trong bảng `tax_breakdown`. */
    private function sumColumn(array $rows, string $column): ?string
    {
        $cents = 0;
        $hasAny = false;
        foreach ($rows as $row) {
            if (is_string($row[$column] ?? null)) {
                $cents += Decimal::cents($row[$column]);
                $hasAny = true;
            }
        }

        return $hasAny ? Decimal::fromCents($cents) : null;
    }

    /** Chuyển mã lỗi HTTP từ Veryfi sang thông báo tiếng Việt thân thiện cho người dùng. */
    private function friendlyHttpError(int $status, string $apiMessage = ''): string
    {
        $lower = strtolower($apiMessage);
        if ($status === 429 || str_contains($lower, 'limit') || str_contains($lower, 'quota')) {
            return 'Đã chạm giới hạn lượt quét gói Veryfi Free (100 hóa đơn/tháng). Vui lòng kiểm tra hạn mức trên trang Veryfi hoặc chuyển driver khác.';
        }

        return match (true) {
            in_array($status, [500, 502, 503, 504], true) => 'Dịch vụ Veryfi OCR đang quá tải tạm thời. Vui lòng thử quét lại sau ít giây.',
            in_array($status, [401, 403], true) => 'Không thể xác thực với Veryfi. Vui lòng kiểm tra lại Client ID, Username và API Key trong Quản lý API AI.',
            $status === 400 => 'Ảnh hoặc yêu cầu gửi lên Veryfi không hợp lệ. Vui lòng thử lại với ảnh JPG, PNG hoặc WebP rõ nét hơn.',
            default => 'Không thể quét hóa đơn bằng Veryfi lúc này (mã lỗi '.$status.'). Vui lòng thử lại sau.',
        };
    }
}
