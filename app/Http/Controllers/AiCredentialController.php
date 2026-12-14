<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AiCredentialRequest;
use App\Models\AiCredential;
use App\Models\SystemSetting;
use App\Services\ActivityLogger;
use App\Services\Vision\AiCredentialResolver;
use App\Services\Vision\AiCredentialTester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller quản lý cấu hình API Key & mô hình AI trích xuất hóa đơn (`/ai-keys`).
 * Tuyệt đối chỉ dành riêng cho tài khoản quản trị toàn hệ thống; khóa thật được mã hóa AES-256 trong DB
 * và không bao giờ trả nguyên văn ra trình duyệt.
 */
final class AiCredentialController extends Controller
{
    /**
     * Hiển thị màn hình quản lý API Key & mô hình AI kèm trạng thái API đang sử dụng và công tắc dự phòng.
     */
    public function index(Request $request, AiCredentialResolver $resolver): Response
    {
        abort_unless($request->user()?->hasPermission('ai_keys.manage'), 403);

        $rows = AiCredential::query()
            ->with(['creator:id,name', 'updater:id,name'])
            ->orderByDesc('is_default')
            ->orderByDesc('is_active')
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->map(function (AiCredential $c): array {
                $secrets = is_array($c->credentials) ? $c->credentials : [];

                return [
                    'id' => $c->id,
                    'provider' => $c->provider,
                    'provider_label' => AiCredential::PROVIDERS[$c->provider]['label'] ?? $c->provider,
                    'provider_short' => AiCredential::PROVIDERS[$c->provider]['short'] ?? $c->provider,
                    'name' => $c->name,
                    'model' => $c->model,
                    'key_hint' => $c->key_hint,
                    'has_client_id' => trim((string) ($secrets['client_id'] ?? '')) !== '',
                    'has_username' => trim((string) ($secrets['username'] ?? '')) !== '',
                    'endpoint' => isset($secrets['endpoint']) ? (string) $secrets['endpoint'] : '',
                    'auto_delete' => array_key_exists('auto_delete', $secrets) ? (bool) $secrets['auto_delete'] : true,
                    'region' => isset($secrets['region']) ? (string) $secrets['region'] : '',
                    'is_default' => $c->is_default,
                    'is_active' => $c->is_active,
                    'is_in_cooldown' => $c->isInCooldown(),
                    'cooldown_until' => $c->cooldown_until?->format('Y-m-d H:i:s'),
                    'priority' => $c->priority,
                    'notes' => $c->notes,
                    'usage_count' => $c->usage_count,
                    'failure_count' => $c->failure_count,
                    'last_used_at' => $c->last_used_at?->format('Y-m-d H:i:s'),
                    'last_error_at' => $c->last_error_at?->format('Y-m-d H:i:s'),
                    'last_error_message' => $c->last_error_message,
                    'creator' => $c->creator ? ['id' => $c->creator->id, 'name' => $c->creator->name] : null,
                    'updater' => $c->updater ? ['id' => $c->updater->id, 'name' => $c->updater->name] : null,
                    'updated_at' => $c->updated_at?->format('Y-m-d H:i:s'),
                ];
            })
            ->values();

        return Inertia::render('AiKeys/Index', [
            'credentials' => $rows,
            'providers' => collect(AiCredential::PROVIDERS)
                ->map(fn (array $meta, string $key): array => ['key' => $key] + $meta)
                ->values()
                ->all(),
            'fallbackEnabled' => $resolver->isFallbackEnabled(),
        ]);
    }

    /**
     * Tạo mới một cấu hình API Key / mô hình AI (mã hóa toàn bộ thông số bí mật trước khi lưu).
     */
    public function store(AiCredentialRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $provider = $data['provider'];
        $secrets = $this->buildSecretsPayload($provider, $data, []);
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
        $wantsDefault = (bool) ($data['is_default'] ?? false);

        DB::transaction(function () use ($provider, $data, $secrets, $isActive, $wantsDefault): void {
            $hasAnyDefault = AiCredential::query()->where('is_default', true)->exists();
            $makeDefault = $wantsDefault || ($isActive && ! $hasAnyDefault);

            if ($makeDefault) {
                AiCredential::query()->where('is_default', true)->update(['is_default' => false]);
            }

            AiCredential::query()->create([
                'provider' => $provider,
                'name' => $data['name'],
                'model' => $data['model'] ?? (AiCredential::PROVIDERS[$provider]['default_model'] ?: null),
                'credentials' => $secrets,
                'key_hint' => AiCredential::maskKey($secrets['api_key'] ?? null),
                'is_default' => $makeDefault,
                'is_active' => $makeDefault ? true : $isActive,
                'priority' => (int) ($data['priority'] ?? 10),
                'notes' => $data['notes'] ?? null,
            ]);
        });

        AiCredentialResolver::clearCache();

        return back()->with('success', 'Đã thêm cấu hình API AI mới.');
    }

    /**
     * Cập nhật cấu hình API AI (nếu bỏ trống ô khóa bí mật thì giữ nguyên khóa đã mã hóa trước đó).
     */
    public function update(AiCredentialRequest $request, AiCredential $aiCredential): RedirectResponse
    {
        $data = $request->validated();
        $provider = $data['provider'];
        $existingSecrets = $aiCredential->provider === $provider && is_array($aiCredential->credentials)
            ? $aiCredential->credentials
            : [];
        $secrets = $this->buildSecretsPayload($provider, $data, $existingSecrets);

        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $aiCredential->is_active;
        $wantsDefault = array_key_exists('is_default', $data) ? (bool) $data['is_default'] : $aiCredential->is_default;
        $makeDefault = $wantsDefault && $isActive;

        DB::transaction(function () use ($aiCredential, $provider, $data, $secrets, $isActive, $makeDefault): void {
            if ($makeDefault) {
                AiCredential::query()
                    ->where('id', '!=', $aiCredential->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $aiCredential->update([
                'provider' => $provider,
                'name' => $data['name'],
                'model' => $data['model'] ?? null,
                'credentials' => $secrets,
                'key_hint' => AiCredential::maskKey($secrets['api_key'] ?? null),
                'is_default' => $makeDefault,
                'is_active' => $isActive,
                'priority' => (int) ($data['priority'] ?? $aiCredential->priority),
                'notes' => $data['notes'] ?? null,
                'cooldown_until' => $makeDefault ? null : $aiCredential->cooldown_until,
            ]);
        });

        AiCredentialResolver::clearCache();

        return back()->with('success', 'Đã cập nhật cấu hình API AI.');
    }

    /**
     * Chọn ngay một cấu hình làm API "Đang sử dụng" duy nhất (1 chạm, có hiệu lực tức thì).
     */
    public function activate(Request $request, AiCredential $aiCredential): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('ai_keys.manage'), 403);

        if (! $aiCredential->hasRequiredSecrets()) {
            throw ValidationException::withMessages([
                'ai_key' => 'Cấu hình này chưa đủ thông tin xác thực để kích hoạt.',
            ]);
        }

        DB::transaction(function () use ($aiCredential): void {
            AiCredential::query()
                ->where('id', '!=', $aiCredential->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $aiCredential->forceFill([
                'is_default' => true,
                'is_active' => true,
                'cooldown_until' => null,
            ])->saveQuietly();
        });

        AiCredentialResolver::clearCache();

        $providerLabel = AiCredential::PROVIDERS[$aiCredential->provider]['short'] ?? $aiCredential->provider;
        ActivityLogger::log(
            module: 'ai_key',
            action: 'activated',
            description: "Chọn dùng API AI: {$aiCredential->name} ({$providerLabel})",
            subject: $aiCredential,
            properties: [
                'provider' => $aiCredential->provider,
                'model' => $aiCredential->model,
            ],
            subjectLabel: $aiCredential->name,
        );

        return back()->with('success', "Đã chuyển sang sử dụng API \"{$aiCredential->name}\" ({$providerLabel}).");
    }

    /**
     * Bật hoặc tạm tắt nhanh một cấu hình API AI (nếu tắt cấu hình đang dùng chính sẽ bỏ cờ mặc định).
     */
    public function toggle(Request $request, AiCredential $aiCredential): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('ai_keys.manage'), 403);

        $nextActive = ! $aiCredential->is_active;
        $wasDefault = $aiCredential->is_default;

        $aiCredential->update([
            'is_active' => $nextActive,
            'is_default' => $nextActive ? $wasDefault : false,
            'cooldown_until' => $nextActive ? null : $aiCredential->cooldown_until,
        ]);

        AiCredentialResolver::clearCache();

        if (! $nextActive && $wasDefault) {
            return back()->with('success', 'Đã tạm tắt cấu hình này. Hãy chọn 1 API AI khác làm đang sử dụng để tiếp tục quét hóa đơn.');
        }

        return back()->with('success', $nextActive ? 'Đã bật cấu hình API AI.' : 'Đã tạm tắt cấu hình API AI.');
    }

    /**
     * Kiểm tra kết nối trực tiếp của một cấu hình API AI (không tốn lượt quét hóa đơn) và trả JSON kết quả.
     */
    public function test(
        Request $request,
        AiCredential $aiCredential,
        AiCredentialResolver $resolver,
        AiCredentialTester $tester,
    ): JsonResponse {
        abort_unless($request->user()?->hasPermission('ai_keys.manage'), 403);

        $result = $tester->test($resolver->fromModel($aiCredential));

        if ($result['ok']) {
            AiCredential::query()->whereKey($aiCredential->id)->update([
                'last_error_message' => null,
                'cooldown_until' => null,
            ]);
            AiCredentialResolver::clearCache();
        } else {
            AiCredential::query()->whereKey($aiCredential->id)->update([
                'last_error_at' => now(),
                'last_error_message' => mb_substr($result['message'], 0, 500),
            ]);
        }

        ActivityLogger::log(
            module: 'ai_key',
            action: 'test_connection',
            description: ($result['ok'] ? 'Kiểm tra kết nối API thành công: ' : 'Kiểm tra kết nối API thất bại: ').$aiCredential->name,
            subject: $aiCredential,
            properties: [
                'provider' => $aiCredential->provider,
                'model' => $aiCredential->model,
                'ok' => $result['ok'],
                'latency_ms' => $result['latency_ms'],
                'message' => $result['message'],
            ],
            level: $result['ok'] ? 'info' : 'warning',
            subjectLabel: $aiCredential->name,
        );

        return response()->json($result);
    }

    /**
     * Cập nhật chế độ dự phòng tự động (`ai_fallback_enabled` mặc định tắt = chỉ dùng duy nhất 1 API đang chọn).
     */
    public function updateSettings(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('ai_keys.manage'), 403);

        $data = $request->validate([
            'fallback_enabled' => ['required', 'boolean'],
        ]);

        $enabled = (bool) $data['fallback_enabled'];
        SystemSetting::putValue(AiCredentialResolver::SETTING_FALLBACK_ENABLED, $enabled ? '1' : '0');
        AiCredentialResolver::clearCache();

        ActivityLogger::log(
            module: 'ai_key',
            action: 'updated',
            description: $enabled
                ? 'Bật chế độ tự động chuyển API dự phòng khi hết lượt / quá tải'
                : 'Tắt chế độ dự phòng — chỉ dùng duy nhất 1 API AI đang chọn',
            properties: ['fallback_enabled' => $enabled],
            subjectLabel: 'Chế độ định tuyến AI',
        );

        return back()->with('success', $enabled
            ? 'Đã bật chế độ tự động chuyển dự phòng khi API chính hết lượt hoặc quá tải.'
            : 'Đã chuyển về chế độ chỉ sử dụng duy nhất 1 API đang chọn.');
    }

    /**
     * Xóa vĩnh viễn một cấu hình API AI khỏi cơ sở dữ liệu.
     */
    public function destroy(Request $request, AiCredential $aiCredential): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('ai_keys.manage'), 403);

        $wasDefault = $aiCredential->is_default;
        $aiCredential->delete();
        AiCredentialResolver::clearCache();

        return back()->with('success', $wasDefault
            ? 'Đã xóa cấu hình API đang dùng. Hãy chọn 1 API AI khác làm đang sử dụng để tiếp tục quét hóa đơn.'
            : 'Đã xóa cấu hình API AI.');
    }

    /**
     * Gộp thông số bí mật mới với dữ liệu cũ (chỉ ghi đè khi quản trị viên nhập giá trị mới).
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $existing
     * @return array<string, mixed>
     */
    private function buildSecretsPayload(string $provider, array $data, array $existing): array
    {
        $secrets = $existing;

        if (! empty($data['api_key'])) {
            $secrets['api_key'] = $data['api_key'];
        }

        if ($provider === 'veryfi') {
            if (! empty($data['client_id'])) {
                $secrets['client_id'] = $data['client_id'];
            }
            if (! empty($data['username'])) {
                $secrets['username'] = $data['username'];
            }
            if (array_key_exists('endpoint', $data)) {
                if (! empty($data['endpoint'])) {
                    $secrets['endpoint'] = $data['endpoint'];
                } else {
                    unset($secrets['endpoint']);
                }
            }
            $secrets['auto_delete'] = array_key_exists('auto_delete', $data)
                ? (bool) $data['auto_delete']
                : (bool) ($existing['auto_delete'] ?? true);
        } elseif ($provider === 'tabscanner') {
            if (array_key_exists('region', $data)) {
                if (! empty($data['region'])) {
                    $secrets['region'] = strtolower((string) $data['region']);
                } else {
                    unset($secrets['region']);
                }
            }
        }

        return $secrets;
    }
}
