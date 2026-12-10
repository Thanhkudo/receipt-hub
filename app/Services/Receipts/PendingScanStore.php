<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\DTOs\ParsedReceiptData;
use App\Models\Invoice;
use App\Models\Restaurant;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Kho lưu trữ các phiên quét hóa đơn tạm chờ đối soát (hỗ trợ nhiều tab quét song song trên cùng trình duyệt).
 *
 * - Mỗi bản quét lưu độc lập trong Cache theo khóa riêng (`pending_scan:{scan_id}`) nên 2 tab quét cùng giây
 *   không ghi đè payload của nhau như khi lưu đơn lẻ trong bảng `sessions`.
 * - Danh sách `scan_id` theo từng cặp `(user_id, session_id)` được cập nhật dưới khóa đồng bộ (Cache::lock),
 *   giới hạn tối đa `MAX_PENDING_SCANS` bản gần nhất và tự động dọn ảnh tạm khi vượt giới hạn hoặc hết hạn.
 * - Tự động tương thích ngược với khóa session cũ `pending_scan` (nếu có).
 */
final class PendingScanStore
{
    /** Số lượng bản quét chờ đối soát tối đa giữ cùng lúc trong một phiên trình duyệt. */
    public const MAX_PENDING_SCANS = 5;

    /** Thời gian sống mặc định của mỗi bản quét tạm (24 giờ). */
    public const TTL_HOURS = 24;

    /**
     * Khởi tạo và trả về mã phiên ổn định gắn trong session trình duyệt (giữ nguyên giữa nhiều request trên cùng trình duyệt,
     * nhưng tách biệt hoàn toàn giữa 2 trình duyệt / 2 thiết bị đăng nhập cùng 1 tài khoản).
     */
    public function ensureSessionToken(Request $request): string
    {
        $token = $request->session()->get('pending_scan_session_token');
        if (! is_string($token) || $token === '') {
            $token = $request->session()->getId();
            if ($token === '') {
                $token = (string) Str::uuid();
            }
            $request->session()->put('pending_scan_session_token', $token);
        }

        return $token;
    }

    /**
     * Lưu một bản quét mới vào kho tạm theo `scan_id` riêng, đồng thời tự động dọn bản quá hạn/vượt giới hạn.
     *
     * @param  array<string, mixed>  $entry  Dữ liệu phiên quét (`scan`, `image_path`, `restaurant_id`, `type`, ...).
     * @return array<string, mixed> Bản ghi đã gắn đầy đủ `scan_id`, `user_id`, `session_id`, `created_at`.
     */
    public function put(Request $request, array $entry): array
    {
        $userId = (int) ($request->user()?->id ?? 0);
        $sessionId = $this->ensureSessionToken($request);
        $scanId = is_string($entry['scan_id'] ?? null) && $entry['scan_id'] !== ''
            ? $entry['scan_id']
            : (string) Str::uuid();

        $record = array_merge($entry, [
            'scan_id' => $scanId,
            'user_id' => $userId,
            'session_id' => $sessionId,
            'created_at' => now()->timestamp,
        ]);

        // 1. Lưu bản ghi quét vào khóa Cache độc lập theo scan_id để không bao giờ ghi đè tab khác
        Cache::put($this->itemKey($scanId), $record, now()->addHours(self::TTL_HOURS));

        // 2. Cập nhật danh sách chỉ mục theo (user_id, session_id) dưới khóa đồng bộ và dọn bản vượt giới hạn
        $evictedPaths = $this->withIndexLock($userId, $sessionId, function () use ($userId, $sessionId, $scanId): array {
            $ids = $this->readIndexIds($userId, $sessionId);
            $ids = array_values(array_filter($ids, fn (string $id): bool => $id !== $scanId && Cache::has($this->itemKey($id))));
            $ids[] = $scanId;

            $evicted = [];
            while (count($ids) > self::MAX_PENDING_SCANS) {
                $oldestId = array_shift($ids);
                if (! is_string($oldestId)) {
                    break;
                }
                $oldRecord = Cache::pull($this->itemKey($oldestId));
                if (is_array($oldRecord) && is_string($oldRecord['image_path'] ?? null)) {
                    $evicted[] = $oldRecord['image_path'];
                }
            }

            $this->writeIndexIds($userId, $sessionId, $ids);

            return $evicted;
        });

        // 3. Xóa an toàn các tệp ảnh tạm của những bản vừa bị đẩy ra khỏi giới hạn
        foreach ($evictedPaths as $oldPath) {
            $this->safeDeleteImage($oldPath);
        }

        // 4. Đồng bộ khóa session `pending_scan` về bản mới nhất để tương thích ngược
        $request->session()->put('pending_scan', $record);

        return $record;
    }

    /**
     * Tìm bản quét theo `scan_id` (hoặc lấy bản mới nhất trong phiên nếu `$scanId` rỗng),
     * đảm bảo đúng `user_id` và `session_id` (hỗ trợ cả bản legacy trong session).
     *
     * @return array<string, mixed>|null
     */
    public function find(Request $request, ?string $scanId = null): ?array
    {
        $userId = (int) ($request->user()?->id ?? 0);
        $sessionId = $this->readSessionToken($request);

        // 1. Nếu có chỉ định scan_id cụ thể -> tra cứu trực tiếp trong Cache theo khóa riêng
        if (is_string($scanId) && $scanId !== '') {
            $cached = Cache::get($this->itemKey($scanId));
            if (is_array($cached)) {
                return $this->belongsToSession($cached, $userId, $sessionId) ? $cached : null;
            }

            // Dự phòng kiểm tra bản legacy được bơm trực tiếp vào session
            $legacy = $this->legacyFromSession($request);
            if ($legacy !== null && hash_equals((string) $legacy['scan_id'], $scanId)) {
                return $legacy;
            }

            return null;
        }

        // 2. Không truyền scan_id -> lấy bản mới nhất còn hiệu lực trong chỉ mục phiên hiện tại
        $entries = $this->all($request);
        if ($entries !== []) {
            return end($entries) ?: null;
        }

        return null;
    }

    /**
     * Trả về toàn bộ danh sách bản quét tạm còn hiệu lực thuộc phiên trình duyệt hiện tại (từ cũ đến mới).
     *
     * @return list<array<string, mixed>>
     */
    public function all(Request $request): array
    {
        $userId = (int) ($request->user()?->id ?? 0);
        $sessionId = $this->readSessionToken($request);
        $ids = $sessionId !== '' ? $this->readIndexIds($userId, $sessionId) : [];

        $entries = [];
        $validIds = [];
        foreach ($ids as $id) {
            $item = Cache::get($this->itemKey($id));
            if (is_array($item) && $this->belongsToSession($item, $userId, $sessionId)) {
                $entries[$id] = $item;
                $validIds[] = $id;
            }
        }

        // Dọn chỉ mục nếu có bản ghi đã hết hạn TTL
        if (count($validIds) !== count($ids)) {
            $this->writeIndexIds($userId, $sessionId, $validIds);
        }

        // Hợp nhất bản legacy trong session (VD: test dùng withSession(['pending_scan' => ...]))
        $legacy = $this->legacyFromSession($request);
        if ($legacy !== null && ! isset($entries[$legacy['scan_id']])) {
            $entries[$legacy['scan_id']] = $legacy;
        }

        return array_values($entries);
    }

    /**
     * Trả về danh sách tóm tắt nhẹ của các bản quét đang chờ đối soát để hiển thị trên UI (Scan / Review).
     *
     * @return list<array<string, mixed>>
     */
    public function summaries(Request $request): array
    {
        $entries = $this->all($request);
        if ($entries === []) {
            return [];
        }

        $restaurantIds = array_values(array_unique(array_map(
            fn (array $entry): int => (int) ($entry['restaurant_id'] ?? 0),
            $entries,
        )));
        $restaurantNames = Restaurant::query()
            ->whereIn('id', $restaurantIds)
            ->pluck('name', 'id');

        // Hiển thị mới nhất lên đầu để người dùng dễ chọn
        $ordered = array_reverse($entries);

        return array_values(array_map(function (array $entry) use ($restaurantNames): array {
            $receipt = $entry['scan']['receipt'] ?? null;
            $supplierName = $receipt instanceof ParsedReceiptData ? $receipt->supplierName : null;
            $receiptCode = $receipt instanceof ParsedReceiptData ? $receipt->receiptCode : null;
            $totalAmount = $receipt instanceof ParsedReceiptData ? $receipt->totalAmount : null;
            $currency = $receipt instanceof ParsedReceiptData ? $receipt->currency : 'EUR';
            $restaurantId = (int) ($entry['restaurant_id'] ?? 0);

            return [
                'scan_id' => (string) $entry['scan_id'],
                'receipt_code' => $receiptCode,
                'supplier_name' => $supplierName,
                'total_amount' => $totalAmount,
                'currency' => $currency,
                'restaurant_name' => (string) ($restaurantNames[$restaurantId] ?? ''),
                'type' => (string) ($entry['type'] ?? 'buy'),
                'scanned_at' => $entry['scan']['scanned_at'] ?? null,
            ];
        }, $ordered));
    }

    /**
     * Xóa một bản quét khỏi kho tạm theo `scan_id`, tùy chọn xóa luôn ảnh tạm trên đĩa nếu không thuộc hóa đơn đã lưu.
     */
    public function forget(Request $request, string $scanId, bool $deleteImage = false): ?array
    {
        $userId = (int) ($request->user()?->id ?? 0);
        $sessionId = $this->readSessionToken($request);

        $removed = $this->withIndexLock($userId, $sessionId, function () use ($userId, $sessionId, $scanId): ?array {
            $existing = Cache::get($this->itemKey($scanId));
            $entry = (is_array($existing) && $this->belongsToSession($existing, $userId, $sessionId))
                ? $existing
                : null;

            if ($entry !== null) {
                Cache::forget($this->itemKey($scanId));
            }

            $ids = $this->readIndexIds($userId, $sessionId);
            $nextIds = array_values(array_filter($ids, fn (string $id): bool => $id !== $scanId));
            if (count($nextIds) !== count($ids)) {
                $this->writeIndexIds($userId, $sessionId, $nextIds);
            }

            return $entry;
        });

        // Kiểm tra thêm khóa legacy `pending_scan` trong session
        $legacy = $request->session()->get('pending_scan');
        if (is_array($legacy) && is_string($legacy['scan_id'] ?? null) && hash_equals($legacy['scan_id'], $scanId)) {
            $removed ??= $legacy;
            $request->session()->forget('pending_scan');
        }

        // Đồng bộ lại khóa `pending_scan` trỏ tới bản còn lại mới nhất (nếu vẫn còn tab khác đang mở)
        $remaining = $this->all($request);
        if ($remaining !== []) {
            $request->session()->put('pending_scan', end($remaining));
        } else {
            $request->session()->forget('pending_scan');
        }

        if ($deleteImage && is_array($removed) && is_string($removed['image_path'] ?? null)) {
            $this->safeDeleteImage($removed['image_path']);
        }

        return $removed;
    }

    /**
     * Thực thi thao tác trên một `scan_id` cụ thể dưới khóa đồng bộ ngắn hạn để chống bấm Lưu/Hủy đúp cùng lúc.
     */
    public function withScanLock(string $scanId, callable $callback): mixed
    {
        if ($scanId !== '' && Cache::getStore() instanceof LockProvider) {
            return Cache::lock("pending_scan:action:{$scanId}", 15)->block(5, $callback);
        }

        return $callback();
    }

    /**
     * Xóa tệp ảnh tạm trên disk `local` một cách an toàn:
     * chỉ xóa khi đường dẫn nằm trong thư mục `receipts/` và chưa thuộc bất kỳ hóa đơn nào trong DB (kể cả đã xóa mềm).
     */
    public function safeDeleteImage(?string $path): void
    {
        if (! is_string($path) || $path === '' || ! str_starts_with($path, 'receipts/')) {
            return;
        }

        if (Invoice::withTrashed()->where('image_path', $path)->exists()) {
            return;
        }

        Storage::disk('local')->delete($path);
    }

    /**
     * Đọc bản quét legacy lưu trực tiếp trong `session('pending_scan')` (nếu có) và đảm bảo có `scan_id`.
     *
     * @return array<string, mixed>|null
     */
    private function legacyFromSession(Request $request): ?array
    {
        $legacy = $request->session()->get('pending_scan');
        if (! is_array($legacy)) {
            return null;
        }

        $userId = (int) ($request->user()?->id ?? 0);
        $sessionToken = $this->readSessionToken($request);
        if (isset($legacy['user_id']) && (int) $legacy['user_id'] !== $userId) {
            return null;
        }
        if (isset($legacy['session_id']) && is_string($legacy['session_id']) && ($sessionToken === '' || ! hash_equals($legacy['session_id'], $sessionToken))) {
            return null;
        }

        if (! is_string($legacy['scan_id'] ?? null) || $legacy['scan_id'] === '') {
            $legacy['scan_id'] = (string) Str::uuid();
            $request->session()->put('pending_scan', $legacy);
        }

        return $legacy;
    }

    /**
     * Xác minh bản ghi trong Cache thuộc đúng người dùng và đúng phiên trình duyệt hiện tại.
     */
    private function belongsToSession(array $entry, int $userId, string $sessionId): bool
    {
        if (isset($entry['user_id']) && (int) $entry['user_id'] !== $userId) {
            return false;
        }

        if (isset($entry['session_id']) && is_string($entry['session_id']) && ($sessionId === '' || ! hash_equals($entry['session_id'], $sessionId))) {
            return false;
        }

        return true;
    }

    /** Đọc mã phiên hiện tại (ưu tiên token lưu trong session, dự phòng session ID hiện hành). */
    private function readSessionToken(Request $request): string
    {
        $token = $request->session()->get('pending_scan_session_token');
        if (is_string($token) && $token !== '') {
            return $token;
        }

        return (string) $request->session()->getId();
    }

    /**
     * Thực thi thao tác đọc-ghi chỉ mục phiên dưới khóa đồng bộ `Cache::lock` (khi store hỗ trợ LockProvider).
     */
    private function withIndexLock(int $userId, string $sessionId, callable $callback): mixed
    {
        if (Cache::getStore() instanceof LockProvider) {
            return Cache::lock("pending_scan_lock:{$userId}:{$sessionId}", 5)->block(3, $callback);
        }

        return $callback();
    }

    /**
     * Đọc mảng `scan_id` thuộc phiên hiện tại từ Cache.
     *
     * @return list<string>
     */
    private function readIndexIds(int $userId, string $sessionId): array
    {
        $raw = Cache::get($this->indexKey($userId, $sessionId));
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, fn ($id): bool => is_string($id) && $id !== ''));
    }

    /**
     * Ghi mảng `scan_id` thuộc phiên hiện tại vào Cache (xóa khóa khi rỗng).
     *
     * @param  list<string>  $ids
     */
    private function writeIndexIds(int $userId, string $sessionId, array $ids): void
    {
        $key = $this->indexKey($userId, $sessionId);
        if ($ids === []) {
            Cache::forget($key);

            return;
        }

        Cache::put($key, $ids, now()->addHours(self::TTL_HOURS));
    }

    /** Tạo khóa Cache riêng cho từng bản quét tạm theo `scan_id`. */
    private function itemKey(string $scanId): string
    {
        return "pending_scan:item:{$scanId}";
    }

    /** Tạo khóa Cache danh sách chỉ mục bản quét theo cặp `(user_id, session_id)`. */
    private function indexKey(int $userId, string $sessionId): string
    {
        return "pending_scan:index:{$userId}:{$sessionId}";
    }
}
