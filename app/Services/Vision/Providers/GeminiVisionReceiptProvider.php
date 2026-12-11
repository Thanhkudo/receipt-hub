<?php

declare(strict_types=1);

namespace App\Services\Vision\Providers;

use App\DTOs\ParsedReceiptData;
use App\DTOs\VisionCredential;
use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use App\Services\Vision\Prompts\ReceiptExtractionPrompt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Driver trích xuất hóa đơn sử dụng Google Gemini Vision API (hỗ trợ structured JSON output và retry tự động khi quá tải).
 */
final class GeminiVisionReceiptProvider implements ReceiptVisionProviderInterface
{
    public function __construct(
        private ?VisionCredential $credential = null,
    ) {}

    /**
     * Trả về tên định danh driver ('gemini').
     */
    public function name(): string
    {
        return 'gemini';
    }

    /**
     * Trả về tên model Gemini đang sử dụng (ưu tiên từ DB, dự phòng config/vision.php).
     */
    public function model(): string
    {
        $configured = trim((string) ($this->credential?->model ?? ''));

        return $configured !== '' ? $configured : (string) config('vision.gemini.model');
    }

    /**
     * Gửi ảnh hóa đơn (base64) và JSON Schema lên Gemini API, bỏ qua phần thought nội bộ và parse thành ParsedReceiptData.
     */
    public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
    {
        // 1. Kiểm tra khóa API Gemini trước khi gửi yêu cầu
        $key = trim((string) ($this->credential?->apiKey ?? config('vision.gemini.api_key')));
        if ($key === '') {
            throw new RuntimeException('Hệ thống AI chưa được cấu hình. Vui lòng liên hệ quản trị viên.');
        }

        // 2. Gửi ảnh (base64) + JSON Schema lên Gemini API, tự thử lại tối đa 2 lần khi lỗi mạng hoặc 429/503
        try {
            $response = Http::withHeaders(['x-goog-api-key' => $key])
                ->retry(
                    2,
                    app()->runningUnitTests() ? 0 : 1200,
                    fn (\Throwable $e, $request): bool => $e instanceof ConnectionException
                        || ($e instanceof \Illuminate\Http\Client\RequestException && in_array($e->response->status(), [429, 503], true)),
                    throw: false,
                )
                ->timeout((int) config('vision.timeout', 60))->post(
                    'https://generativelanguage.googleapis.com/v1beta/models/'.$this->model().':generateContent',
                    [
                        'contents' => [['role' => 'user', 'parts' => [
                            ['text' => $prompt],
                            ['inlineData' => ['mimeType' => $mimeType, 'data' => base64_encode($imageBytes)]],
                        ]]],
                        'generationConfig' => [
                            'responseMimeType' => 'application/json',
                            'responseJsonSchema' => ReceiptExtractionPrompt::schema(),
                        ],
                    ]
                );
        } catch (ConnectionException $exception) {
            Log::warning('Gemini Vision connection failed', ['model' => $this->model(), 'error' => $exception->getMessage()]);
            throw new RuntimeException('Không kết nối được tới hệ thống AI (quá thời gian chờ hoặc lỗi mạng). Vui lòng thử lại sau ít giây.', 0, $exception);
        }

        // 3. Ghi log nội bộ và trả thông báo lỗi tiếng Việt thân thiện nếu HTTP thất bại
        if (! $response->successful()) {
            $status = $response->status();
            $apiMessage = trim((string) ($response->json('error.message') ?? ''));
            Log::warning('Gemini Vision HTTP error', ['model' => $this->model(), 'status' => $status, 'message' => $apiMessage]);
            throw new RuntimeException($this->friendlyHttpError($status));
        }

        // 4. Lấy phần text JSON hợp lệ đầu tiên từ phản hồi (bỏ qua các khối suy luận nội bộ `thought`)
        $parts = $response->json('candidates.0.content.parts', []);
        $text = null;
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (is_array($part) && ! ($part['thought'] ?? false) && is_string($part['text'] ?? null) && $part['text'] !== '') {
                    $text = $part['text'];
                    break;
                }
            }
        }
        if (! is_string($text) || $text === '') {
            throw new RuntimeException('AI không đọc được nội dung từ ảnh này. Vui lòng thử ảnh rõ nét hơn.');
        }

        // 5. Giải mã JSON và chuẩn hóa thành DTO ParsedReceiptData
        try {
            $payload = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            Log::warning('Gemini Vision invalid JSON response', ['model' => $this->model(), 'error' => $exception->getMessage()]);
            throw new RuntimeException('AI trả về dữ liệu không đúng định dạng. Vui lòng chụp ảnh rõ nét hơn rồi thử quét lại.', 0, $exception);
        }
        if (! is_array($payload)) {
            throw new RuntimeException('Dữ liệu trả về từ AI không hợp lệ. Vui lòng thử quét lại.');
        }

        // Giữ nguyên tên sản phẩm đúng như in trên bill (đặt null để DTO tự lấy đúng raw_name sau khi tách giá/SL dính đuôi)
        if (is_array($payload['items'] ?? null)) {
            foreach ($payload['items'] as &$item) {
                if (is_array($item) && is_string($item['raw_name'] ?? null) && trim($item['raw_name']) !== '') {
                    $item['normalized_name'] = null;
                }
            }
            unset($item);
        }

        return ParsedReceiptData::fromPayload($payload);
    }

    /**
     * Chuyển mã lỗi HTTP từ API thành thông báo lỗi tiếng Việt dễ hiểu cho người dùng cuối.
     */
    private function friendlyHttpError(int $status): string
    {
        return match (true) {
            in_array($status, [500, 502, 503, 504], true) => 'Hệ thống AI đang quá tải tạm thời. Vui lòng thử quét lại sau ít giây.',
            $status === 429 => 'Hệ thống AI tạm thời đạt giới hạn lượt quét. Vui lòng đợi một lát rồi thử lại.',
            in_array($status, [401, 403], true) => 'Không thể xác thực với hệ thống AI. Vui lòng liên hệ quản trị viên.',
            $status === 404 => 'Dịch vụ AI tạm thời không khả dụng. Vui lòng liên hệ quản trị viên.',
            $status === 400 => 'Ảnh hoặc yêu cầu gửi lên AI không hợp lệ. Vui lòng thử lại với ảnh JPG, PNG hoặc WebP rõ nét hơn.',
            default => 'Không thể quét hóa đơn bằng AI lúc này (mã lỗi '.$status.'). Vui lòng thử lại sau.',
        };
    }
}
