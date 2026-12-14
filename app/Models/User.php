<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DataScope;
use App\Enums\UserRole;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use App\Support\Permissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Model đại diện cho tài khoản người dùng (gồm nhân viên gắn công ty/vai trò và tài khoản quản trị toàn hệ thống).
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, RecordsActivity, TracksUserAudit;

    /** Bộ nhớ đệm trong vòng đời request cho danh sách ID chi nhánh được phân công. */
    /** @var list<int>|null */
    private ?array $cachedAssignedRestaurantIds = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'restaurant_id',
        'name',
        'email',
        'role',
        'role_id',
        'password',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'role_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Quan hệ tới công ty chủ quản của người dùng (null với tài khoản quản trị toàn hệ thống).
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Quan hệ tới chi nhánh / nhà hàng mặc định của nhân viên (tự động chọn sẵn khi quét hóa đơn).
     */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    /**
     * Quan hệ tới vai trò phân quyền nghiệp vụ trong bảng `roles`.
     */
    public function assignedRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /**
     * Danh sách các chi nhánh được phân công truy cập trong bảng `user_restaurants`.
     */
    public function assignedRestaurants(): BelongsToMany
    {
        return $this->belongsToMany(Restaurant::class, 'user_restaurants');
    }

    /**
     * Kiểm tra người dùng có quyền quản trị tối cao toàn hệ thống hay không.
     */
    public function isSuperadmin(): bool
    {
        return $this->role === UserRole::Superadmin;
    }

    /**
     * Đọc bản ghi vai trò đã cache cho người dùng hiện tại (0 query DB).
     *
     * @return array{id: int, name: string, slug: string, permissions: list<string>, data_scope: string, is_active: bool}|null
     */
    public function resolvedRoleData(): ?array
    {
        if ($this->role_id === null) {
            return null;
        }

        return Role::cachedMap()[(int) $this->role_id] ?? null;
    }

    /**
     * Danh sách mã quyền hiệu lực của tài khoản hiện tại.
     * - Tài khoản quản trị toàn hệ thống hưởng đủ toàn bộ 21 quyền (nghiệp vụ + quản trị).
     * - Tài khoản cũ chưa gắn `role_id` chỉ hưởng 14 quyền nghiệp vụ (không bao giờ tự mở quyền quản trị).
     * - Tài khoản đã gắn `role_id` hưởng đúng quyền của vai trò đó (rỗng nếu vai trò đang bị tắt).
     *
     * @return list<string>
     */
    public function effectivePermissions(): array
    {
        if ($this->isSuperadmin()) {
            return Permissions::allCodes();
        }

        if ($this->role_id === null) {
            return Permissions::operationalCodes();
        }

        $role = $this->resolvedRoleData();
        if ($role === null || ! $role['is_active']) {
            return [];
        }

        return $role['permissions'];
    }

    /**
     * Chống leo thang quyền: kiểm tra tài khoản hiện tại có sở hữu đầy đủ tập quyền dự định cấp/chỉnh sửa hay không.
     *
     * @param  list<string>  $permissions
     */
    public function canGrantPermissions(array $permissions): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        return array_diff(Permissions::expandImplied($permissions), $this->effectivePermissions()) === [];
    }

    /**
     * Kiểm tra tài khoản có một mã quyền cụ thể hay không.
     */
    public function hasPermission(string $permission): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        return in_array($permission, $this->effectivePermissions(), true);
    }

    /**
     * Kiểm tra tài khoản có ít nhất một quyền trong danh sách truyền vào hay không.
     *
     * @param  list<string>  $permissions
     */
    public function hasAnyPermission(array $permissions): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        $effective = array_flip($this->effectivePermissions());
        foreach ($permissions as $code) {
            if (isset($effective[$code])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Phạm vi dữ liệu hiệu lực của tài khoản (`all_company`, `assigned_branches`, `own_only`).
     */
    public function dataScope(): DataScope
    {
        if ($this->isSuperadmin() || $this->role_id === null) {
            return DataScope::AllCompany;
        }

        $role = $this->resolvedRoleData();
        if ($role === null || ! $role['is_active']) {
            return DataScope::OwnOnly;
        }

        return DataScope::tryFrom($role['data_scope']) ?? DataScope::AllCompany;
    }

    /**
     * Kiểm tra tài khoản có bị giới hạn chỉ xem hóa đơn do chính mình tạo hay không.
     */
    public function onlyOwnRecords(): bool
    {
        return ! $this->isSuperadmin() && $this->dataScope() === DataScope::OwnOnly;
    }

    /**
     * Trả về company_id dùng để lọc dữ liệu: null nếu có toàn quyền, company_id nếu thuộc công ty, hoặc 0 nếu chưa gắn công ty.
     */
    public function effectiveCompanyId(): ?int
    {
        if ($this->isSuperadmin()) {
            return null;
        }

        return $this->company_id !== null ? (int) $this->company_id : 0;
    }

    /**
     * Trả về danh sách ID chi nhánh được phép truy cập:
     * - `null`: không giới hạn chi nhánh (toàn hệ thống hoặc `all_company`).
     * - `list<int>`: danh sách chi nhánh thuộc công ty được phân công (`user_restaurants` + `restaurant_id` mặc định).
     *
     * @return list<int>|null
     */
    public function allowedRestaurantIds(): ?array
    {
        if ($this->isSuperadmin() || $this->dataScope() === DataScope::AllCompany) {
            return null;
        }

        if ($this->company_id === null) {
            return [];
        }

        if ($this->cachedAssignedRestaurantIds === null) {
            $ids = $this->assignedRestaurants()
                ->where('restaurants.company_id', $this->company_id)
                ->pluck('restaurants.id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($this->restaurant_id !== null) {
                $defaultBelongs = Restaurant::query()
                    ->where('id', $this->restaurant_id)
                    ->where('company_id', $this->company_id)
                    ->exists();
                if ($defaultBelongs) {
                    $ids[] = (int) $this->restaurant_id;
                }
            }

            $this->cachedAssignedRestaurantIds = array_values(array_unique($ids));
        }

        return $this->cachedAssignedRestaurantIds;
    }

    /**
     * Xóa bộ nhớ đệm danh sách chi nhánh trên instance hiện tại sau khi đồng bộ `user_restaurants`.
     */
    public function forgetAllowedRestaurantCache(): void
    {
        $this->cachedAssignedRestaurantIds = null;
    }

    /**
     * Trả về URL màn hình đầu tiên mà tài khoản có quyền truy cập (dùng chuyển hướng gọn khi không có quyền Dashboard).
     */
    public function firstAccessibleUrl(): string
    {
        $candidates = [
            ['permission' => 'dashboard.view', 'url' => '/'],
            ['permission' => 'receipts.scan', 'url' => '/receipts/scan'],
            ['permission' => 'invoices.view', 'url' => '/invoices'],
            ['permission' => 'reports.view', 'url' => '/reports'],
            ['permission' => 'restaurants.view', 'url' => '/restaurants'],
            ['permission' => 'companies.view', 'url' => '/companies'],
            ['permission' => 'suppliers.view', 'url' => '/suppliers'],
            ['permission' => 'categories.manage', 'url' => '/categories'],
            ['permission' => 'products.manage', 'url' => '/products'],
            ['permission' => 'users.view', 'url' => '/users'],
            ['permission' => 'roles.manage', 'url' => '/roles'],
            ['permission' => 'activity_logs.view', 'url' => '/activity-logs'],
            ['permission' => 'help_guides.manage', 'url' => '/help-guides'],
            ['permission' => 'ai_keys.manage', 'url' => '/ai-keys'],
        ];

        foreach ($candidates as $candidate) {
            if ($this->hasPermission($candidate['permission'])) {
                return $candidate['url'];
            }
        }

        return '/';
    }

    /**
     * Kiểm tra người dùng có quyền truy cập dữ liệu của công ty có ID truyền vào hay không.
     */
    public function canAccessCompany(?int $companyId): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        return $this->company_id !== null
            && $companyId !== null
            && (int) $this->company_id === (int) $companyId;
    }

    /**
     * Kiểm tra người dùng có quyền truy cập vào một chi nhánh / nhà hàng cụ thể hay không
     * (áp dụng cả phạm vi công ty lẫn danh sách chi nhánh được gán).
     */
    public function canAccessRestaurant(Restaurant $restaurant): bool
    {
        if (! $this->canAccessCompany($restaurant->company_id !== null ? (int) $restaurant->company_id : null)) {
            return false;
        }

        $allowedIds = $this->allowedRestaurantIds();
        if ($allowedIds !== null) {
            return in_array((int) $restaurant->id, $allowedIds, true);
        }

        return true;
    }

    /**
     * Kiểm tra người dùng có quyền xem/sửa/xóa một hóa đơn cụ thể
     * (kiểm tra công ty, danh sách chi nhánh được gán và phạm vi `own_only`).
     */
    public function canAccessInvoice(Invoice $invoice): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        $invoice->loadMissing('restaurant:id,company_id');
        if ($invoice->restaurant === null || ! $this->canAccessRestaurant($invoice->restaurant)) {
            return false;
        }

        if ($this->onlyOwnRecords() && (int) $invoice->created_by !== (int) $this->id) {
            return false;
        }

        return true;
    }
}
