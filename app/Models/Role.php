<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DataScope;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Model lưu trữ Vai trò phân quyền tinh gọn (`roles`) gồm danh sách mã quyền (`permissions`)
 * và phạm vi dữ liệu 3 tầng (`all_company`, `assigned_branches`, `own_only`).
 * Tự động cache danh sách vai trò và làm mới ngay khi thêm/sửa/xóa để kiểm tra quyền 0 query thừa.
 */
class Role extends Model
{
    use RecordsActivity, TracksUserAudit;

    /** Khóa cache lưu toàn bộ bảng `roles` ánh xạ theo `id`. */
    public const CACHE_KEY = 'rbac.roles.all.v1';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'permissions',
        'data_scope',
        'is_system',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * Ép kiểu danh sách quyền (JSON -> array), phạm vi dữ liệu (Enum) và cờ trạng thái.
     */
    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'data_scope' => DataScope::class,
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Tự động xóa cache phân quyền mỗi khi bản ghi vai trò thay đổi.
     */
    protected static function booted(): void
    {
        static::saved(fn () => self::clearCache());
        static::deleted(fn () => self::clearCache());
    }

    /**
     * Danh sách người dùng đang được gán vai trò này.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'role_id');
    }

    /**
     * Danh sách mã quyền hiệu lực (đã lọc hợp lệ và mở rộng quyền ngụ ý như `manage` -> `view`).
     *
     * @return list<string>
     */
    public function resolvedPermissions(): array
    {
        if (! $this->is_active) {
            return [];
        }

        return Permissions::expandImplied(is_array($this->permissions) ? $this->permissions : []);
    }

    /**
     * Xóa bộ nhớ đệm bảng `roles`.
     */
    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Trả về toàn bộ vai trò dạng mảng ánh xạ `[id => [...]]` từ cache (tránh truy vấn DB lặp lại).
     *
     * @return array<int, array{id: int, name: string, slug: string, permissions: list<string>, data_scope: string, is_active: bool}>
     */
    public static function cachedMap(): array
    {
        return Cache::remember(self::CACHE_KEY, 3600, function (): array {
            if (! Schema::hasTable('roles')) {
                return [];
            }

            $map = [];
            foreach (self::query()->get(['id', 'name', 'slug', 'permissions', 'data_scope', 'is_active']) as $role) {
                $scope = $role->data_scope instanceof DataScope
                    ? $role->data_scope->value
                    : (string) ($role->data_scope ?? DataScope::AllCompany->value);
                $map[$role->id] = [
                    'id' => (int) $role->id,
                    'name' => (string) $role->name,
                    'slug' => (string) $role->slug,
                    'permissions' => $role->resolvedPermissions(),
                    'data_scope' => $scope,
                    'is_active' => (bool) $role->is_active,
                ];
            }

            return $map;
        });
    }

    /**
     * Tra cứu nhanh ID của một vai trò theo `slug` từ cache (trả null nếu chưa seed).
     */
    public static function idBySlug(string $slug): ?int
    {
        foreach (self::cachedMap() as $role) {
            if ($role['slug'] === $slug) {
                return $role['id'];
            }
        }

        return null;
    }

    /**
     * Sinh mã định danh (`slug`) chuẩn hóa và bảo đảm duy nhất từ tên vai trò (tự thêm hậu tố `-2`, `-3` nếu trùng).
     */
    public static function generateUniqueSlug(string $source, ?int $ignoreId = null): string
    {
        $base = Str::slug($source);
        if ($base === '') {
            $base = 'vai-tro';
        }
        $base = mb_substr($base, 0, 72);

        $slug = $base;
        $suffix = 2;
        while (self::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = mb_substr($base, 0, 72)."-{$suffix}";
            $suffix++;
        }

        return $slug;
    }

    /**
     * Danh sách mã định danh vai trò chuẩn gợi ý cho chuỗi nhà hàng / công ty (dùng dropdown chọn nhanh, tránh nhập nhầm).
     *
     * @return list<array{slug: string, name: string, description: string, data_scope: string, permissions: list<string>}>
     */
    public static function presetDefinitions(): array
    {
        return [
            [
                'slug' => 'company-manager',
                'name' => 'Quản lý công ty',
                'description' => 'Toàn quyền nghiệp vụ trong phạm vi công ty: xem mọi chi nhánh, báo cáo, hóa đơn và quản lý danh mục.',
                'data_scope' => DataScope::AllCompany->value,
                'permissions' => Permissions::operationalCodes(),
            ],
            [
                'slug' => 'branch-manager',
                'name' => 'Quản lý chi nhánh',
                'description' => 'Quét bill, đối soát/xóa hóa đơn, xem báo cáo và quản lý danh mục hàng hóa trong các chi nhánh được phân công.',
                'data_scope' => DataScope::AssignedBranches->value,
                'permissions' => ['dashboard.view', 'reports.view', 'receipts.scan', 'invoices.view', 'invoices.update', 'invoices.delete', 'companies.view', 'restaurants.view', 'suppliers.view', 'suppliers.manage', 'categories.manage', 'products.manage'],
            ],
            [
                'slug' => 'receipt-staff',
                'name' => 'Nhân viên nhập bill',
                'description' => 'Quét và xem hóa đơn tại chi nhánh được gán; ẩn báo cáo tổng hợp và không được xóa hóa đơn.',
                'data_scope' => DataScope::AssignedBranches->value,
                'permissions' => ['dashboard.view', 'receipts.scan', 'invoices.view', 'restaurants.view'],
            ],
            [
                'slug' => 'accountant',
                'name' => 'Kế toán đối soát',
                'description' => 'Xem Dashboard, Báo cáo đa chiều, tra cứu hóa đơn và cập nhật trạng thái/ghi chú đối soát trên toàn công ty.',
                'data_scope' => DataScope::AllCompany->value,
                'permissions' => ['dashboard.view', 'reports.view', 'invoices.view', 'invoices.update', 'companies.view', 'restaurants.view', 'suppliers.view', 'products.manage'],
            ],
            [
                'slug' => 'shift-manager',
                'name' => 'Quản lý ca',
                'description' => 'Quét bill, xem và xác nhận trạng thái hóa đơn trong chi nhánh trực thuộc ca làm việc.',
                'data_scope' => DataScope::AssignedBranches->value,
                'permissions' => ['dashboard.view', 'receipts.scan', 'invoices.view', 'invoices.update', 'restaurants.view', 'suppliers.view'],
            ],
            [
                'slug' => 'cashier',
                'name' => 'Thu ngân',
                'description' => 'Chỉ quét hóa đơn mới và xem lại đúng các hóa đơn do chính mình tạo trong ca.',
                'data_scope' => DataScope::OwnOnly->value,
                'permissions' => ['receipts.scan', 'invoices.view'],
            ],
            [
                'slug' => 'kitchen-manager',
                'name' => 'Bếp trưởng / Quản lý bếp',
                'description' => 'Quét bill nhập nguyên liệu, tra cứu hóa đơn chi nhánh và chuẩn hóa danh mục nhóm hàng, sản phẩm.',
                'data_scope' => DataScope::AssignedBranches->value,
                'permissions' => ['receipts.scan', 'invoices.view', 'suppliers.view', 'categories.manage', 'products.manage'],
            ],
            [
                'slug' => 'warehouse-staff',
                'name' => 'Thủ kho / Nhập hàng',
                'description' => 'Quét hóa đơn nhập kho, cập nhật nhà cung cấp, nhóm hàng và sản phẩm tại chi nhánh được phân công.',
                'data_scope' => DataScope::AssignedBranches->value,
                'permissions' => ['receipts.scan', 'invoices.view', 'suppliers.view', 'suppliers.manage', 'categories.manage', 'products.manage'],
            ],
            [
                'slug' => 'purchasing-staff',
                'name' => 'Nhân viên thu mua',
                'description' => 'Theo dõi nhà cung cấp, báo cáo mua vào và quét bill nhập hàng trên toàn công ty.',
                'data_scope' => DataScope::AllCompany->value,
                'permissions' => ['dashboard.view', 'reports.view', 'receipts.scan', 'invoices.view', 'suppliers.view', 'suppliers.manage', 'categories.manage', 'products.manage'],
            ],
            [
                'slug' => 'auditor',
                'name' => 'Kiểm soát nội bộ (Chỉ xem)',
                'description' => 'Chỉ xem Dashboard, Báo cáo đa chiều và toàn bộ hóa đơn/danh mục toàn công ty, không được sửa xóa.',
                'data_scope' => DataScope::AllCompany->value,
                'permissions' => ['dashboard.view', 'reports.view', 'invoices.view', 'companies.view', 'restaurants.view', 'suppliers.view'],
            ],
            [
                'slug' => 'branch-viewer',
                'name' => 'Xem dữ liệu chi nhánh (Chỉ xem)',
                'description' => 'Chỉ xem tổng quan, báo cáo và hóa đơn tại các chi nhánh được phân công, không thao tác chỉnh sửa.',
                'data_scope' => DataScope::AssignedBranches->value,
                'permissions' => ['dashboard.view', 'reports.view', 'invoices.view', 'restaurants.view'],
            ],
            [
                'slug' => 'company-admin',
                'name' => 'Quản trị công ty',
                'description' => 'Quản lý nhân sự, xem nhật ký hoạt động trong công ty trực thuộc cùng đầy đủ quyền nghiệp vụ.',
                'data_scope' => DataScope::AllCompany->value,
                'permissions' => array_merge(Permissions::operationalCodes(), ['users.view', 'users.manage', 'activity_logs.view']),
            ],
            [
                'slug' => 'system-operator',
                'name' => 'Quản trị vận hành',
                'description' => 'Ủy quyền quản trị nhân sự, vai trò, API AI, nhật ký hoạt động và tài liệu hướng dẫn sử dụng.',
                'data_scope' => DataScope::AllCompany->value,
                'permissions' => Permissions::allCodes(),
            ],
        ];
    }
}
