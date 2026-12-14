<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller màn hình theo dõi Nhật ký hoạt động (`activity_logs`), dành riêng cho tài khoản quản trị toàn hệ thống:
 * hỗ trợ tìm kiếm toàn văn, lọc đa chiều (phân hệ, hành động, mức độ, người dùng, công ty, khoảng ngày) và dọn log cũ.
 */
final class ActivityLogController extends Controller
{
    /** Nhãn tiếng Việt cho từng phân hệ nhật ký. */
    public const MODULE_LABELS = [
        'auth' => 'Xác thực',
        'receipt' => 'Quét hóa đơn AI',
        'invoice' => 'Hóa đơn',
        'company' => 'Công ty',
        'restaurant' => 'Chi nhánh',
        'supplier' => 'Nhà cung cấp',
        'category' => 'Nhóm hàng',
        'product' => 'Sản phẩm',
        'role' => 'Vai trò phân quyền',
        'user' => 'Người dùng',
        'help_guide' => 'Hướng dẫn sử dụng',
        'ai_key' => 'Cấu hình API AI',
        'system' => 'Hệ thống',
    ];

    /** Nhãn tiếng Việt cho từng loại hành động nhật ký. */
    public const ACTION_LABELS = [
        'login' => 'Đăng nhập',
        'login_failed' => 'Đăng nhập thất bại',
        'logout' => 'Đăng xuất',
        'register' => 'Đăng ký tài khoản',
        'scan_success' => 'Quét thành công',
        'scan_failed' => 'Quét thất bại',
        'discard_scan' => 'Hủy bản quét',
        'created' => 'Tạo mới',
        'updated' => 'Cập nhật',
        'deleted' => 'Xóa',
        'duplicated' => 'Nhân bản',
        'upload_image' => 'Tải ảnh',
        'activated' => 'Kích hoạt API',
        'test_connection' => 'Kiểm tra kết nối',
        'failover' => 'Chuyển dự phòng',
        'pruned' => 'Dọn nhật ký cũ',
    ];

    /** Danh sách phân hệ gộp trong bộ lọc nhanh "Danh mục". */
    private const CATALOG_MODULES = ['company', 'restaurant', 'supplier', 'category', 'product'];

    /**
     * Hiển thị màn hình tra cứu nhật ký hoạt động kèm 4 chỉ số tổng quan và bộ lọc đa chiều.
     */
    public function index(Request $request): Response
    {
        $actor = $request->user();
        abort_unless($actor?->hasPermission('activity_logs.view'), 403);

        $scopedCompanyId = $actor->effectiveCompanyId();

        // 1. Chuẩn hóa tham số bộ lọc từ query string
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'module' => trim((string) $request->query('module', '')),
            'action' => trim((string) $request->query('action', '')),
            'level' => trim((string) $request->query('level', '')),
            'user_id' => trim((string) $request->query('user_id', '')),
            'company_id' => $scopedCompanyId !== null
                ? ($scopedCompanyId > 0 ? (string) $scopedCompanyId : '')
                : trim((string) $request->query('company_id', '')),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
        ];

        // 2. Xây dựng truy vấn lọc nhật ký (khóa theo công ty đối với quản trị viên được ủy quyền)
        $query = ActivityLog::query()->with('company:id,name')
            ->when($scopedCompanyId !== null, fn ($q) => $q->where('company_id', $scopedCompanyId));

        if ($filters['q'] !== '') {
            $like = '%'.$filters['q'].'%';
            $query->where(function ($sub) use ($like): void {
                $sub->where('description', 'like', $like)
                    ->orWhere('actor_name', 'like', $like)
                    ->orWhere('actor_email', 'like', $like)
                    ->orWhere('subject_label', 'like', $like)
                    ->orWhere('ip_address', 'like', $like)
                    ->orWhere('url', 'like', $like);
            });
        }

        if ($filters['module'] === 'catalog') {
            $query->whereIn('module', self::CATALOG_MODULES);
        } elseif ($filters['module'] !== '') {
            $query->where('module', $filters['module']);
        }

        if ($filters['action'] !== '') {
            $query->where('action', $filters['action']);
        }

        if ($filters['level'] === 'alerts') {
            $query->whereIn('level', ['warning', 'error']);
        } elseif (in_array($filters['level'], ['info', 'warning', 'error'], true)) {
            $query->where('level', $filters['level']);
        }

        if ($filters['user_id'] !== '' && ctype_digit($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        if ($filters['company_id'] !== '' && ctype_digit($filters['company_id'])) {
            $query->where('company_id', (int) $filters['company_id']);
        }

        $fromDate = self::parseDate($filters['date_from']);
        if ($fromDate !== null) {
            $query->where('created_at', '>=', $fromDate->startOfDay());
        }

        $toDate = self::parseDate($filters['date_to']);
        if ($toDate !== null) {
            $query->where('created_at', '<=', $toDate->endOfDay());
        }

        // 3. Phân trang 25 dòng/trang theo thứ tự mới nhất trước và gắn nhãn tiếng Việt
        $logs = $query
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (ActivityLog $log): array => [
                'id' => $log->id,
                'user_id' => $log->user_id,
                'company_id' => $log->company_id,
                'company_name' => $log->company?->name,
                'actor_name' => $log->actor_name,
                'actor_email' => $log->actor_email,
                'module' => $log->module,
                'module_label' => self::MODULE_LABELS[$log->module] ?? $log->module,
                'action' => $log->action,
                'action_label' => self::ACTION_LABELS[$log->action] ?? $log->action,
                'level' => $log->level,
                'subject_type' => $log->subject_type ? class_basename($log->subject_type) : null,
                'subject_id' => $log->subject_id,
                'subject_label' => $log->subject_label,
                'description' => $log->description,
                'properties' => $log->properties,
                'ip_address' => $log->ip_address,
                'user_agent' => $log->user_agent,
                'url' => $log->url,
                'method' => $log->method,
                'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
            ]);

        // 4. Tính 4 chỉ số tổng quan nhanh ở đầu trang trong duy nhất 1 truy vấn tổng hợp trên phạm vi 7 ngày gần nhất
        $todayStart = now()->startOfDay()->format('Y-m-d H:i:s');
        $sevenDaysAgo = now()->subDays(7)->format('Y-m-d H:i:s');
        $summaryRow = ActivityLog::query()
            ->when($scopedCompanyId !== null, fn ($q) => $q->where('company_id', $scopedCompanyId))
            ->where('created_at', '>=', $sevenDaysAgo)
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) AS today_total,
                 COALESCE(SUM(CASE WHEN module = 'receipt' AND action IN ('scan_success', 'scan_failed') AND created_at >= ? THEN 1 ELSE 0 END), 0) AS scans_today,
                 COALESCE(SUM(CASE WHEN level IN ('warning', 'error') THEN 1 ELSE 0 END), 0) AS alerts_7d",
                [$todayStart, $todayStart],
            )
            ->first();

        $stats = [
            'filtered_total' => $logs->total(),
            'today_total' => (int) ($summaryRow?->today_total ?? 0),
            'scans_today' => (int) ($summaryRow?->scans_today ?? 0),
            'alerts_7d' => (int) ($summaryRow?->alerts_7d ?? 0),
        ];

        return Inertia::render('ActivityLogs/Index', [
            'logs' => $logs,
            'stats' => $stats,
            'filters' => $filters,
            'users' => User::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('role', UserRole::User)->where('company_id', $scopedCompanyId))
                ->orderBy('name')->get(['id', 'name', 'email']),
            'companies' => Company::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('id', $scopedCompanyId))
                ->orderBy('name')->get(['id', 'name']),
            'modules' => collect(self::MODULE_LABELS)
                ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
                ->values()
                ->all(),
            'actions' => collect(self::ACTION_LABELS)
                ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
                ->values()
                ->all(),
        ]);
    }

    /**
     * Dọn dẹp các dòng nhật ký cũ hơn mốc ngày quản trị viên chọn để giữ cơ sở dữ liệu gọn nhẹ.
     */
    public function prune(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor?->hasPermission('activity_logs.prune'), 403);

        $scopedCompanyId = $actor->effectiveCompanyId();

        $data = $request->validate([
            'days' => ['required', 'integer', 'in:7,30,60,90,180'],
        ], [
            'days.required' => 'Vui lòng chọn mốc thời gian dọn nhật ký.',
            'days.in' => 'Mốc thời gian dọn nhật ký không hợp lệ.',
        ]);

        $days = (int) $data['days'];
        $cutoff = now()->subDays($days);

        $deleted = ActivityLog::query()
            ->when($scopedCompanyId !== null, fn ($q) => $q->where('company_id', $scopedCompanyId))
            ->where('created_at', '<', $cutoff)
            ->delete();

        ActivityLogger::log(
            module: 'system',
            action: 'pruned',
            description: "Dọn dẹp {$deleted} dòng nhật ký hoạt động cũ hơn {$days} ngày",
            properties: [
                'days' => $days,
                'deleted_count' => $deleted,
                'cutoff' => $cutoff->format('Y-m-d H:i:s'),
            ],
            level: 'warning',
            subjectLabel: "Trước {$days} ngày",
        );

        $message = $deleted > 0
            ? "Đã dọn {$deleted} dòng nhật ký cũ hơn {$days} ngày."
            : "Không có dòng nhật ký nào cũ hơn {$days} ngày để dọn.";

        return back()->with('success', $message);
    }

    /**
     * Phân tích chuỗi ngày dạng YYYY-MM-DD một cách an toàn (trả về null nếu rỗng hoặc sai định dạng).
     */
    private static function parseDate(string $raw): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('Y-m-d', $raw);

        return $parsed instanceof CarbonImmutable ? $parsed : null;
    }
}
