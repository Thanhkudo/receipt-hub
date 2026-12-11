<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Model lưu trữ thiết lập vận hành toàn hệ thống dạng khóa - giá trị (`system_settings`) có hỗ trợ cache.
 */
class SystemSetting extends Model
{
    /** Khóa cache lưu toàn bộ bảng thiết lập hệ thống. */
    public const CACHE_KEY = 'system_settings.all.v1';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'key',
        'value',
        'updated_by',
    ];

    /**
     * Đọc một thiết lập dạng boolean từ cache/DB, trả về `$default` nếu chưa được khai báo.
     */
    public static function getBool(string $key, bool $default = false): bool
    {
        $raw = self::getValue($key);
        if ($raw === null) {
            return $default;
        }

        return in_array(strtolower($raw), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Đọc giá trị chuỗi của một khóa cấu hình từ cache/DB.
     */
    public static function getValue(string $key, ?string $default = null): ?string
    {
        $all = self::cachedAll();

        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    /**
     * Lưu hoặc cập nhật một thiết lập và làm mới cache ngay lập tức.
     */
    public static function putValue(string $key, ?string $value): void
    {
        self::query()->updateOrCreate(
            ['key' => $key],
            [
                'value' => $value,
                'updated_by' => Auth::id(),
            ],
        );

        self::clearCache();
    }

    /**
     * Xóa bộ nhớ đệm bảng `system_settings`.
     */
    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Tải toàn bộ cặp khóa-giá trị từ cache (tự trả rỗng nếu bảng chưa được migrate).
     *
     * @return array<string, ?string>
     */
    private static function cachedAll(): array
    {
        return Cache::remember(self::CACHE_KEY, 3600, function (): array {
            if (! Schema::hasTable('system_settings')) {
                return [];
            }

            /** @var array<string, ?string> $pairs */
            $pairs = self::query()->pluck('value', 'key')->all();

            return $pairs;
        });
    }
}
