<?php

declare(strict_types=1);

namespace App\Services\Vision;

use App\DTOs\VisionCredential;
use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use App\Services\Vision\Providers\GeminiVisionReceiptProvider;
use App\Services\Vision\Providers\MindeeReceiptProvider;
use App\Services\Vision\Providers\OpenAiVisionReceiptProvider;
use App\Services\Vision\Providers\TabscannerReceiptProvider;
use App\Services\Vision\Providers\VeryfiReceiptProvider;
use InvalidArgumentException;
use RuntimeException;

/**
 * Trình quản lý (Manager) chọn và khởi tạo Vision Provider hoàn toàn từ bảng `ai_credentials` trong DB:
 * mặc định chỉ dùng duy nhất 1 API đang được đánh dấu "Đang sử dụng" (`is_default = true`),
 * chỉ tự động chuyển key dự phòng khi công tắc `ai_fallback_enabled` được bật.
 */
final class VisionManager
{
    public function __construct(
        private AiCredentialResolver $resolver,
    ) {}

    /**
     * Trả về instance provider từ cấu hình API AI đang kích hoạt trong DB (không đọc API key từ `.env`).
     */
    public function driver(?string $name = null): ReceiptVisionProviderInterface
    {
        if ($name === null) {
            $candidates = $this->resolver->resolveDbCandidates();
            if ($candidates !== []) {
                return new FailoverVisionProvider(
                    manager: $this,
                    candidates: $candidates,
                    fallbackEnabled: $this->resolver->isFallbackEnabled(),
                );
            }

            // Trong unit test không khởi tạo DB (VD: VisionProviderTest), cho phép dùng config giả lập trong bộ nhớ
            if (app()->runningUnitTests() && $this->hasInMemoryConfig((string) config('vision.driver'))) {
                return $this->makeProviderByName((string) config('vision.driver'));
            }

            throw new RuntimeException('Hệ thống AI chưa được cấu hình hoặc chưa chọn API đang sử dụng. Vui lòng vào Quản lý API AI để thiết lập.');
        }

        return $this->makeProviderByName($name);
    }

    /**
     * Khởi tạo trực tiếp một provider cụ thể gắn với DTO `VisionCredential` từ DB.
     */
    public function makeProvider(VisionCredential $credential): ReceiptVisionProviderInterface
    {
        return match ($credential->provider) {
            'gemini' => new GeminiVisionReceiptProvider($credential),
            'openai' => new OpenAiVisionReceiptProvider($credential),
            'veryfi' => new VeryfiReceiptProvider($credential),
            'mindee' => new MindeeReceiptProvider($credential),
            'tabscanner' => new TabscannerReceiptProvider($credential),
            default => throw new InvalidArgumentException('Unknown Vision driver.'),
        };
    }

    /**
     * Kiểm tra hệ thống đã có cấu hình API AI đang hoạt động trong DB hay chưa.
     */
    public function isConfigured(?string $name = null): bool
    {
        if ($name === null) {
            if ($this->resolver->resolveDbCandidates() !== []) {
                return true;
            }

            return app()->runningUnitTests() && $this->hasInMemoryConfig((string) config('vision.driver'));
        }

        return $this->hasInMemoryConfig($name);
    }

    /**
     * Kiểm tra cấu hình giả lập trong bộ nhớ (chỉ dùng cho kiểm thử độc lập từng HTTP provider).
     */
    private function hasInMemoryConfig(string $driver): bool
    {
        return match ($driver) {
            'gemini' => trim((string) config('vision.gemini.api_key')) !== '',
            'openai' => trim((string) config('vision.openai.api_key')) !== '',
            'veryfi' => trim((string) config('vision.veryfi.client_id')) !== ''
                && trim((string) config('vision.veryfi.username')) !== ''
                && trim((string) config('vision.veryfi.api_key')) !== '',
            'mindee' => trim((string) config('vision.mindee.api_key')) !== '',
            'tabscanner' => trim((string) config('vision.tabscanner.api_key')) !== '',
            default => false,
        };
    }

    /**
     * Khởi tạo provider theo tên driver (dùng nội bộ hoặc trong unit test HTTP provider).
     */
    private function makeProviderByName(string $name): ReceiptVisionProviderInterface
    {
        return match ($name) {
            'gemini' => app(GeminiVisionReceiptProvider::class),
            'openai' => app(OpenAiVisionReceiptProvider::class),
            'veryfi' => app(VeryfiReceiptProvider::class),
            'mindee' => app(MindeeReceiptProvider::class),
            'tabscanner' => app(TabscannerReceiptProvider::class),
            default => throw new InvalidArgumentException('Unknown Vision driver.'),
        };
    }
}
