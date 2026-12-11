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
 * Driver trích xuất hóa đơn sử dụng OpenAI Responses API với chế độ JSON Schema nghiêm ngặt.
 */
final class OpenAiVisionReceiptProvider implements ReceiptVisionProviderInterface
{
    public function __construct(
        private ?VisionCredential $credential = null,
    ) {}

    /**
     * Trả về tên định danh driver ('openai').
     */
    public function name(): string
    {
        return 'openai';
    }

    /**
     * Trả về tên model OpenAI đang sử dụng (ưu tiên từ DB, dự phòng config/vision.php).
     */
    public function model(): string
    {
        $configured = trim((string) ($this->credential?->model ?? ''));

        return $configured !== '' ? $configured : (string) config('vision.openai.model');
    }

    /**
     * Gửi ảnh hóa đơn (data URI) và JSON Schema lên OpenAI Responses API rồi parse kết quả thành ParsedReceiptData.
     */
    public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
    {
        // 1. Kiểm tra khóa API OpenAI trước khi gửi yêu cầu
        $key = trim((string) ($this->credential?->apiKey ?? config('vision.openai.api_key')));
        if ($key === '') {
            throw new RuntimeException('Hệ thống AI chưa được cấu hình. Vui lòng liên hệ quản trị viên.');
        }

        // 2. Gửi ảnh (data URI chất lượng cao) cùng JSON Schema nghiêm ngặt lên OpenAI Responses API
        try {
            $response = Http::withToken($key)->timeout((int) config('vision.timeout', 60))
                ->post('https://api.openai.com/v1/responses', [
                    'model' => $this->model(),
                    'input' => [[
                        'role' => 'user',
                        'content' => [
                            ['type' => 'input_text', 'text' => $prompt],
                            ['type' => 'input_image', 'image_url' => 'data:'.$mimeType.';base64,'.base64_encode($imageBytes), 'detail' => 'high'],
                        ],
                    ]],
                    'text' => ['format' => ['type' => 'json_schema', 'name' => 'receipt', 'strict' => true, 'schema' => ReceiptExtractionPrompt::schema()]],
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('OpenAI Vision connection failed', ['model' => $this->model(), 'error' => $exception->getMessage()]);
            throw new RuntimeException('Không kết nối được tới hệ thống AI (quá thời gian chờ hoặc lỗi mạng). Vui lòng thử lại sau ít giây.', 0, $exception);
        }

        // 3. Xử lý lỗi HTTP và trạng thái phản hồi bị cắt dở (`incomplete`)
        if (! $response->successful()) {
            $status = $response->status();
            $apiMessage = trim((string) ($response->json('error.message') ?? ''));
            Log::warning('OpenAI Vision HTTP error', ['model' => $this->model(), 'status' => $status, 'message' => $apiMessage]);
            throw new RuntimeException($this->friendlyHttpError($status));
        }
        if ($response->json('status') === 'incomplete') {
            throw new RuntimeException('AI phản hồi chưa đầy đủ. Vui lòng thử quét lại.');
        }

        // 4. Duyệt các khối kết quả (xử lý refusal hoặc giải mã output_text sang ParsedReceiptData)
        foreach ($response->json('output', []) as $message) {
            foreach ($message['content'] ?? [] as $content) {
                if (($content['type'] ?? null) === 'refusal') {
                    throw new RuntimeException('AI không thể xử lý ảnh này. Vui lòng kiểm tra lại ảnh hóa đơn.');
                }
                if (($content['type'] ?? null) === 'output_text' && is_string($content['text'] ?? null)) {
                    try {
                        $payload = json_decode($content['text'], true, 512, JSON_THROW_ON_ERROR);
                    } catch (\JsonException $exception) {
                        Log::warning('OpenAI Vision invalid JSON response', ['model' => $this->model(), 'error' => $exception->getMessage()]);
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
            }
        }
        throw new RuntimeException('AI không đọc được nội dung từ ảnh này. Vui lòng thử ảnh rõ nét hơn.');
    }

    /**
     * Chuyển mã lỗi HTTP từ API thành thông báo lỗi tiếng Việt thân thiện cho người dùng cuối.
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
