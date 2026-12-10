<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use App\Services\Vision\VisionManager;
use Illuminate\Support\ServiceProvider;

/**
 * Service Provider trung tâm của ứng dụng, đăng ký các binding phụ thuộc vào container Laravel.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Gắn interface ReceiptVisionProviderInterface với driver AI đang cấu hình trong VisionManager.
     */
    public function register(): void
    {
        $this->app->bind(ReceiptVisionProviderInterface::class, fn ($app) => $app->make(VisionManager::class)->driver());
    }

    /**
     * Khởi chạy các cấu hình ứng dụng sau khi toàn bộ service đã được đăng ký.
     */
    public function boot(): void {}
}
