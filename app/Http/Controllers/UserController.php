<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DataScope;
use App\Enums\UserRole;
use App\Http\Requests\UserRequest;
use App\Models\Company;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller quản lý tài khoản nhân viên công ty (`/users`), kiểm soát theo quyền `users.view` / `users.manage`:
 * tự động khóa phạm vi theo công ty đối với quản trị viên được ủy quyền, ẩn hoàn toàn tài khoản quản trị tối cao
 * và chống leo thang quyền khi gán vai trò.
 */
final class UserController extends Controller
{
    /**
     * Hiển thị danh sách tài khoản nhân viên thuộc phạm vi công ty được phép, kèm vai trò và chi nhánh phân công.
     */
    public function index(Request $request): Response
    {
        $actor = $request->user();
        abort_unless($actor?->hasPermission('users.view'), 403);

        $scopedCompanyId = $actor->effectiveCompanyId();
        $canManageAny = $actor->hasPermission('users.manage');

        $users = User::query()
            ->where('role', UserRole::User)
            ->when($scopedCompanyId !== null, fn ($q) => $q->where('company_id', $scopedCompanyId))
            ->with([
                'company:id,name',
                'restaurant:id,company_id,name',
                'assignedRole:id,name,slug,data_scope,permissions,is_active',
                'assignedRestaurants:id,company_id,name',
                'creator:id,name',
                'updater:id,name',
            ])
            ->orderBy('name')
            ->get()
            ->map(function (User $u) use ($actor, $canManageAny): array {
                $roleScope = $u->assignedRole?->data_scope instanceof DataScope
                    ? $u->assignedRole->data_scope
                    : DataScope::tryFrom((string) ($u->assignedRole?->data_scope ?? ''));

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'company_id' => $u->company_id,
                    'company' => $u->company ? ['id' => $u->company->id, 'name' => $u->company->name] : null,
                    'restaurant_id' => $u->restaurant_id,
                    'restaurant' => $u->restaurant ? ['id' => $u->restaurant->id, 'name' => $u->restaurant->name] : null,
                    'role_id' => $u->role_id,
                    'assigned_role' => $u->assignedRole ? [
                        'id' => $u->assignedRole->id,
                        'name' => $u->assignedRole->name,
                        'slug' => $u->assignedRole->slug,
                        'data_scope' => $roleScope?->value ?? DataScope::AllCompany->value,
                        'data_scope_label' => $roleScope?->label() ?? DataScope::AllCompany->label(),
                        'is_active' => (bool) $u->assignedRole->is_active,
                    ] : null,
                    'restaurant_ids' => $u->assignedRestaurants->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all(),
                    'assigned_restaurants' => $u->assignedRestaurants->map(static fn (Restaurant $r): array => [
                        'id' => $r->id,
                        'name' => $r->name,
                    ])->values()->all(),
                    'is_active' => $u->is_active,
                    'can_manage' => $canManageAny && $actor->canGrantPermissions($u->effectivePermissions()),
                    'creator' => $u->creator ? ['id' => $u->creator->id, 'name' => $u->creator->name] : null,
                    'updater' => $u->updater ? ['id' => $u->updater->id, 'name' => $u->updater->name] : null,
                    'created_at' => $u->created_at?->toDateTimeString(),
                    'updated_at' => $u->updated_at?->toDateTimeString(),
                ];
            });

        $roles = Role::query()
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'data_scope', 'permissions', 'is_active'])
            ->map(function (Role $role) use ($actor): array {
                $scope = $role->data_scope instanceof DataScope
                    ? $role->data_scope
                    : (DataScope::tryFrom((string) $role->data_scope) ?? DataScope::AllCompany);
                $rawPerms = Permissions::expandImplied(is_array($role->permissions) ? $role->permissions : []);

                return [
                    'id' => $role->id,
                    'name' => $role->name,
                    'slug' => $role->slug,
                    'data_scope' => $scope->value,
                    'data_scope_label' => $scope->label(),
                    'data_scope_description' => $scope->description(),
                    'is_active' => (bool) $role->is_active,
                    'assignable' => $actor->canGrantPermissions($rawPerms),
                ];
            });

        return Inertia::render('Users/Index', [
            'users' => $users,
            'companies' => Company::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('id', $scopedCompanyId))
                ->orderBy('name')->get(['id', 'name', 'code', 'is_active']),
            'restaurants' => Restaurant::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('company_id', $scopedCompanyId))
                ->orderBy('name')->get(['id', 'company_id', 'name', 'is_active']),
            'roles' => $roles,
        ]);
    }

    /**
     * Tạo mới một tài khoản nhân viên công ty (luôn gán cứng cột `role` = `user`, kèm `role_id` và `user_restaurants`).
     */
    public function store(UserRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $companyId = (int) $data['company_id'];
        $roleId = isset($data['role_id']) ? (int) $data['role_id'] : null;
        $restaurantId = isset($data['restaurant_id']) ? (int) $data['restaurant_id'] : null;

        abort_unless($request->user()?->canAccessCompany($companyId), 403);
        $this->ensureAssignableRole($request->user(), $roleId);

        $user = User::query()->create([
            'name' => trim((string) $data['name']),
            'email' => $data['email'],
            'role' => UserRole::User,
            'role_id' => $roleId,
            'company_id' => $companyId,
            'restaurant_id' => $restaurantId,
            'password' => $data['password'],
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);

        $branchIds = array_map(static fn (mixed $id): int => (int) $id, $data['restaurant_ids'] ?? []);
        if ($restaurantId !== null) {
            $branchIds[] = $restaurantId;
        }
        $user->assignedRestaurants()->sync(array_values(array_unique($branchIds)));
        $user->forgetAllowedRestaurantCache();

        return back()->with('success', 'Đã tạo người dùng.');
    }

    /**
     * Cập nhật thông tin tài khoản nhân viên công ty (chặn chỉnh sửa tài khoản quản trị tối cao, chéo công ty và leo thang quyền).
     */
    public function update(UserRequest $request, User $user): RedirectResponse
    {
        abort_if($user->isSuperadmin(), 403);

        $data = $request->validated();
        $oldCompanyId = (int) ($user->company_id ?? 0);
        $newCompanyId = (int) $data['company_id'];
        $roleId = array_key_exists('role_id', $data)
            ? ($data['role_id'] !== null ? (int) $data['role_id'] : null)
            : $user->role_id;

        abort_unless(
            $request->user()?->canAccessCompany($user->company_id) && $request->user()?->canAccessCompany($newCompanyId),
            403,
        );
        $this->ensureAssignableRole($request->user(), $roleId);

        $restaurantId = array_key_exists('restaurant_id', $data)
            ? ($data['restaurant_id'] !== null ? (int) $data['restaurant_id'] : null)
            : ($newCompanyId === $oldCompanyId ? $user->restaurant_id : null);

        $payload = [
            'name' => trim((string) $data['name']),
            'email' => $data['email'],
            'company_id' => $newCompanyId,
            'restaurant_id' => $restaurantId,
            'role_id' => $roleId,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $user->is_active,
        ];

        if (! empty($data['password'])) {
            $payload['password'] = $data['password'];
        }

        $user->update($payload);

        // Đồng bộ danh sách chi nhánh được phân công (xóa sạch chi nhánh công ty cũ nếu đổi công ty)
        if (array_key_exists('restaurant_ids', $data)) {
            $branchIds = array_map(static fn (mixed $id): int => (int) $id, $data['restaurant_ids']);
            if ($restaurantId !== null) {
                $branchIds[] = $restaurantId;
            }
            $user->assignedRestaurants()->sync(array_values(array_unique($branchIds)));
        } elseif ($newCompanyId !== $oldCompanyId) {
            $user->assignedRestaurants()->sync($restaurantId !== null ? [$restaurantId] : []);
        } elseif ($restaurantId !== null) {
            $user->assignedRestaurants()->syncWithoutDetaching([$restaurantId]);
        }
        $user->forgetAllowedRestaurantCache();

        return back()->with('success', 'Đã cập nhật người dùng.');
    }

    /**
     * Xóa tài khoản nhân viên công ty (chặn xóa quản trị tối cao, tự xóa chính mình, chéo công ty hoặc vượt quyền).
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor?->hasPermission('users.manage'), 403);
        abort_if($user->isSuperadmin(), 403);
        abort_unless($actor->canAccessCompany($user->company_id), 403);
        abort_unless($actor->canGrantPermissions($user->effectivePermissions()), 403);

        if ($user->id === $actor->id) {
            throw ValidationException::withMessages([
                'user' => 'Không thể tự xóa tài khoản đang đăng nhập.',
            ]);
        }

        $user->delete();

        return back()->with('success', 'Đã xóa người dùng.');
    }

    /**
     * Chống leo thang quyền: không cho phép quản trị viên được ủy quyền gán vai trò chứa quyền mình không sở hữu.
     */
    private function ensureAssignableRole(?User $actor, ?int $roleId): void
    {
        if ($actor === null || $actor->isSuperadmin()) {
            return;
        }

        if ($roleId === null) {
            if (! $actor->canGrantPermissions(Permissions::operationalCodes())) {
                throw ValidationException::withMessages([
                    'role_id' => 'Vui lòng chọn một vai trò cụ thể nằm trong phạm vi quyền bạn được phép cấp.',
                ]);
            }

            return;
        }

        $role = Role::query()->find($roleId);
        $targetPerms = $role !== null
            ? Permissions::expandImplied(is_array($role->permissions) ? $role->permissions : [])
            : [];

        if (! $actor->canGrantPermissions($targetPerms)) {
            throw ValidationException::withMessages([
                'role_id' => 'Bạn không thể gán vai trò có quyền vượt quá phạm vi tài khoản của mình.',
            ]);
        }
    }
}
