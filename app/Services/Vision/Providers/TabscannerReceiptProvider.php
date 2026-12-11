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
 * Driver trích xuất hóa đơn sử dụng Tabscanner Receipt OCR API v2 (`api.tabscanner.com`).
 *
 * - Quy trình bất đồng bộ 2 bước:
 *   1. `POST /api/2/process` (header `apikey`, multipart `file`) -> nhận `token`.
 *   2. Polling `GET /api/result/{token}` cho tới khi `status = done` (hoặc `code = 202`) -> đọc mảng `result`.
 * - Hỗ trợ gói miễn phí Tabscanner Starter (200 lượt/tháng), tương thích cả hóa đơn Mỹ/Việt lẫn *Kassenbon* Đức
 *   (tự xử lý giá Brutto đã gồm VAT, `Discount-Ticket`, `cash`/`change`, `Pos / Bed / Bon` và map thuế suất `7%` / `19%`).
 */
final class TabscannerReceiptProvider implements ReceiptVisionProviderInterface
{
    public function __construct(
        private ?VisionCredential $credential = null,
    ) {}

    /** Trả về tên định danh driver ('tabscanner'). */
    public function name(): string
    {
        return 'tabscanner';
    }

    /** Trả về tên định danh phiên bản API Tabscanner để lưu vết kiểm toán. */
    public function model(): string
    {
        $configured = trim((string) ($this->credential?->model ?? ''));

        return $configured !== '' ? $configured : (string) config('vision.tabscanner.model', 'tabscanner-v2');
    }

    /**
     * Gửi ảnh hóa đơn lên Tabscanner v2, polling kết quả theo `token` và ánh xạ sang `ParsedReceiptData`.
     */
    public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
    {
        // 1. Kiểm tra khóa API Tabscanner trước khi gửi yêu cầu
        $apiKey = trim((string) ($this->credential?->apiKey ?? config('vision.tabscanner.api_key')));
        if ($apiKey === '') {
            throw new RuntimeException('Hệ thống Tabscanner chưa được cấu hình đầy đủ API Key.');
        }

        $defaultProcessUrl = (string) config('vision.tabscanner.process_url', 'https://api.tabscanner.com/api/2/process');
        $defaultResultUrl = (string) config('vision.tabscanner.result_url', 'https://api.tabscanner.com/api/result');
        $processUrl = $this->credential !== null ? $this->credential->extraString('process_url', $defaultProcessUrl) : $defaultProcessUrl;
        $resultBaseUrl = rtrim($this->credential !== null ? $this->credential->extraString('result_url', $defaultResultUrl) : $defaultResultUrl, '/');
        $region = $this->credential !== null
            ? $this->credential->extraString('region', (string) config('vision.tabscanner.region', ''))
            : trim((string) config('vision.tabscanner.region', ''));
        $timeout = max(15, (int) config('vision.timeout', 60));

        $ext = match (strtolower($mimeType)) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        // 2. Gửi ảnh multipart tới `/api/2/process` để lấy token hàng chờ
        $formFields = ['documentType' => 'receipt'];
        if ($region !== '') {
            $formFields['region'] = strtolower($region);
        }

        try {
            $submit = Http::withHeaders([
                'apikey' => $apiKey,
                'Accept' => 'application/json',
            ])
                ->retry(
                    2,
                    app()->runningUnitTests() ? 0 : 1200,
                    fn (\Throwable $e): bool => $e instanceof ConnectionException
                        || ($e instanceof \Illuminate\Http\Client\RequestException && in_array($e->response->status(), [429, 503], true)),
                    throw: false,
                )
                ->timeout($timeout)
                ->attach('file', $imageBytes, 'receipt.'.$ext)
                ->post($processUrl, $formFields);
        } catch (ConnectionException $exception) {
            Log::warning('Tabscanner process connection failed', ['error' => $exception->getMessage()]);
            throw new RuntimeException('Không kết nối được tới Tabscanner OCR (quá thời gian chờ hoặc lỗi mạng). Vui lòng thử lại sau ít giây.', 0, $exception);
        }

        if (! $submit->successful()) {
            $status = $submit->status();
            $apiMessage = trim((string) ($submit->json('message') ?? $submit->json('error') ?? ''));
            Log::warning('Tabscanner process HTTP error', ['status' => $status, 'message' => $apiMessage]);
            throw new RuntimeException($this->friendlyError($status, $apiMessage));
        }

        $submitData = $submit->json();
        $code = (int) ($submitData['code'] ?? $submitData['status_code'] ?? 200);
        if (($submitData['success'] ?? true) === false || $code >= 400) {
            $apiMessage = trim((string) ($submitData['message'] ?? $submitData['error'] ?? ''));
            Log::warning('Tabscanner process API error', ['code' => $code, 'message' => $apiMessage]);
            throw new RuntimeException($this->friendlyError($code, $apiMessage));
        }

        // Nếu Tabscanner trả trực tiếp mảng result thì dùng luôn; ngược lại polling theo token
        $result = is_array($submitData['result'] ?? null) ? $submitData['result'] : null;
        if ($result === null) {
            $token = trim((string) ($submitData['token'] ?? ''));
            if ($token === '') {
                throw new RuntimeException('Tabscanner không trả về mã theo dõi xử lý (token). Vui lòng thử lại.');
            }
            $result = $this->pollResult("{$resultBaseUrl}/{$token}", $apiKey, $timeout);
        }

        // 3. Ánh xạ mảng `result` của Tabscanner sang DTO chuẩn `ParsedReceiptData`
        return ParsedReceiptData::fromPayload($this->mapResultToPayload($result));
    }

    /**
     * Polling trạng thái kết quả tại `GET /api/result/{token}` cho tới khi `done` (hoặc `code = 202`), thất bại hoặc hết timeout.
     *
     * @return array<string, mixed>
     */
    private function pollResult(string $resultUrl, string $apiKey, int $timeout): array
    {
        $deadline = microtime(true) + $timeout;
        $maxPolls = app()->runningUnitTests() ? 10 : 60;

        for ($attempt = 0; $attempt < $maxPolls; $attempt++) {
            if ($attempt > 0 && ! app()->runningUnitTests()) {
                usleep(1_000_000); // ~1 giây mỗi lần hỏi
            }
            if (microtime(true) > $deadline && $attempt > 0) {
                break;
            }

            try {
                $poll = Http::withHeaders([
                    'apikey' => $apiKey,
                    'Accept' => 'application/json',
                ])
                    ->timeout(min(30, $timeout))
                    ->get($resultUrl);
            } catch (ConnectionException $exception) {
                Log::warning('Tabscanner result polling connection failed', ['error' => $exception->getMessage()]);
                throw new RuntimeException('Mất kết nối trong lúc chờ Tabscanner xử lý ảnh hóa đơn. Vui lòng thử lại.', 0, $exception);
            }

            if (! $poll->successful()) {
                $status = $poll->status();
                $apiMessage = trim((string) ($poll->json('message') ?? $poll->json('error') ?? ''));
                Log::warning('Tabscanner poll HTTP error', ['status' => $status, 'message' => $apiMessage]);
                throw new RuntimeException($this->friendlyError($status, $apiMessage));
            }

            $body = $poll->json();
            $statusText = strtolower((string) ($body['status'] ?? ''));
            $code = (int) ($body['code'] ?? $body['status_code'] ?? 0);

            if ($statusText === 'pending' || $code === 301 || $code === 1) {
                continue;
            }

            if ($statusText === 'failed' || ($body['success'] ?? true) === false || $code === 300 || $code >= 400) {
                $apiMessage = trim((string) ($body['message'] ?? $body['error'] ?? ''));
                Log::warning('Tabscanner processing failed', ['status' => $statusText, 'code' => $code, 'message' => $apiMessage]);
                throw new RuntimeException($this->friendlyError($code >= 400 ? $code : 400, $apiMessage));
            }

            if (($statusText === 'done' || $code === 202 || $code === 3 || $code === 200) && is_array($body['result'] ?? null)) {
                return $body['result'];
            }
        }

        throw new RuntimeException('Tabscanner xử lý quá thời gian chờ. Vui lòng thử lại sau ít giây.');
    }

    /**
     * Chuyển đổi đối tượng `result` của Tabscanner sang payload chuẩn của `ParsedReceiptData`.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function mapResultToPayload(array $result): array
    {
        $rawText = $this->extractRawText($result);

        // 1. Thông tin nhà cung cấp (tên, địa chỉ và mã số thuế)
        $supplierName = $this->cleanString($result['establishment'] ?? $result['merchantName'] ?? null);
        $supplierAddress = $this->extractAddress($result);
        $supplierTaxId = $this->cleanString($result['taxNumber'] ?? $result['vatNumber'] ?? null)
            ?? $this->extractTaxIdFromText($rawText);

        // 2. Thời gian hóa đơn (ưu tiên dateISO hoặc ghép date + time, dự phòng Datum Uhrzeit trên raw_text)
        $issuedAt = $this->extractIssuedAt($result, $rawText);

        // 3. Bảng phân tích thuế (hỗ trợ cả `taxes` dạng mảng số/đối tượng lẫn bảng MwSt trên raw_text)
        $taxBreakdown = $this->extractTaxBreakdown($result, $rawText);
        $taxRateByCode = [];
        foreach ($taxBreakdown as $row) {
            if (is_string($row['code'] ?? null) && $row['code'] !== '' && is_string($row['rate'] ?? null)) {
                $taxRateByCode[strtoupper($row['code'])] = $row['rate'];
            }
        }

        // 4. Danh sách mặt hàng (`lineItems`) & tách dòng Discount-Ticket nếu có
        [$items, $voucherFromItems] = $this->extractItems($result['lineItems'] ?? [], $taxRateByCode);

        // 5. Đơn vị tiền tệ, tổng bill, tổng thuế, giảm giá và chuẩn hóa tiền trước thuế (Brutto vs Netto)
        $currency = $this->detectCurrency($result['currency'] ?? null, $rawText);
        $totalAmount = $this->normalizeMoney($result['total'] ?? null);
        $subtotalNet = $this->normalizeMoney($result['subTotal'] ?? $result['subtotal'] ?? null);
        $taxTotal = $this->extractTaxTotal($result, $taxBreakdown);

        $breakdownNet = $taxBreakdown !== [] ? $this->sumColumn($taxBreakdown, 'net') : null;
        $subtotalNet = $this->resolvePreTaxSubtotal($subtotalNet, $taxTotal, $totalAmount, $breakdownNet);

        $discountFromApi = $this->extractDiscountTotal($result);
        $discountFromText = $this->extractDiscountTicketFromText($rawText);
        $discountAmount = $discountFromApi ?? $voucherFromItems ?? $discountFromText ?? '0.00';

        // 6. Thông tin thanh toán (`paymentMethod`, `cash`, `change` + Bar / Rückgeld) và POS / TSE / Barcode
        $paymentDetails = $this->extractPaymentDetails($result, $rawText, $discountFromText ?? $voucherFromItems);
        $tseInfo = $this->extractTseAndPosFromText($rawText, is_array($result['barcodes'] ?? null) ? $result['barcodes'] : []);
        $receiptCode = $tseInfo['barcode']
            ?? $this->cleanString($result['receiptNumber'] ?? $result['documentNumber'] ?? null)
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
     * Ánh xạ mảng `lineItems` của Tabscanner (hỗ trợ cả `desc`/`descClean`, `qty`/`quantity`, `lineTotal`/`total`).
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
            $rawDesc = $this->cleanString($entry['desc'] ?? $entry['description'] ?? $entry['descClean'] ?? null);
            if ($rawDesc === null) {
                continue;
            }

            $lineTotal = $this->normalizeMoney($entry['lineTotal'] ?? $entry['total'] ?? null);
            $unitPrice = $this->normalizeMoney($entry['price'] ?? $entry['unitPrice'] ?? null);
            $qtyRaw = $entry['qty'] ?? $entry['quantity'] ?? 1;
            $qty = Decimal::normalize(($qtyRaw === 0 || $qtyRaw === '0' || $qtyRaw === null || $qtyRaw === '') ? 1 : $qtyRaw, 3) ?? '1.000';
            $unit = $this->cleanString($entry['unit'] ?? null);

            // Tách dòng giảm giá / Discount-Ticket sang discount_amount
            if (preg_match('/^\s*(discount[\s-]*ticket|gutschein|voucher)\b/iu', $rawDesc)) {
                if ($lineTotal !== null) {
                    $voucherAmount = Decimal::normalize(ltrim($lineTotal, '-'), 2);
                }
                continue;
            }

            $taxCode = $this->cleanString($entry['taxCode'] ?? null);
            if ($taxCode === null && preg_match('/\b(AW|BW|A|B)\s*$/', $rawDesc, $m)) {
                $taxCode = strtoupper($m[1]);
            }

            $cleanRaw = trim((string) preg_replace('/\s+[AB]W?\s*$/', '', $rawDesc));
            if ($cleanRaw === '') {
                $cleanRaw = $rawDesc;
            }
            // Giữ nguyên tên sản phẩm đúng như in trên bill (không dùng descClean do Tabscanner tự viết lại)
            $normalized = $cleanRaw;

            if ($unitPrice === null && $lineTotal !== null && (float) $qty === 1.0) {
                $unitPrice = $lineTotal;
            }

            $taxRate = $this->normalizeRate($entry['taxRate'] ?? null);
            if ($taxRate === null && $taxCode !== null) {
                $taxRate = $taxRateByCode[$taxCode] ?? $taxRateByCode[$taxCode[0]] ?? null;
            }

            $items[] = [
                'raw_name' => $cleanRaw,
                'normalized_name' => $normalized,
                'category_name' => $this->cleanString($entry['category'] ?? null),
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
     * Đọc bảng thuế từ `taxes` của Tabscanner kết hợp bảng `MwSt` trên `raw_text`.
     *
     * @param  array<string, mixed>  $result
     * @return list<array<string, ?string>>
     */
    private function extractTaxBreakdown(array $result, string $rawText): array
    {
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
        $rawTaxes = $result['taxes'] ?? null;
        if (is_array($rawTaxes)) {
            foreach ($rawTaxes as $entry) {
                if (is_array($entry)) {
                    $rate = $this->normalizeRate($entry['rate'] ?? $entry['taxRate'] ?? null);
                    $code = $this->cleanString($entry['code'] ?? $entry['desc'] ?? $entry['name'] ?? null);
                    if (($code === null || ! preg_match('/^[AB]W?$/i', $code)) && $rate !== null && isset($codeByRate[$rate])) {
                        $code = $codeByRate[$rate];
                    }
                    $net = $this->normalizeMoney($entry['net'] ?? $entry['base'] ?? null);
                    $tax = $this->normalizeMoney($entry['amount'] ?? $entry['value'] ?? $entry['total'] ?? null);
                    $gross = ($net !== null && $tax !== null)
                        ? Decimal::fromCents(Decimal::cents($net) + Decimal::cents($tax))
                        : null;
                    if ($rate !== null || $net !== null || $tax !== null) {
                        $rows[] = ['code' => $code, 'rate' => $rate, 'net' => $net, 'tax' => $tax, 'gross' => $gross];
                    }
                }
            }
        }

        if ($rows !== [] && $textRows !== [] && $this->sumColumn($rows, 'net') === null) {
            return $textRows;
        }

        return $rows !== [] ? $rows : $textRows;
    }

    /** Tính tổng tiền thuế từ `tax`, mảng `taxes` (số hoặc đối tượng) hoặc `tax_breakdown`. */
    private function extractTaxTotal(array $result, array $taxBreakdown): string
    {
        $direct = $this->normalizeMoney($result['tax'] ?? null);
        if ($direct !== null && Decimal::cents($direct) !== 0) {
            return $direct;
        }

        $rawTaxes = $result['taxes'] ?? null;
        if (is_int($rawTaxes) || is_float($rawTaxes) || is_string($rawTaxes)) {
            $scalarTax = $this->normalizeMoney($rawTaxes);
            if ($scalarTax !== null) {
                return $scalarTax;
            }
        } elseif (is_array($rawTaxes) && $rawTaxes !== []) {
            $cents = 0;
            $hasNum = false;
            foreach ($rawTaxes as $entry) {
                $val = is_array($entry)
                    ? ($entry['amount'] ?? $entry['value'] ?? $entry['total'] ?? null)
                    : $entry;
                $norm = $this->normalizeMoney($val);
                if ($norm !== null) {
                    $cents += Decimal::cents($norm);
                    $hasNum = true;
                }
            }
            if ($hasNum) {
                return Decimal::fromCents($cents);
            }
        }

        $breakdownTax = $taxBreakdown !== [] ? $this->sumColumn($taxBreakdown, 'tax') : null;

        return $breakdownTax ?? $direct ?? '0.00';
    }

    /** Tính tổng giảm giá từ `discount` hoặc mảng `discounts` của Tabscanner. */
    private function extractDiscountTotal(array $result): ?string
    {
        $direct = $this->normalizePositiveMoney($result['discount'] ?? null);
        if ($direct !== null) {
            return $direct;
        }

        $discounts = $result['discounts'] ?? null;
        if (is_array($discounts) && $discounts !== []) {
            $cents = 0;
            foreach ($discounts as $entry) {
                $val = is_array($entry) ? ($entry['amount'] ?? $entry['value'] ?? $entry['lineTotal'] ?? null) : $entry;
                $norm = $this->normalizePositiveMoney($val);
                if ($norm !== null) {
                    $cents += Decimal::cents($norm);
                }
            }
            if ($cents > 0) {
                return Decimal::fromCents($cents);
            }
        }

        return null;
    }

    /** Chuẩn hóa tiền trước thuế (`subtotal_net`) cho cả bill Mỹ lẫn bill Đức/châu Âu đã gồm VAT (Brutto). */
    private function resolvePreTaxSubtotal(?string $subtotalNet, string $taxTotal, ?string $totalAmount, ?string $breakdownNet): ?string
    {
        if ($subtotalNet === null) {
            if ($breakdownNet !== null) {
                return $breakdownNet;
            }
            if ($totalAmount !== null && Decimal::cents($taxTotal) > 0 && Decimal::cents($totalAmount) >= Decimal::cents($taxTotal)) {
                return Decimal::fromCents(Decimal::cents($totalAmount) - Decimal::cents($taxTotal));
            }

            return null;
        }

        if ($totalAmount === null || Decimal::cents($taxTotal) <= 0) {
            return $subtotalNet;
        }

        $totalCents = Decimal::cents($totalAmount);
        $taxCents = Decimal::cents($taxTotal);
        $subCents = Decimal::cents($subtotalNet);

        if (abs(($subCents + $taxCents) - $totalCents) <= 2) {
            return $subtotalNet;
        }
        if ($breakdownNet !== null && abs((Decimal::cents($breakdownNet) + $taxCents) - $totalCents) <= 2) {
            return $breakdownNet;
        }
        if (abs($subCents - $totalCents) <= 2 && $totalCents >= $taxCents) {
            return Decimal::fromCents($totalCents - $taxCents);
        }

        return $subtotalNet;
    }

    /**
     * Trích xuất thông tin thanh toán từ `paymentMethod`, `cash`, `change` của Tabscanner kết hợp `Bar / Rückgeld` trên `raw_text`.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, ?string>
     */
    private function extractPaymentDetails(array $result, string $rawText, ?string $discountTicket): array
    {
        $method = null;
        $rawMethod = strtolower((string) ($this->cleanString($result['paymentMethod'] ?? null) ?? ''));
        if ($rawMethod !== '') {
            if (str_contains($rawMethod, 'cash') || str_contains($rawMethod, 'bar')) {
                $method = 'cash';
            } elseif (preg_match('/card|visa|master|amex|debit|credit|ec|giro/i', $rawMethod)) {
                $method = 'card';
            } elseif (preg_match('/bank|transfer|wire|sepa/i', $rawMethod)) {
                $method = 'transfer';
            }
        }

        $cashGiven = $this->normalizePositiveMoney($result['cash'] ?? null);
        $changeRaw = $this->normalizeMoney($result['change'] ?? null);
        $changeAmount = ($changeRaw !== null && Decimal::cents($changeRaw) !== 0) ? $changeRaw : null;

        if ($rawText !== '') {
            if ($cashGiven === null && preg_match('/(?:^|\n)\s*Bar\b[^\n\d-]*(\d+[,.]\d{2})\b/iu', $rawText, $m)) {
                $cashGiven = Decimal::normalize($m[1], 2);
                $method ??= 'cash';
            }
            if ($changeAmount === null && preg_match('/R[uü]ckgeld[\s\S]{0,40}?(-?\d+[,.]\d{2})/iu', $rawText, $m)) {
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
        } elseif ($cashGiven !== null && $method === null) {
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
     * Đọc mã vạch từ mảng `barcodes` và thông tin `Pos / Bed / Bon`, `TSE` trên `raw_text`.
     *
     * @param  array<int, mixed>  $barcodes
     * @return array<string, ?string>
     */
    private function extractTseAndPosFromText(string $rawText, array $barcodes): array
    {
        $barcode = null;
        foreach ($barcodes as $entry) {
            $val = is_string($entry)
                ? $this->cleanString($entry)
                : (is_array($entry) ? $this->cleanString($entry['data'] ?? $entry['value'] ?? $entry['code'] ?? null) : null);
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

    /** Lấy `rawText` từ Tabscanner hoặc tự dựng lại văn bản tóm tắt từ các dòng trích xuất nếu API không trả chuỗi OCR gốc. */
    private function extractRawText(array $result): string
    {
        foreach (['rawText', 'ocrText', 'text'] as $key) {
            if (is_string($result[$key] ?? null) && trim($result[$key]) !== '') {
                return trim($result[$key]);
            }
        }

        $lines = [];
        if (is_string($result['establishment'] ?? null) && trim($result['establishment']) !== '') {
            $lines[] = trim($result['establishment']);
        }
        if (is_string($result['address'] ?? null) && trim($result['address']) !== '') {
            $lines[] = trim($result['address']);
        }
        foreach (($result['lineItems'] ?? []) as $item) {
            if (is_array($item)) {
                $desc = trim((string) ($item['desc'] ?? $item['description'] ?? $item['descClean'] ?? ''));
                $tot = $item['lineTotal'] ?? $item['total'] ?? '';
                if ($desc !== '') {
                    $lines[] = trim($desc.' '.$tot);
                }
            }
        }
        foreach (($result['summaryItems'] ?? []) as $sumItem) {
            if (is_array($sumItem) && is_string($sumItem['desc'] ?? null) && trim($sumItem['desc']) !== '') {
                $lines[] = trim($sumItem['desc'].' '.($sumItem['lineTotal'] ?? ''));
            }
        }

        return implode("\n", $lines);
    }

    /** Ghép ngày giờ từ `dateISO` / `date` + `time` của Tabscanner hoặc dự phòng `Datum Uhrzeit` trên `raw_text`. */
    private function extractIssuedAt(array $result, string $rawText): ?string
    {
        $dateIso = $this->cleanString($result['dateISO'] ?? null);
        if ($dateIso !== null) {
            return $dateIso;
        }
        $date = $this->cleanString($result['date'] ?? null);
        $time = $this->cleanString($result['time'] ?? null);
        if ($date !== null) {
            if ($time !== null && ! str_contains($date, ':')) {
                $normTime = strlen($time) === 5 ? $time.':00' : $time;

                return "{$date} {$normTime}";
            }

            return $date;
        }

        if ($rawText !== '' && preg_match('/\b(\d{2})\.(\d{2})\.(\d{2,4})\s+(\d{2}:\d{2})(?::(\d{2}))?\b/', $rawText, $m)) {
            $year = strlen($m[3]) === 2 ? '20'.$m[3] : $m[3];
            $sec = $m[5] ?? '00';

            return "{$year}-{$m[2]}-{$m[1]} {$m[4]}:{$sec}";
        }

        return null;
    }

    /** Đọc địa chỉ nhà cung cấp từ `address` hoặc ghép `addressNorm`. */
    private function extractAddress(array $result): ?string
    {
        if (is_string($result['address'] ?? null) && trim($result['address']) !== '') {
            return trim((string) preg_replace('/\s*\n\s*/', ', ', trim($result['address'])));
        }
        $norm = is_array($result['addressNorm'] ?? null) ? $result['addressNorm'] : [];
        $parts = array_filter([
            trim(($norm['number'] ?? '').' '.($norm['street'] ?? '')),
            trim(($norm['postcode'] ?? '').' '.($norm['city'] ?? '')),
            $norm['country'] ?? null,
        ], fn ($v): bool => is_string($v) && trim($v) !== '');

        return $parts !== [] ? implode(', ', $parts) : null;
    }

    /** Xác định mã tiền tệ ISO 3 ký tự từ `currency` hoặc suy ra từ `raw_text`. */
    private function detectCurrency(mixed $currency, string $rawText): string
    {
        $code = $this->cleanString($currency);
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

    /** Đọc mã số thuế (`Steuernummer`, `USt-ID`, `MST`) từ `raw_text`. */
    private function extractTaxIdFromText(string $rawText): ?string
    {
        if ($rawText !== '' && preg_match('/(?:Steuernummer|USt-?Id(?:Nr\.?)?|MST|Mã số thuế)\s*[:#]?\s*([A-Z]{2}\s*\d{8,12}|[\d\/-]{9,18})/iu', $rawText, $m)) {
            return trim($m[1]);
        }

        return null;
    }

    /** Đọc giá trị `Discount-Ticket` / voucher trên `raw_text`. */
    private function extractDiscountTicketFromText(string $rawText): ?string
    {
        if ($rawText !== '' && preg_match('/Discount[\s-]*Ticket[^\n\d]*(\d+[,.]\d{2})/iu', $rawText, $m)) {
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

    /** Chuẩn hóa số tiền thập phân 2 chữ số lẻ. */
    private function normalizeMoney(mixed $value): ?string
    {
        if (is_int($value) || is_float($value) || (is_string($value) && trim($value) !== '')) {
            return Decimal::normalize($value, 2);
        }

        return null;
    }

    /** Chuẩn hóa số tiền dương (bỏ qua nếu bằng 0). */
    private function normalizePositiveMoney(mixed $value): ?string
    {
        $norm = $this->normalizeMoney($value);
        if ($norm === null || Decimal::cents($norm) === 0) {
            return null;
        }

        return Decimal::cents($norm) < 0 ? Decimal::normalize(ltrim($norm, '-'), 2) : $norm;
    }

    /** Chuẩn hóa thuế suất (tự quy đổi dạng thập phân `0.07` thành `7.00`). */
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

    /** Chuyển mã lỗi HTTP / Tabscanner sang thông báo tiếng Việt thân thiện cho người dùng. */
    private function friendlyError(int $code, string $apiMessage = ''): string
    {
        $lower = strtolower($apiMessage);
        if (in_array($code, [402, 429], true) || str_contains($lower, 'credit') || str_contains($lower, 'limit') || str_contains($lower, 'quota')) {
            return 'Tài khoản Tabscanner đã hết lượt quét (gói miễn phí 200 lượt/tháng) hoặc tạm chạm giới hạn tốc độ. Vui lòng kiểm tra dashboard.tabscanner.com.';
        }

        return match (true) {
            in_array($code, [500, 502, 503, 504], true) => 'Dịch vụ Tabscanner OCR đang quá tải tạm thời. Vui lòng thử quét lại sau ít giây.',
            in_array($code, [401, 403], true) => 'Không thể xác thực với Tabscanner. Vui lòng kiểm tra lại API Key trong Quản lý API AI.',
            $code === 400 => 'Ảnh gửi lên Tabscanner không hợp lệ hoặc không đọc được. Vui lòng chụp lại ảnh JPG/PNG rõ nét hơn.',
            default => 'Không thể quét hóa đơn bằng Tabscanner lúc này (mã lỗi '.$code.'). Vui lòng thử lại sau.',
        };
    }
}
