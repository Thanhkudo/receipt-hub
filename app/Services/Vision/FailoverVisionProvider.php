<?php

declare(strict_types=1);

namespace App\Services\Vision;

use App\DTOs\ParsedReceiptData;
use App\DTOs\VisionCredential;
use App\Models\AiCredential;
use App\Services\ActivityLogger;
use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Lớp bọc điều phối lời gọi Vision AI dựa trên danh sách `VisionCredential` từ DB:
 * - Luôn cập nhật thống kê `usage_count` / `failure_count` / `last_used_at` / `last_error_message`.
 * - Khi chế độ dự phòng tắt (mặc định): chỉ gọi duy nhất 1 API đang chọn.
 * - Khi chế độ dự phòng bật: nếu API chính gặp lỗi runtime (hết quota / quá tải / lỗi xác thực),
 *   tự đặt cooldown 15 phút và chuyển sang key dự phòng kế tiếp.
 */
final class FailoverVisionProvider implements ReceiptVisionProviderInterface
{
    private ?string $usedProviderName = null;

    private ?string $usedModel = null;

    /**
     * @param list<VisionCredential> $candidates
     */
    public function __construct(
        private VisionManager $manager,
        private array $candidates,
        private bool $fallbackEnabled = false,
    ) {}

    /** Trả về tên provider thực tế đã xử lý hóa đơn (hoặc provider chính nếu chưa gọi `analyze`). */
    public function name(): string
    {
        if ($this->usedProviderName !== null) {
            return $this->usedProviderName;
        }

        return $this->manager->makeProvider($this->candidates[0])->name();
    }

    /** Trả về tên model thực tế đã xử lý hóa đơn (hoặc model chính nếu chưa gọi `analyze`). */
    public function model(): string
    {
        if ($this->usedModel !== null) {
            return $this->usedModel;
        }

        return $this->manager->makeProvider($this->candidates[0])->model();
    }

    /**
     * Gửi ảnh hóa đơn tới cấu hình API đã chọn (và tự động chuyển dự phòng nếu được bật).
     */
    public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
    {
        $lastException = null;
        $total = count($this->candidates);

        foreach ($this->candidates as $index => $credential) {
            $provider = $this->manager->makeProvider($credential);
            $this->usedProviderName = $provider->name();
            $this->usedModel = $provider->model();

            try {
                $result = $provider->analyze($imageBytes, $mimeType, $prompt);
                $this->recordSuccess($credential);

                return $result;
            } catch (Throwable $exception) {
                $lastException = $exception;
                $hasNext = $this->fallbackEnabled && ($index + 1) < $total;
                $shouldCooldown = $hasNext && $exception instanceof RuntimeException;

                $this->recordFailure($credential, $exception->getMessage(), $shouldCooldown);

                if (! $hasNext || ! $exception instanceof RuntimeException) {
                    throw $exception;
                }

                $next = $this->candidates[$index + 1];
                Log::warning('Vision AI failover triggered', [
                    'failed_credential_id' => $credential->credentialId,
                    'failed_provider' => $credential->provider,
                    'next_credential_id' => $next->credentialId,
                    'next_provider' => $next->provider,
                    'error' => $exception->getMessage(),
                ]);

                ActivityLogger::log(
                    module: 'ai_key',
                    action: 'failover',
                    description: sprintf(
                        'Tự chuyển API dự phòng từ %s sang %s do lỗi: %s',
                        $credential->label ?: $credential->provider,
                        $next->label ?: $next->provider,
                        mb_substr($exception->getMessage(), 0, 180),
                    ),
                    properties: [
                        'from_id' => $credential->credentialId,
                        'from_provider' => $credential->provider,
                        'to_id' => $next->credentialId,
                        'to_provider' => $next->provider,
                        'error' => $exception->getMessage(),
                    ],
                    level: 'warning',
                    subjectLabel: $credential->label ?: $credential->provider,
                );
            }
        }

        throw $lastException ?? new RuntimeException('Hệ thống AI chưa được cấu hình.');
    }

    /**
     * Ghi nhận lượt quét thành công và xóa trạng thái lỗi/cooldown trước đó (không phát sinh log CRUD thừa).
     */
    private function recordSuccess(VisionCredential $credential): void
    {
        if ($credential->credentialId === null) {
            return;
        }

        try {
            AiCredential::query()
                ->whereKey($credential->credentialId)
                ->update([
                    'usage_count' => DB::raw('usage_count + 1'),
                    'last_used_at' => now(),
                    'last_error_message' => null,
                    'cooldown_until' => null,
                ]);
        } catch (Throwable) {
            // Không làm gián đoạn luồng quét nếu lỗi ghi thống kê phụ
        }
    }

    /**
     * Ghi nhận lượt lỗi và tùy chọn đặt mốc cooldown 15 phút (kèm làm mới cache định tuyến).
     */
    private function recordFailure(VisionCredential $credential, string $message, bool $applyCooldown): void
    {
        if ($credential->credentialId === null) {
            return;
        }

        try {
            $updates = [
                'failure_count' => DB::raw('failure_count + 1'),
                'last_error_at' => now(),
                'last_error_message' => mb_substr($message, 0, 500),
            ];
            if ($applyCooldown) {
                $updates['cooldown_until'] = now()->addMinutes(15);
            }

            AiCredential::query()
                ->whereKey($credential->credentialId)
                ->update($updates);

            if ($applyCooldown) {
                AiCredentialResolver::clearCache();
            }
        } catch (Throwable) {
            // Không làm gián đoạn luồng lỗi chính
        }
    }
}
