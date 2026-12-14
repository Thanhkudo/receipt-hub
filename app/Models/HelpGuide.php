<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Model lưu trữ cấu hình hướng dẫn sử dụng theo từng đường dẫn URL (`help_guides`).
 * Hỗ trợ chuẩn hóa đường dẫn, khớp chính xác hoặc theo wildcard (`/invoices/*`, `/invoices/{id}`)
 * và tự động quản lý cache để tránh truy vấn DB lặp lại trên mỗi lần chuyển trang.
 */
class HelpGuide extends Model
{
    use RecordsActivity, TracksUserAudit;

    /** Khóa cache lưu danh sách hướng dẫn đang kích hoạt. */
    public const CACHE_KEY = 'help_guides.active.v2';

    /** Ánh xạ tên màn hình tiếng Việt thân thiện cho từng đường dẫn hệ thống (thay vì hiện URL thô). */
    public const PAGE_LABELS = [
        '/login' => 'Đăng nhập hệ thống',
        '/register' => 'Đăng ký tài khoản',
        '/' => 'Tổng quan tài chính (Dashboard)',
        '/reports' => 'Báo cáo & thống kê',
        '/receipts/scan' => 'Quét hóa đơn mới',
        '/receipts/review' => 'Đối soát & lưu hóa đơn',
        '/invoices' => 'Danh sách hóa đơn',
        '/invoices/*' => 'Chi tiết hóa đơn',
        '/companies' => 'Quản lý công ty',
        '/restaurants' => 'Quản lý chi nhánh',
        '/suppliers' => 'Nhà cung cấp',
        '/categories' => 'Nhóm hàng / món ăn',
        '/products' => 'Sản phẩm / món ăn',
        '/roles' => 'Vai trò & phân quyền',
        '/users' => 'Quản lý người dùng',
        '/help-guides' => 'Cấu hình hướng dẫn sử dụng',
        '/activity-logs' => 'Nhật ký hoạt động hệ thống',
        '/ai-keys' => 'Quản lý API & Key mô hình AI',
    ];

    /** Các đường dẫn công khai (khách chưa đăng nhập) được phép hiển thị hướng dẫn tương ứng. */
    public const PUBLIC_GUIDE_PATHS = ['/login', '/register'];

    protected $fillable = [
        'url_pattern',
        'title',
        'summary',
        'content',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    /**
     * Khai báo ép kiểu dữ liệu cho các cột trạng thái và thứ tự ưu tiên.
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Tự động chuẩn hóa URL khi lưu và xóa cache mỗi khi dữ liệu hướng dẫn thay đổi.
     */
    protected static function booted(): void
    {
        static::saving(function (self $guide): void {
            $guide->url_pattern = self::normalizeUrlPattern((string) $guide->url_pattern);
        });

        static::saved(fn () => self::clearCache());
        static::deleted(fn () => self::clearCache());
    }

    /**
     * Xóa cache danh sách hướng dẫn đang hoạt động.
     */
    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Chuẩn hóa chuỗi đường dẫn người dùng nhập về dạng thống nhất bắt đầu bằng `/`
     * (tự động bóc tên miền nếu dán cả URL đầy đủ, bỏ query string/hash và bỏ dấu `/` ở cuối trừ trang chủ).
     */
    public static function normalizeUrlPattern(string $raw): string
    {
        $value = trim($raw);
        if ($value === '') {
            return '/';
        }

        if (preg_match('#^https?://#i', $value) === 1) {
            $parsedPath = parse_url($value, PHP_URL_PATH);
            $value = is_string($parsedPath) ? $parsedPath : '/';
        }

        $value = explode('?', $value, 2)[0];
        $value = explode('#', $value, 2)[0];
        $value = preg_replace('#/+#', '/', $value) ?? $value;

        if (! str_starts_with($value, '/')) {
            $value = '/'.$value;
        }

        if ($value !== '/') {
            $value = rtrim($value, '/');
        }

        return $value === '' ? '/' : $value;
    }

    /**
     * Kiểm tra một mẫu URL (`url_pattern`) có khớp với đường dẫn thực tế hay không.
     * Hỗ trợ khớp chính xác, wildcard `*` và tham số phân đoạn `{id}`.
     */
    public static function matchesPattern(string $pattern, string $path): bool
    {
        $normalizedPattern = self::normalizeUrlPattern($pattern);
        $normalizedPath = self::normalizeUrlPattern($path);

        if ($normalizedPattern === $normalizedPath) {
            return true;
        }

        if (! str_contains($normalizedPattern, '*') && ! str_contains($normalizedPattern, '{')) {
            return false;
        }

        // Chuyển các ký tự đặc biệt thành regex an toàn, riêng `*` khớp mọi chuỗi và `{param}` khớp 1 phân đoạn URL.
        $regex = preg_quote($normalizedPattern, '#');
        $regex = preg_replace('#\\\\\{[^/]+\\\\\}#', '[^/]+', $regex) ?? $regex;
        $regex = str_replace('\*', '.*', $regex);

        return preg_match('#^'.$regex.'$#u', $normalizedPath) === 1;
    }

    /**
     * Tìm hướng dẫn sử dụng đang bật phù hợp nhất với đường dẫn URL hiện tại.
     * Ưu tiên: khớp chính xác tuyệt đối -> mẫu wildcard/tham số cụ thể nhất -> `sort_order` nhỏ nhất.
     *
     * @return array{id: int, url_pattern: string, title: string, summary: ?string, content: string, updated_at: ?string}|null
     */
    public static function findForPath(string $rawPath): ?array
    {
        $path = self::normalizeUrlPattern($rawPath);
        $guides = self::cachedActiveGuides();

        // 1. Ưu tiên khớp chính xác tuyệt đối trước
        foreach ($guides as $guide) {
            if ($guide['url_pattern'] === $path) {
                return $guide;
            }
        }

        // 2. Nếu không có khớp chính xác thì chọn mẫu wildcard/tham số cụ thể nhất
        $matched = array_values(array_filter(
            $guides,
            fn (array $guide): bool => self::matchesPattern($guide['url_pattern'], $path),
        ));

        if ($matched === []) {
            return null;
        }

        usort($matched, function (array $a, array $b): int {
            $scoreA = self::patternSpecificity($a);
            $scoreB = self::patternSpecificity($b);

            return $scoreB <=> $scoreA;
        });

        return $matched[0];
    }

    /**
     * Trả về tên màn hình tiếng Việt dễ hiểu tương ứng với mẫu đường dẫn URL (hoặc tự tạo tên gọn nếu là URL tùy chỉnh).
     */
    public static function labelForPattern(string $pattern): string
    {
        $normalized = self::normalizeUrlPattern($pattern);

        if (isset(self::PAGE_LABELS[$normalized])) {
            return self::PAGE_LABELS[$normalized];
        }

        foreach (self::PAGE_LABELS as $knownPattern => $label) {
            if (self::matchesPattern($knownPattern, $normalized)) {
                return $label;
            }
        }

        return 'Trang tùy chỉnh';
    }

    /**
     * Đọc danh sách hướng dẫn đang kích hoạt từ cache (tránh truy vấn lặp lại trên mỗi trang).
     *
     * @return list<array{id: int, url_pattern: string, page_label: string, title: string, summary: ?string, content: string, sort_order: int, updated_at: ?string}>
     */
    public static function cachedActiveGuides(): array
    {
        return Cache::remember(self::CACHE_KEY, 3600, function (): array {
            if (! Schema::hasTable('help_guides')) {
                return [];
            }

            return self::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'url_pattern', 'title', 'summary', 'content', 'sort_order', 'updated_at'])
                ->map(fn (self $guide): array => [
                    'id' => $guide->id,
                    'url_pattern' => $guide->url_pattern,
                    'page_label' => self::labelForPattern($guide->url_pattern),
                    'title' => $guide->title,
                    'summary' => $guide->summary,
                    'content' => $guide->content,
                    'sort_order' => $guide->sort_order,
                    'updated_at' => $guide->updated_at?->toDateTimeString(),
                ])
                ->all();
        });
    }

    /**
     * Tính điểm độ cụ thể của một mẫu URL wildcard để chọn hướng dẫn sát nhất.
     *
     * @param array{id: int, url_pattern: string, sort_order: int} $guide
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int}
     */
    private static function patternSpecificity(array $guide): array
    {
        $pattern = $guide['url_pattern'];
        $segments = array_values(array_filter(explode('/', trim($pattern, '/')), fn (string $s): bool => $s !== ''));
        $literalSegments = 0;
        $wildcardCount = 0;

        foreach ($segments as $segment) {
            if (str_contains($segment, '*') || (str_starts_with($segment, '{') && str_ends_with($segment, '}'))) {
                $wildcardCount++;
            } else {
                $literalSegments++;
            }
        }

        $literalChars = strlen((string) preg_replace('#(\*|\{[^}]+\})#', '', $pattern));

        return [
            $literalSegments,
            -$wildcardCount,
            $literalChars,
            -$guide['sort_order'],
            -$guide['id'],
        ];
    }
}
