<?php

declare(strict_types=1);

namespace App\Services\Vision;

use App\DTOs\VisionCredential;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Dịch vụ kiểm tra kết nối trực tiếp (không tốn token quét bill) cho từng cấu hình API AI.
 */
final class AiCredentialTester
{
    /**
     * Gọi endpoint kiểm tra xác thực nhẹ tương ứng với từng nhà cung cấp và trả về kết quả tiếng Việt.
     *
     * @return array{ok: bool, message: string, latency_ms: int, meta: array<string, mixed>}
     */
    public function test(VisionCredential $cred): array
    {
        if (! $cred->isConfigured()) {
            return [
                'ok' => false,
                'message' => 'Cấu hình còn thiếu thông tin xác thực bắt buộc.',
                'latency_ms' => 0,
                'meta' => [],
            ];
        }

        $started = microtime(true);

        try {
            $result = match ($cred->provider) {
                'gemini' => $this->testGemini($cred),
                'openai' => $this->testOpenAi($cred),
                'veryfi' => $this->testVeryfi($cred),
                'mindee' => $this->testMindee($cred),
                'tabscanner' => $this->testTabscanner($cred),
                default => ['ok' => false, 'message' => 'Nhà cung cấp AI không được hỗ trợ.', 'meta' => []],
            };
        } catch (ConnectionException $exception) {
            $result = [
                'ok' => false,
                'message' => 'Không kết nối được tới máy chủ API (quá thời gian chờ hoặc lỗi mạng).',
                'meta' => ['error' => $exception->getMessage()],
            ];
        } catch (\Throwable $exception) {
            $result = [
                'ok' => false,
                'message' => 'Kiểm tra kết nối thất bại: '.$exception->getMessage(),
                'meta' => [],
            ];
        }

        $latencyMs = (int) round((microtime(true) - $started) * 1000);

        return [
            'ok' => (bool) $result['ok'],
            'message' => (string) $result['message'],
            'latency_ms' => $latencyMs,
            'meta' => is_array($result['meta'] ?? null) ? $result['meta'] : [],
        ];
    }

    /** @return array{ok: bool, message: string, meta: array<string, mixed>} */
    private function testGemini(VisionCredential $cred): array
    {
        $model = trim((string) ($cred->model ?: config('vision.gemini.model', 'gemini-2.5-flash')));
        $response = Http::withHeaders(['x-goog-api-key' => (string) $cred->apiKey])
            ->timeout(15)
            ->get("https://generativelanguage.googleapis.com/v1beta/models/{$model}");

        if ($response->successful()) {
            $displayName = (string) ($response->json('displayName') ?: $model);

            return [
                'ok' => true,
                'message' => "Kết nối Gemini thành công! Model sẵn sàng: {$displayName}.",
                'meta' => ['model' => $model, 'display_name' => $displayName],
            ];
        }

        $status = $response->status();
        $err = trim((string) ($response->json('error.message') ?? ''));

        return [
            'ok' => false,
            'message' => match ($status) {
                400, 401, 403 => 'API Key Gemini không hợp lệ hoặc chưa được cấp quyền.'.($err !== '' ? " ({$err})" : ''),
                404 => "API Key hợp lệ nhưng không tìm thấy model \"{$model}\". Hãy kiểm tra lại tên model.",
                429 => 'API Key Gemini đang chạm giới hạn tần suất (429).',
                default => "Gemini trả lỗi HTTP {$status}".($err !== '' ? ": {$err}" : '.'),
            },
            'meta' => ['status' => $status],
        ];
    }

    /** @return array{ok: bool, message: string, meta: array<string, mixed>} */
    private function testOpenAi(VisionCredential $cred): array
    {
        $model = trim((string) ($cred->model ?: config('vision.openai.model', 'gpt-4o-mini')));
        $response = Http::withToken((string) $cred->apiKey)
            ->timeout(15)
            ->get("https://api.openai.com/v1/models/{$model}");

        if ($response->successful()) {
            return [
                'ok' => true,
                'message' => "Kết nối OpenAI thành công! Model sẵn sàng: {$model}.",
                'meta' => ['model' => $model],
            ];
        }

        $status = $response->status();
        $err = trim((string) ($response->json('error.message') ?? ''));

        return [
            'ok' => false,
            'message' => match ($status) {
                401, 403 => 'API Key OpenAI không hợp lệ hoặc đã bị thu hồi.',
                404 => "API Key hợp lệ nhưng tài khoản không có quyền dùng model \"{$model}\".",
                429 => 'Tài khoản OpenAI đang quá hạn mức hoặc hết credit (429).',
                default => "OpenAI trả lỗi HTTP {$status}".($err !== '' ? ": {$err}" : '.'),
            },
            'meta' => ['status' => $status],
        ];
    }

    /** @return array{ok: bool, message: string, meta: array<string, mixed>} */
    private function testVeryfi(VisionCredential $cred): array
    {
        $endpoint = rtrim($cred->extraString('endpoint', (string) config('vision.veryfi.endpoint', 'https://api.veryfi.com/api/v8/partner/documents')), '/').'/';
        $clientId = $cred->extraString('client_id');
        $username = $cred->extraString('username');

        $response = Http::withHeaders([
            'Accept' => 'application/json',
            'CLIENT-ID' => $clientId,
            'AUTHORIZATION' => "apikey {$username}:{$cred->apiKey}",
        ])
            ->timeout(15)
            ->get($endpoint, ['page_size' => 1]);

        if ($response->successful()) {
            return [
                'ok' => true,
                'message' => 'Kết nối Veryfi OCR thành công! Thông tin xác thực hợp lệ.',
                'meta' => [],
            ];
        }

        $status = $response->status();

        return [
            'ok' => false,
            'message' => match ($status) {
                401, 403 => 'Sai Client ID, Username hoặc API Key của Veryfi.',
                429 => 'Tài khoản Veryfi đã chạm giới hạn lượt quét tháng này (429).',
                default => "Veryfi trả lỗi HTTP {$status}.",
            },
            'meta' => ['status' => $status],
        ];
    }

    /** @return array{ok: bool, message: string, meta: array<string, mixed>} */
    private function testMindee(VisionCredential $cred): array
    {
        $modelId = trim((string) ($cred->model ?: $cred->extraString('model_id')));

        if ($modelId !== '') {
            // Mindee V2 không cho dùng API key trên /v2/models/{id}; gọi enqueue không kèm file (0 credit):
            // key sai trả 401/403, key hợp lệ vượt qua xác thực và trả 422/400 do chưa gửi tệp ảnh.
            $endpointV2 = $cred->extraString('endpoint_v2', (string) config('vision.mindee.endpoint_v2', 'https://api-v2.mindee.net/v2/products/extraction/enqueue'));
            $response = Http::withHeaders([
                'Authorization' => (string) $cred->apiKey,
                'Accept' => 'application/json',
            ])
                ->timeout(15)
                ->post($endpointV2, ['model_id' => $modelId]);

            $status = $response->status();
            if ($response->successful() || in_array($status, [400, 422], true)) {
                return [
                    'ok' => true,
                    'message' => "Kết nối Mindee V2 thành công! API Key hợp lệ (Model ID: {$modelId}).",
                    'meta' => ['version' => 'v2', 'model_id' => $modelId],
                ];
            }

            $detail = trim((string) ($response->json('detail') ?? $response->json('title') ?? ''));

            return [
                'ok' => false,
                'message' => match ($status) {
                    401, 403 => 'API Key Mindee V2 không hợp lệ hoặc đã hết hạn.'.($detail !== '' ? " ({$detail})" : ''),
                    404 => "Không tìm thấy Model ID \"{$modelId}\" trên tài khoản Mindee V2.",
                    429 => 'Tài khoản Mindee đã chạm giới hạn lượt gọi (429).',
                    default => "Mindee V2 trả lỗi HTTP {$status}".($detail !== '' ? ": {$detail}" : '.'),
                },
                'meta' => ['version' => 'v2', 'status' => $status],
            ];
        }

        // Mindee V1: gọi kiểm tra header xác thực
        $endpointV1 = $cred->extraString('endpoint_v1', (string) config('vision.mindee.endpoint_v1', 'https://api.mindee.net/v1/products/mindee/expense_receipts/v5/predict'));
        $response = Http::withHeaders([
            'Authorization' => 'Token '.(string) $cred->apiKey,
            'Accept' => 'application/json',
        ])
            ->timeout(15)
            ->post($endpointV1);

        $status = $response->status();
        // 400/422 (thiếu file document) chứng tỏ xác thực Token đã vượt qua thành công
        if ($response->successful() || in_array($status, [400, 422], true)) {
            return [
                'ok' => true,
                'message' => 'Kết nối Mindee V1 thành công! API Key hợp lệ.',
                'meta' => ['version' => 'v1'],
            ];
        }

        return [
            'ok' => false,
            'message' => match ($status) {
                401, 403 => 'API Key Mindee V1 không hợp lệ hoặc đã hết hạn dùng thử.',
                429 => 'Tài khoản Mindee đã chạm giới hạn lượt gọi (429).',
                default => "Mindee V1 trả lỗi HTTP {$status}.",
            },
            'meta' => ['version' => 'v1', 'status' => $status],
        ];
    }

    /** @return array{ok: bool, message: string, meta: array<string, mixed>} */
    private function testTabscanner(VisionCredential $cred): array
    {
        // Endpoint chính thức kiểm tra số lượt còn lại của Tabscanner là GET /api/credit (không có /2/)
        $response = Http::withHeaders([
            'apikey' => (string) $cred->apiKey,
            'Accept' => 'application/json',
        ])
            ->timeout(15)
            ->get('https://api.tabscanner.com/api/credit');

        $rawBody = trim($response->body());
        if ($response->successful() && is_numeric($rawBody)) {
            $credits = (int) $rawBody;

            return [
                'ok' => $credits > 0,
                'message' => $credits > 0
                    ? "Kết nối Tabscanner thành công! Còn {$credits} lượt quét."
                    : 'Kết nối Tabscanner hợp lệ nhưng tài khoản đã hết lượt quét (0 credit).',
                'meta' => ['credits' => $credits],
            ];
        }

        $json = $response->json();
        $status = $response->status();
        $code = is_array($json) ? (int) ($json['code'] ?? $status) : $status;
        $apiMessage = is_array($json) ? trim((string) ($json['message'] ?? $json['error'] ?? '')) : '';

        if ($response->successful() && is_array($json) && ($json['success'] ?? null) === true) {
            $credits = $json['credits'] ?? $json['result'] ?? null;

            return [
                'ok' => true,
                'message' => $credits !== null
                    ? "Kết nối Tabscanner thành công! Còn {$credits} lượt quét."
                    : 'Kết nối Tabscanner thành công! API Key hợp lệ.',
                'meta' => $credits !== null ? ['credits' => $credits] : [],
            ];
        }

        $isBadKey = in_array($code, [400, 401, 403], true)
            || str_contains(strtolower($apiMessage), 'api key not found');

        return [
            'ok' => false,
            'message' => match (true) {
                $isBadKey => 'API Key Tabscanner không hợp lệ hoặc không tồn tại.',
                $code === 402 => 'Tài khoản Tabscanner đã hết lượt quét (402).',
                default => "Tabscanner trả lỗi (mã {$code})".($apiMessage !== '' ? ": {$apiMessage}" : '.'),
            },
            'meta' => ['code' => $code],
        ];
    }
}
