<?php

declare(strict_types=1);

namespace App\Services\Vision;

use App\DTOs\VisionCredential;
use App\Models\AiCredential;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Dịch vụ định tuyến và giải mã thông tin API AI đang hoạt động từ bảng `ai_credentials` (có cache):
 * - Mặc định chỉ trả về duy nhất 1 cấu hình đang được đánh dấu "Đang sử dụng" (`is_default = true`).
 * - Chỉ bổ sung danh sách key dự phòng theo `priority` khi công tắc `ai_fallback_enabled` được bật.
 */
final class AiCredentialResolver
{
    /** Khóa cache lưu danh sách bản ghi `ai_credentials` đang kích hoạt (đã giải mã). */
    public const CACHE_KEY = 'ai_credentials.active.v1';

    /** Khóa thiết lập bật/tắt chế độ tự động chuyển key dự phòng khi hết quota / quá tải. */
    public const SETTING_FALLBACK_ENABLED = 'ai_fallback_enabled';

    /**
     * Xóa bộ nhớ đệm danh sách cấu hình API AI.
     */
    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Kiểm tra chế độ tự động chuyển key dự phòng có đang bật hay không (mặc định: tắt).
     */
    public function isFallbackEnabled(): bool
    {
        return SystemSetting::getBool(self::SETTING_FALLBACK_ENABLED, false);
    }

    /**
     * Trả về danh sách ứng viên `VisionCredential` từ DB theo đúng chế độ vận hành hiện tại.
     * - Chế độ mặc định (fallback tắt): trả về tối đa 1 phần tử là cấu hình `is_default` đang chọn.
     * - Chế độ dự phòng (fallback bật): đứng đầu là `is_default`, theo sau là các key đang bật & hết cooldown theo `priority`.
     * - Trả về mảng rỗng nếu trong DB chưa có cấu hình nào đang được chọn làm API hoạt động.
     *
     * @return list<VisionCredential>
     */
    public function resolveDbCandidates(): array
    {
        $rows = $this->cachedActiveRows();
        if ($rows === []) {
            return [];
        }

        $default = null;
        foreach ($rows as $row) {
            if ($row['is_default']) {
                $default = $row;
                break;
            }
        }

        // Chưa đánh dấu cấu hình đang sử dụng nào trong DB -> trả rỗng để tránh tự ý gọi nhầm API
        if ($default === null) {
            return [];
        }

        // Chế độ 1 (mặc định): chỉ dùng đúng 1 API đang được chọn
        if (! $this->isFallbackEnabled()) {
            return [$this->toDto($default)];
        }

        // Chế độ 2 (dự phòng bật): ưu tiên các key hết cooldown (luôn đặt default lên đầu nếu hết cooldown)
        $nowTs = now()->getTimestamp();
        $ready = array_values(array_filter(
            $rows,
            static fn (array $row): bool => $row['cooldown_until'] === null || $row['cooldown_until'] <= $nowTs,
        ));

        $ordered = $ready !== [] ? $ready : [$default];

        return array_values(array_map(fn (array $row): VisionCredential => $this->toDto($row), $ordered));
    }

    /**
     * Chuyển một bản ghi `AiCredential` cụ thể thành DTO `VisionCredential` (dùng cho nút Test kết nối).
     */
    public function fromModel(AiCredential $record): VisionCredential
    {
        $secrets = is_array($record->credentials) ? $record->credentials : [];

        return new VisionCredential(
            provider: $record->provider,
            model: $record->model,
            apiKey: isset($secrets['api_key']) ? (string) $secrets['api_key'] : null,
            extra: $secrets,
            credentialId: $record->id,
            label: $record->name,
        );
    }

    /**
     * Đọc danh sách cấu hình đang bật & có đủ khóa từ cache (đã sắp xếp default trước, priority tăng dần).
     *
     * @return list<array<string, mixed>>
     */
    private function cachedActiveRows(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, function (): array {
            if (! Schema::hasTable('ai_credentials')) {
                return [];
            }

            return AiCredential::query()
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('priority')
                ->orderBy('id')
                ->get()
                ->filter(fn (AiCredential $c): bool => $c->hasRequiredSecrets())
                ->map(fn (AiCredential $c): array => [
                    'id' => $c->id,
                    'provider' => $c->provider,
                    'name' => $c->name,
                    'model' => $c->model,
                    'credentials' => is_array($c->credentials) ? $c->credentials : [],
                    'is_default' => (bool) $c->is_default,
                    'priority' => (int) $c->priority,
                    'cooldown_until' => $c->cooldown_until?->getTimestamp(),
                ])
                ->values()
                ->all();
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toDto(array $row): VisionCredential
    {
        $secrets = is_array($row['credentials'] ?? null) ? $row['credentials'] : [];

        return new VisionCredential(
            provider: (string) $row['provider'],
            model: $row['model'] !== null && $row['model'] !== '' ? (string) $row['model'] : null,
            apiKey: isset($secrets['api_key']) ? (string) $secrets['api_key'] : null,
            extra: $secrets,
            credentialId: (int) $row['id'],
            label: (string) $row['name'],
        );
    }
}
