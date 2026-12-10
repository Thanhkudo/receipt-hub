<?php

declare(strict_types=1);

namespace App\Services\Vision;

use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use App\Services\Vision\Providers\GeminiVisionReceiptProvider;
use App\Services\Vision\Providers\MindeeReceiptProvider;
use App\Services\Vision\Providers\OpenAiVisionReceiptProvider;
use App\Services\Vision\Providers\TabscannerReceiptProvider;
use App\Services\Vision\Providers\VeryfiReceiptProvider;
use InvalidArgumentException;

/**
 * Trình quản lý (Manager) chọn và khởi tạo Vision Provider tương ứng với cấu hình `vision.driver`.
 */
final class VisionManager
{
    /**
     * Trả về instance provider theo tên driver được yêu cầu hoặc driver mặc định trong config/vision.php.
     */
    public function driver(?string $name = null): ReceiptVisionProviderInterface
    {
        return match ($name ?? config('vision.driver')) {
            'gemini' => app(GeminiVisionReceiptProvider::class),
            'openai' => app(OpenAiVisionReceiptProvider::class),
            'veryfi' => app(VeryfiReceiptProvider::class),
            'mindee' => app(MindeeReceiptProvider::class),
            'tabscanner' => app(TabscannerReceiptProvider::class),
            default => throw new InvalidArgumentException('Unknown Vision driver.'),
        };
    }

    /**
     * Kiểm tra driver hiện hành đã được cấu hình đủ thông tin xác thực hay chưa.
     */
    public function isConfigured(?string $name = null): bool
    {
        $driver = (string) ($name ?? config('vision.driver'));

        return match ($driver) {
            'gemini' => (string) config('vision.gemini.api_key') !== '',
            'openai' => (string) config('vision.openai.api_key') !== '',
            'veryfi' => (string) config('vision.veryfi.client_id') !== ''
                && (string) config('vision.veryfi.username') !== ''
                && (string) config('vision.veryfi.api_key') !== '',
            'mindee' => (string) config('vision.mindee.api_key') !== '',
            'tabscanner' => (string) config('vision.tabscanner.api_key') !== '',
            default => false,
        };
    }
}
