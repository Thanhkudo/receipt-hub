<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dịch vụ ghi nhật ký hoạt động người dùng vào bảng `activity_logs` theo cơ chế an toàn (fail-safe):
 * tự động gắn thông tin người dùng, công ty, IP, thiết bị, đường dẫn và tự che mọi trường nhạy cảm.
 */
final class ActivityLogger
{
    /** Cờ tạm tắt ghi nhật ký (hữu ích khi chạy seed hoặc tác vụ đồng bộ hàng loạt). */
    private static bool $paused = false;

    /** Các từ khóa trường nhạy cảm sẽ bị tự động che kín trước khi lưu JSON `properties`. */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'remember_token',
        'api_key',
        'secret',
        'token',
        'authorization',
    ];

    /**
     * Tạm tắt ghi nhật ký trong phạm vi một hàm callback rồi khôi phục lại trạng thái cũ.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withoutLogging(callable $callback): mixed
    {
        $previous = self::$paused;
        self::$paused = true;

        try {
            return $callback();
        } finally {
            self::$paused = $previous;
        }
    }

    /**
     * Kiểm tra dịch vụ ghi nhật ký có đang bị tạm dừng hay không.
     */
    public static function isPaused(): bool
    {
        return self::$paused;
    }

    /**
     * Ghi một bản ghi nhật ký hoạt động vào bảng `activity_logs` (không bao giờ làm lỗi luồng nghiệp vụ chính).
     *
     * @param array<string, mixed> $properties
     */
    public static function log(
        string $module,
        string $action,
        string $description,
        ?Model $subject = null,
        array $properties = [],
        string $level = 'info',
        ?User $actor = null,
        ?int $companyId = null,
        ?string $subjectLabel = null,
        ?string $actorEmailOverride = null,
    ): ?ActivityLog {
        if (self::$paused) {
            return null;
        }

        try {
            /** @var User|null $resolvedActor */
            $resolvedActor = $actor ?? Auth::user();
            $request = app()->bound('request') ? app('request') : null;
            $httpRequest = $request instanceof Request && ! app()->runningInConsole() ? $request : ($request instanceof Request ? $request : null);

            $resolvedCompanyId = $companyId ?? self::inferCompanyId($subject, $resolvedActor);
            $sanitized = self::sanitizeProperties($properties);

            return ActivityLog::query()->create([
                'user_id' => $resolvedActor !== null && $resolvedActor->exists ? $resolvedActor->id : null,
                'company_id' => $resolvedCompanyId,
                'actor_name' => $resolvedActor?->name,
                'actor_email' => $actorEmailOverride ?? $resolvedActor?->email,
                'module' => $module,
                'action' => $action,
                'level' => in_array($level, ['info', 'warning', 'error'], true) ? $level : 'info',
                'subject_type' => $subject !== null ? $subject::class : null,
                'subject_id' => $subject !== null ? $subject->getKey() : null,
                'subject_label' => $subjectLabel !== null ? mb_substr($subjectLabel, 0, 255) : null,
                'description' => mb_substr($description, 0, 500),
                'properties' => $sanitized !== [] ? $sanitized : null,
                'ip_address' => $httpRequest?->ip(),
                'user_agent' => $httpRequest?->userAgent() ? mb_substr((string) $httpRequest->userAgent(), 0, 500) : null,
                'url' => $httpRequest ? mb_substr($httpRequest->getPathInfo(), 0, 500) : null,
                'method' => $httpRequest ? strtoupper($httpRequest->method()) : null,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Failed to persist activity log', [
                'module' => $module,
                'action' => $action,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Suy luận `company_id` liên quan từ đối tượng bị tác động hoặc từ công ty trực thuộc của người thực hiện.
     */
    private static function inferCompanyId(?Model $subject, ?User $actor): ?int
    {
        if ($subject !== null) {
            if ($subject::class === \App\Models\Company::class && $subject->getKey() !== null) {
                return $subject->exists ? (int) $subject->getKey() : null;
            }

            $direct = $subject->getAttribute('company_id');
            if ($direct !== null && $direct !== '') {
                return (int) $direct;
            }

            if ($subject instanceof \App\Models\Invoice) {
                $companyId = $subject->relationLoaded('restaurant')
                    ? $subject->restaurant?->company_id
                    : $subject->restaurant()->value('company_id');
                if ($companyId !== null) {
                    return (int) $companyId;
                }
            }
        }

        return $actor?->company_id !== null ? (int) $actor->company_id : null;
    }

    /**
     * Đệ quy loại bỏ / che kín các trường nhạy cảm (mật khẩu, token, API key) trước khi lưu JSON.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function sanitizeProperties(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);
            $isSensitive = false;
            foreach (self::SENSITIVE_KEYS as $needle) {
                if (str_contains($lowerKey, $needle)) {
                    $isSensitive = true;
                    break;
                }
            }

            if ($isSensitive) {
                $clean[$key] = '***';
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = self::sanitizeProperties($value);
            } elseif ($value instanceof \BackedEnum) {
                $clean[$key] = $value->value;
            } elseif ($value instanceof \DateTimeInterface) {
                $clean[$key] = $value->format('Y-m-d H:i:s');
            } elseif (is_string($value) && mb_strlen($value) > 1000) {
                $clean[$key] = mb_substr($value, 0, 1000).'…';
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
