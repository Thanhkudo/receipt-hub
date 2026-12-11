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
 * Driver trích xuất hóa đơn sử dụng Mindee Receipt OCR API.
 *
 * - Tự động hỗ trợ cả 2 phiên bản API chính thức của Mindee:
 *   1. **Mindee V2 (`api-v2.mindee.net`)** khi có khai báo Model ID (tạo từ app.mindee.com mới):
 *      gửi `POST /v2/products/extraction/enqueue` kèm `raw_text=true`, polling `status_url`/`polling_url` và đọc `result_url`.
 *   2. **Mindee V1 (`api.mindee.net/v1/products/mindee/expense_receipts/v5/predict`)** khi để trống Model ID:
 *      gửi đồng bộ 1 request multipart kèm `full_text=true`.
 * - Tích hợp sẵn chuẩn hóa hóa đơn Đức/châu Âu (giá Brutto đã gồm VAT, `Pos / Bed / Bon`, `Steuernummer / USt-ID`,
 *   `Discount-Ticket`, `Bar / Rückgeld` và map ký hiệu thuế `A/B` -> `7% / 19%`).
 */
final class MindeeReceiptProvider implements ReceiptVisionProviderInterface
{
    public function __construct(
        private ?VisionCredential $credential = null,
    ) {}

    /** Trả về tên định danh driver ('mindee'). */
    public function name(): string
    {
        return 'mindee';
    }

    /** Trả về tên model/phiên bản Mindee đang hoạt động (V2 theo model_id hoặc V1 `expense_receipts-v5`). */
    public function model(): string
    {
        $modelId = $this->resolvedModelId();

        return $modelId !== '' ? 'mindee-v2:'.$modelId : 'expense_receipts-v5';
    }

    /**
     * Gửi ảnh hóa đơn tới Mindee (tự chọn V2 hoặc V1 theo `model_id`) và ánh xạ sang `ParsedReceiptData`.
     */
    public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
    {
        // 1. Kiểm tra khóa API Mindee trước khi gửi yêu cầu
        $apiKey = trim((string) ($this->credential?->apiKey ?? config('vision.mindee.api_key')));
        if ($apiKey === '') {
            throw new RuntimeException('Hệ thống Mindee chưa được cấu hình đầy đủ API Key.');
        }

        $modelId = $this->resolvedModelId();
        $ext = match (strtolower($mimeType)) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $filename = 'receipt.'.$ext;
        $timeout = max(15, (int) config('vision.timeout', 60));

        // 2. Điều phối luồng Mindee V2 (nếu có model_id) hoặc Mindee V1 (expense_receipts v5)
        $payload = $modelId !== ''
            ? $this->analyzeV2($imageBytes, $filename, $apiKey, $modelId, $timeout)
            : $this->analyzeV1($imageBytes, $filename, $apiKey, $timeout);

        return ParsedReceiptData::fromPayload($payload);
    }

    /** Xác định Model ID của Mindee V2 (trống = dùng V1 Expense Receipts v5). */
    private function resolvedModelId(): string
    {
        if ($this->credential !== null) {
            return trim((string) ($this->credential->model ?: $this->credential->extraString('model_id')));
        }

        return trim((string) config('vision.mindee.model_id'));
    }

    /**
     * Gọi Mindee API V1 (`expense_receipts/v5/predict`) đồng bộ và ánh xạ kết quả về payload chuẩn.
     *
     * @return array<string, mixed>
     */
    private function analyzeV1(string $imageBytes, string $filename, string $apiKey, int $timeout): array
    {
        $endpoint = (string) config('vision.mindee.endpoint_v1', 'https://api.mindee.net/v1/products/mindee/expense_receipts/v5/predict');

        try {
            $response = Http::withHeaders([
                'Authorization' => "Token {$apiKey}",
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
                ->attach('document', $imageBytes, $filename)
                ->post($endpoint, ['full_text' => 'true']);
        } catch (ConnectionException $exception) {
            Log::warning('Mindee V1 connection failed', ['error' => $exception->getMessage()]);
            throw new RuntimeException('Không kết nối được tới Mindee OCR (quá thời gian chờ hoặc lỗi mạng). Vui lòng thử lại sau ít giây.', 0, $exception);
        }

        if (! $response->successful()) {
            $status = $response->status();
            $apiMessage = trim((string) ($response->json('api_request.error.message') ?? $response->json('api_request.error.details') ?? $response->json('message') ?? ''));
            Log::warning('Mindee V1 HTTP error', ['status' => $status, 'message' => $apiMessage]);
            throw new RuntimeException($this->friendlyHttpError($status, $apiMessage, isV2: false));
        }

        $body = $response->json();
        $inference = is_array($body['document']['inference'] ?? null) ? $body['document']['inference'] : [];
        $prediction = is_array($inference['prediction'] ?? null)
            ? $inference['prediction']
            : (is_array($inference['pages'][0]['prediction'] ?? null) ? $inference['pages'][0]['prediction'] : []);

        if ($prediction === []) {
            throw new RuntimeException('Mindee không bóc tách được thông tin từ ảnh hóa đơn này. Vui lòng chụp lại ảnh rõ nét hơn.');
        }

        $rawText = $this->extractV1RawText($body);

        return $this->mapFieldsToPayload($prediction, $rawText);
    }

    /**
     * Gọi Mindee API V2 (`api-v2.mindee.net/v2/products/extraction/enqueue`), polling trạng thái và đọc kết quả.
     *
     * @return array<string, mixed>
     */
    private function analyzeV2(string $imageBytes, string $filename, string $apiKey, string $modelId, int $timeout): array
    {
        $enqueueUrl = (string) config('vision.mindee.endpoint_v2', 'https://api-v2.mindee.net/v2/products/extraction/enqueue');

        // 1. Đẩy ảnh hóa đơn lên hàng chờ trích xuất V2 kèm yêu cầu trích xuất raw_text
        try {
            $enqueue = Http::withHeaders([
                'Authorization' => $apiKey,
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
                ->attach('file', $imageBytes, $filename)
                ->post($enqueueUrl, [
                    'model_id' => $modelId,
                    'raw_text' => 'true',
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Mindee V2 enqueue connection failed', ['error' => $exception->getMessage()]);
            throw new RuntimeException('Không kết nối được tới Mindee V2 OCR (quá thời gian chờ hoặc lỗi mạng). Vui lòng thử lại sau ít giây.', 0, $exception);
        }

        if (! $enqueue->successful()) {
            $status = $enqueue->status();
            $apiMessage = trim((string) ($enqueue->json('detail') ?? $enqueue->json('title') ?? $enqueue->json('error.message') ?? ''));
            Log::warning('Mindee V2 enqueue HTTP error', ['status' => $status, 'message' => $apiMessage]);
            throw new RuntimeException($this->friendlyHttpError($status, $apiMessage, isV2: true));
        }

        // 2. Nếu response trả sẵn `inference` thì dùng luôn; ngược lại polling theo `polling_url` / `status_url`
        $body = $enqueue->json();
        $resultBody = is_array($body['inference'] ?? null) ? $body : $this->pollV2Job($body, $apiKey, $timeout);

        $inference = is_array($resultBody['inference'] ?? null) ? $resultBody['inference'] : [];
        $fields = is_array($inference['result']['fields'] ?? null)
            ? $inference['result']['fields']
            : (is_array($inference['prediction'] ?? null) ? $inference['prediction'] : []);

        if ($fields === []) {
            throw new RuntimeException('Mindee V2 không trả về trường dữ liệu nào từ ảnh này. Vui lòng kiểm tra Model ID và thử ảnh rõ nét hơn.');
        }

        $rawText = $this->extractV2RawText($inference);

        return $this->mapFieldsToPayload($fields, $rawText);
    }

    /**
     * Polling trạng thái job trên Mindee V2 cho tới khi `Processed` và tải JSON kết quả tại `result_url`.
     *
     * @param  array<string, mixed>  $enqueueBody
     * @return array<string, mixed>
     */
    private function pollV2Job(array $enqueueBody, string $apiKey, int $timeout): array
    {
        $job = is_array($enqueueBody['job'] ?? null) ? $enqueueBody['job'] : [];
        $pollUrl = (string) ($job['polling_url'] ?? $job['status_url'] ?? '');
        $resultUrl = (string) ($job['result_url'] ?? '');

        if ($pollUrl === '' && $resultUrl === '') {
            throw new RuntimeException('Mindee V2 không trả về đường dẫn theo dõi tiến trình xử lý. Vui lòng thử lại.');
        }

        $deadline = microtime(true) + $timeout;
        $maxPolls = app()->runningUnitTests() ? 10 : 60;

        for ($attempt = 0; $attempt < $maxPolls; $attempt++) {
            if ($attempt > 0 && ! app()->runningUnitTests()) {
                usleep(800_000);
            }
            if (microtime(true) > $deadline && $attempt > 0) {
                break;
            }

            try {
                $poll = Http::withHeaders([
                    'Authorization' => $apiKey,
                    'Accept' => 'application/json',
                ])
                    ->timeout(min(30, $timeout))
                    ->get($pollUrl !== '' ? $pollUrl : $resultUrl);
            } catch (ConnectionException $exception) {
                Log::warning('Mindee V2 polling connection failed', ['error' => $exception->getMessage()]);
                throw new RuntimeException('Mất kết nối trong lúc chờ Mindee xử lý ảnh hóa đơn. Vui lòng thử lại.', 0, $exception);
            }

            if (! $poll->successful()) {
                $status = $poll->status();
                $apiMessage = trim((string) ($poll->json('detail') ?? $poll->json('title') ?? ''));
                Log::warning('Mindee V2 poll HTTP error', ['status' => $status, 'message' => $apiMessage]);
                throw new RuntimeException($this->friendlyHttpError($status, $apiMessage, isV2: true));
            }

            $pollData = $poll->json();
            if (is_array($pollData['inference'] ?? null)) {
                return $pollData;
            }

            $pollJob = is_array($pollData['job'] ?? null) ? $pollData['job'] : [];
            $statusText = strtolower((string) ($pollJob['status'] ?? ''));
            if (is_string($pollJob['result_url'] ?? null) && $pollJob['result_url'] !== '') {
                $resultUrl = $pollJob['result_url'];
            }

            if (in_array($statusText, ['processed', 'completed', 'succeeded', 'done'], true)) {
                if ($resultUrl === '') {
                    throw new RuntimeException('Mindee V2 đã xử lý xong nhưng không trả về đường dẫn kết quả.');
                }
                $resultResponse = Http::withHeaders([
                    'Authorization' => $apiKey,
                    'Accept' => 'application/json',
                ])->timeout(min(30, $timeout))->get($resultUrl);

                if (! $resultResponse->successful()) {
                    throw new RuntimeException($this->friendlyHttpError($resultResponse->status(), '', isV2: true));
                }

                return (array) $resultResponse->json();
            }

            if (in_array($statusText, ['failed', 'error'], true)) {
                $errDetail = trim((string) ($pollJob['error']['detail'] ?? $pollJob['error']['message'] ?? ''));
                Log::warning('Mindee V2 job failed', ['detail' => $errDetail]);
                throw new RuntimeException('Mindee không thể xử lý ảnh hóa đơn này. Vui lòng chụp lại ảnh rõ nét hơn.');
            }
        }

        throw new RuntimeException('Mindee xử lý quá thời gian chờ. Vui lòng thử lại sau ít giây.');
    }

    /**
     * Ánh xạ tập trường từ Mindee (tương thích cả V1 `prediction` và V2 `result.fields`) + `raw_text` về payload chuẩn.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function mapFieldsToPayload(array $fields, string $rawText): array
    {
        // 1. Thông tin nhà cung cấp (hỗ trợ cả tên trường V1 `supplier_*` lẫn V2 `merchant_*`)
        $supplierName = $this->readFieldString($fields, ['supplier_name', 'merchant_name', 'vendor_name']);
        $supplierAddress = $this->cleanMultilineAddress($this->readFieldString($fields, ['supplier_address', 'merchant_address', 'vendor_address']));
        $supplierTaxId = $this->extractSupplierTaxId($fields, $rawText);

        // 2. Thời gian hóa đơn (ghép date + time từ Mindee, dự phòng dòng Datum Uhrzeit trên raw_text)
        $issuedAt = $this->extractIssuedAt($fields, $rawText);

        // 3. Bảng phân tích thuế (`taxes` từ Mindee kết hợp chú giải `A 7%` / `B 19%` trên raw_text)
        $taxBreakdown = $this->extractTaxBreakdown($fields, $rawText);
        $taxRateByCode = [];
        foreach ($taxBreakdown as $row) {
            if (is_string($row['code'] ?? null) && $row['code'] !== '' && is_string($row['rate'] ?? null)) {
                $taxRateByCode[strtoupper($row['code'])] = $row['rate'];
            }
        }

        // 4. Danh sách dòng mặt hàng & tách dòng giảm giá Discount-Ticket nếu bị gộp vào line_items
        [$items, $voucherFromItems] = $this->extractItems($fields, $taxRateByCode);

        // 5. Đơn vị tiền tệ, tổng bill, tổng thuế, giảm giá và chuẩn hóa tiền trước thuế (Brutto vs Netto)
        $currency = $this->detectCurrency($fields, $rawText);
        $totalAmount = $this->readFieldMoney($fields, ['total_amount', 'total']);
        $subtotalNet = $this->readFieldMoney($fields, ['total_net', 'subtotal', 'subtotal_net']);
        $taxTotal = $this->readFieldMoney($fields, ['total_tax', 'tax_total', 'tax']);

        $breakdownNet = $taxBreakdown !== [] ? $this->sumColumn($taxBreakdown, 'net') : null;
        $breakdownTax = $taxBreakdown !== [] ? $this->sumColumn($taxBreakdown, 'tax') : null;

        if ($taxTotal === null && $breakdownTax !== null) {
            $taxTotal = $breakdownTax;
        }
        $taxTotal ??= '0.00';

        $subtotalNet = $this->resolvePreTaxSubtotal($subtotalNet, $taxTotal, $totalAmount, $breakdownNet);

        $discountFromMindee = $this->normalizePositiveMoney($this->readFieldMoney($fields, ['total_discount', 'discount_amount', 'discount']));
        $discountFromText = $this->extractDiscountTicketFromText($rawText);
        $discountAmount = $discountFromMindee ?? $voucherFromItems ?? $discountFromText ?? '0.00';

        // 6. Thanh toán (`Bar` / `Rückgeld` / thẻ) và mã định danh POS / TSE / Barcode
        $paymentDetails = $this->extractPaymentDetails($fields, $rawText, $discountFromText ?? $voucherFromItems);
        $tseInfo = $this->extractTseAndPosFromText($rawText);
        $receiptCode = $tseInfo['barcode']
            ?? $this->readFieldString($fields, ['receipt_number', 'invoice_number', 'document_number'])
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
     * Đọc danh sách dòng hàng từ `line_items` (hỗ trợ cả dạng mảng V1 và `ListField` `{items: [{fields: ...}]}` của V2).
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, string>  $taxRateByCode
     * @return array{0: list<array<string, mixed>>, 1: ?string}
     */
    private function extractItems(array $fields, array $taxRateByCode): array
    {
        $rawList = $this->unwrapList($fields['line_items'] ?? $fields['items'] ?? []);
        $items = [];
        $voucherAmount = null;

        foreach ($rawList as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $row = is_array($entry['fields'] ?? null) ? $entry['fields'] : $entry;
            $rawName = $this->readFieldString($row, ['description', 'name', 'raw_name']);
            if ($rawName === null) {
                continue;
            }

            $lineTotal = $this->readFieldMoney($row, ['total_amount', 'total_price', 'total', 'line_total']);
            $unitPrice = $this->readFieldMoney($row, ['unit_price', 'price']);
            $qtyRaw = $this->unwrapScalar($row['quantity'] ?? null);
            $qty = Decimal::normalize($qtyRaw ?? 1, 3) ?? '1.000';
            $unit = $this->readFieldString($row, ['unit_measure', 'unit', 'unit_of_measure']);

            // Tách dòng Discount-Ticket / Voucher khỏi danh sách mặt hàng
            if (preg_match('/^\s*(discount[\s-]*ticket|gutschein|voucher)\b/iu', $rawName)) {
                if ($lineTotal !== null) {
                    $voucherAmount = Decimal::normalize(ltrim($lineTotal, '-'), 2);
                }
                continue;
            }

            $taxCode = $this->readFieldString($row, ['tax_code']);
            if ($taxCode === null && preg_match('/\b(AW|BW|A|B)\s*$/', $rawName, $m)) {
                $taxCode = strtoupper($m[1]);
            }

            $cleanName = trim((string) preg_replace('/\s+[AB]W?\s*$/', '', $rawName));
            if ($cleanName === '') {
                $cleanName = $rawName;
            }

            if ($unitPrice === null && $lineTotal !== null && (float) $qty === 1.0) {
                $unitPrice = $lineTotal;
            }

            $taxRate = $this->normalizeRate($this->unwrapScalar($row['tax_rate'] ?? null));
            if ($taxRate === null && $taxCode !== null) {
                $taxRate = $taxRateByCode[$taxCode] ?? $taxRateByCode[$taxCode[0]] ?? null;
            }

            $items[] = [
                'raw_name' => $cleanName,
                'normalized_name' => $cleanName,
                'category_name' => $this->readFieldString($row, ['category']),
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
     * Đọc bảng phân tích thuế từ `taxes` của Mindee và bổ sung mã thuế `A`/`B` từ bảng `MwSt` trên `raw_text`.
     *
     * @param  array<string, mixed>  $fields
     * @return list<array<string, ?string>>
     */
    private function extractTaxBreakdown(array $fields, string $rawText): array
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

        $rawTaxes = $this->unwrapList($fields['taxes'] ?? []);
        $rows = [];
        foreach ($rawTaxes as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $row = is_array($entry['fields'] ?? null) ? $entry['fields'] : $entry;
            $rate = $this->normalizeRate($this->unwrapScalar($row['rate'] ?? null));
            $code = $this->readFieldString($row, ['code', 'name']);
            if (($code === null || ! preg_match('/^[AB]W?$/i', $code)) && $rate !== null && isset($codeByRate[$rate])) {
                $code = $codeByRate[$rate];
            }
            $net = $this->readFieldMoney($row, ['base', 'net', 'net_amount']);
            $tax = $this->readFieldMoney($row, ['value', 'amount', 'tax']);
            $gross = ($net !== null && $tax !== null)
                ? Decimal::fromCents(Decimal::cents($net) + Decimal::cents($tax))
                : null;

            if ($rate !== null || $net !== null || $tax !== null) {
                $rows[] = ['code' => $code, 'rate' => $rate, 'net' => $net, 'tax' => $tax, 'gross' => $gross];
            }
        }

        // Nếu Mindee không trả cột `base` (net) trong `taxes` nhưng ocr_text có đủ bảng MwSt chi tiết thì ưu tiên bảng đầy đủ
        if ($rows !== [] && $textRows !== [] && $this->sumColumn($rows, 'net') === null) {
            return $textRows;
        }

        return $rows !== [] ? $rows : $textRows;
    }

    /**
     * Xác định tiền trước thuế (`subtotal_net`) chuẩn cho cả bill tính chưa thuế lẫn bill Đức/châu Âu đã gồm VAT.
     */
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
     * Trích xuất phương thức thanh toán, tiền khách đưa (`Bar`) và tiền thừa (`Rückgeld`).
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, ?string>
     */
    private function extractPaymentDetails(array $fields, string $rawText, ?string $discountTicket): array
    {
        $method = null;
        $rawMethod = strtolower((string) ($this->readFieldString($fields, ['payment_method', 'payment_type']) ?? ''));
        if ($rawMethod !== '') {
            if (str_contains($rawMethod, 'cash') || str_contains($rawMethod, 'bar')) {
                $method = 'cash';
            } elseif (preg_match('/card|visa|master|amex|debit|credit|ec|giro/i', $rawMethod)) {
                $method = 'card';
            } elseif (preg_match('/bank|transfer|wire|sepa/i', $rawMethod)) {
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
     * Đọc các mã định danh POS / TSE trên *Kassenbon* từ `raw_text`.
     *
     * @return array<string, ?string>
     */
    private function extractTseAndPosFromText(string $rawText): array
    {
        $barcode = null;
        $tseTx = null;
        $pos = null;
        $cashier = null;
        $bon = null;

        if ($rawText !== '') {
            if (preg_match('/(?:^|\n)\s*(\d{16,26})\s*(?:\n|$)/', $rawText, $m)) {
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

    /** Trích xuất văn bản OCR đầy đủ từ phản hồi Mindee V1 (`full_text_ocr` hoặc ghép từ `ocr.mocr.pages`). */
    private function extractV1RawText(array $body): string
    {
        $extraText = $body['document']['inference']['extras']['full_text_ocr']['content'] ?? null;
        if (is_string($extraText) && trim($extraText) !== '') {
            return trim($extraText);
        }

        $pages = $body['document']['ocr']['mocr']['pages'] ?? [];
        if (! is_array($pages)) {
            return '';
        }

        $lines = [];
        foreach ($pages as $page) {
            foreach (($page['all_words'] ?? []) as $word) {
                if (is_string($word['text'] ?? null) && $word['text'] !== '') {
                    $lines[] = $word['text'];
                }
            }
        }

        return trim(implode(' ', $lines));
    }

    /** Trích xuất văn bản OCR đầy đủ từ phản hồi Mindee V2 (`result.raw_text.pages[].content` hoặc `raw_text`). */
    private function extractV2RawText(array $inference): string
    {
        if (is_string($inference['raw_text'] ?? null) && trim($inference['raw_text']) !== '') {
            return trim($inference['raw_text']);
        }
        $rawObj = $inference['result']['raw_text'] ?? null;
        if (is_string($rawObj) && trim($rawObj) !== '') {
            return trim($rawObj);
        }
        if (is_array($rawObj['pages'] ?? null)) {
            $chunks = [];
            foreach ($rawObj['pages'] as $page) {
                if (is_string($page['content'] ?? null) && trim($page['content']) !== '') {
                    $chunks[] = trim($page['content']);
                }
            }

            return implode("\n", $chunks);
        }

        return '';
    }

    /** Ghép ngày (`date`) và giờ (`time`) từ Mindee hoặc dự phòng đọc dòng `Datum Uhrzeit` trên `raw_text`. */
    private function extractIssuedAt(array $fields, string $rawText): ?string
    {
        $date = $this->readFieldString($fields, ['date', 'purchase_date', 'transaction_date']);
        $time = $this->readFieldString($fields, ['time', 'purchase_time', 'transaction_time']);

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

    /** Đọc mã số thuế từ `supplier_company_registrations` của Mindee hoặc regex trên `raw_text`. */
    private function extractSupplierTaxId(array $fields, string $rawText): ?string
    {
        $regs = $this->unwrapList($fields['supplier_company_registrations'] ?? []);
        foreach ($regs as $reg) {
            $val = is_array($reg) ? $this->readFieldString(is_array($reg['fields'] ?? null) ? $reg['fields'] : $reg, ['value', 'number']) : null;
            if ($val !== null) {
                return $val;
            }
        }
        $direct = $this->readFieldString($fields, ['supplier_tax_id', 'tax_id', 'vat_number']);
        if ($direct !== null) {
            return $direct;
        }
        if ($rawText !== '' && preg_match('/(?:Steuernummer|USt-?Id(?:Nr\.?)?|MST|Mã số thuế)\s*[:#]?\s*([A-Z]{2}\s*\d{8,12}|[\d\/-]{9,18})/iu', $rawText, $m)) {
            return trim($m[1]);
        }

        return null;
    }

    /** Đọc mã tiền tệ ISO 3 ký tự từ `locale.currency` / `currency` hoặc suy ra từ `raw_text`. */
    private function detectCurrency(array $fields, string $rawText): string
    {
        $locale = $fields['locale'] ?? null;
        if (is_array($locale)) {
            $localeFields = is_array($locale['fields'] ?? null) ? $locale['fields'] : $locale;
            $curr = $this->unwrapScalar($localeFields['currency'] ?? null);
            if (is_string($curr) && strlen(trim($curr)) === 3) {
                return strtoupper(trim($curr));
            }
        }
        $direct = $this->readFieldString($fields, ['currency', 'currency_code']);
        if ($direct !== null && strlen($direct) === 3) {
            return strtoupper($direct);
        }
        if (str_contains($rawText, 'EUR') || str_contains($rawText, '€')) {
            return 'EUR';
        }
        if (str_contains($rawText, 'VND') || str_contains($rawText, '₫')) {
            return 'VND';
        }

        return 'EUR';
    }

    /** Đọc giá trị `Discount-Ticket` / voucher trên `raw_text`. */
    private function extractDiscountTicketFromText(string $rawText): ?string
    {
        if ($rawText !== '' && preg_match('/Discount[\s-]*Ticket[^\n\d]*(\d+[,.]\d{2})/iu', $rawText, $m)) {
            return Decimal::normalize($m[1], 2);
        }

        return null;
    }

    /** Gỡ bọc một `ListField` (V2 `{items: [...]}`) hoặc mảng thuần (V1 `[...]`). */
    private function unwrapList(mixed $field): array
    {
        if (! is_array($field)) {
            return [];
        }
        if (isset($field['items']) && is_array($field['items'])) {
            return $field['items'];
        }

        return array_is_list($field) ? $field : [];
    }

    /** Gỡ bọc một `SimpleField` (`{value: ...}`) hoặc giá trị vô hướng thuần. */
    private function unwrapScalar(mixed $field): mixed
    {
        if (is_array($field) && array_key_exists('value', $field)) {
            return $field['value'];
        }

        return is_scalar($field) ? $field : null;
    }

    /** Đọc chuỗi văn bản sạch đầu tiên khớp theo danh sách khóa ưu tiên. */
    private function readFieldString(array $fields, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $fields)) {
                continue;
            }
            $val = $this->unwrapScalar($fields[$key]);
            if (is_string($val)) {
                $trimmed = trim(preg_replace('/\s+/u', ' ', $val) ?? '');
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        return null;
    }

    /** Đọc số tiền thập phân 2 chữ số lẻ đầu tiên khớp theo danh sách khóa ưu tiên. */
    private function readFieldMoney(array $fields, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $fields)) {
                continue;
            }
            $val = $this->unwrapScalar($fields[$key]);
            if (is_int($val) || is_float($val) || (is_string($val) && trim($val) !== '')) {
                return Decimal::normalize($val, 2);
            }
        }

        return null;
    }

    /** Chuẩn hóa địa chỉ nhiều dòng thành một dòng gọn phân cách bằng dấu phẩy. */
    private function cleanMultilineAddress(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return trim((string) preg_replace('/\s*\n\s*/', ', ', trim($value)));
    }

    /** Chuẩn hóa số tiền giảm giá dương (bỏ qua nếu bằng 0). */
    private function normalizePositiveMoney(?string $value): ?string
    {
        if ($value === null || Decimal::cents($value) === 0) {
            return null;
        }

        return Decimal::cents($value) < 0 ? Decimal::normalize(ltrim($value, '-'), 2) : $value;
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

    /** Chuyển mã lỗi HTTP từ Mindee sang thông báo tiếng Việt rõ ràng. */
    private function friendlyHttpError(int $status, string $apiMessage, bool $isV2): string
    {
        $lower = strtolower($apiMessage);
        if ($status === 429 || str_contains($lower, 'limit') || str_contains($lower, 'quota') || str_contains($lower, 'credit')) {
            return 'Đã chạm giới hạn lượt quét gói Mindee Free. Vui lòng kiểm tra hạn mức trên app.mindee.com hoặc chuyển driver khác.';
        }

        return match (true) {
            in_array($status, [500, 502, 503, 504], true) => 'Dịch vụ Mindee OCR đang quá tải tạm thời. Vui lòng thử quét lại sau ít giây.',
            in_array($status, [401, 403], true) => $isV2
                ? 'Không thể xác thực với Mindee V2. Vui lòng kiểm tra lại API Key và Model ID trong Quản lý API AI.'
                : 'Không thể xác thực với Mindee. Nếu bạn tạo khóa trên nền tảng Mindee V2 mới (app.mindee.com), hãy điền thêm Model ID trong Quản lý API AI.',
            $status === 404 => 'Không tìm thấy model Mindee tương ứng. Vui lòng kiểm tra lại Model ID trong Quản lý API AI.',
            $status === 400 || $status === 422 => 'Ảnh hoặc tham số gửi lên Mindee không hợp lệ. Vui lòng thử ảnh JPG, PNG hoặc WebP rõ nét hơn.',
            default => 'Không thể quét hóa đơn bằng Mindee lúc này (mã lỗi '.$status.'). Vui lòng thử lại sau.',
        };
    }
}
