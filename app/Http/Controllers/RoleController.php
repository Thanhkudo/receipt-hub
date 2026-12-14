<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DataScope;
use App\Http\Requests\RoleRequest;
use App\Models\Role;
use App\Services\ActivityLogger;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller quản lý Vai trò & Phân quyền RBAC (`/roles`), kiểm soát theo quyền `roles.manage`
 * kèm lớp bảo vệ chống leo thang quyền (không thể cấp hoặc sửa quyền vượt quá phạm vi mình sở hữu).
 */
final class RoleController extends Controller
{
    /**
     * Hiển thị danh sách vai trò, ma trận 21 quyền (5 nhóm) và 3 tùy chọn phạm vi dữ liệu.
     */
    public function index(Request $request): Response
    {
        $this->ensureCanManageRoles($request);
        $actor = $request->user();

        $roles = Role::query()
            ->with(['creator:id,name', 'updater:id,name'])
            ->withCount('users')
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get()
            ->map(function (Role $role) use ($actor): array {
                $payload = $role->toArray();
                $rawPerms = Permissions::expandImplied(is_array($role->permissions) ? $role->permissions : []);
                $payload['can_manage'] = $actor?->canGrantPermissions($rawPerms) ?? false;

                return $payload;
            });

        return Inertia::render('Roles/Index', [
            'roles' => $roles,
            'permissionGroups' => Permissions::groupsForUi(),
            'allPermissionCodes' => Permissions::allCodes(),
            'grantablePermissions' => $actor?->effectivePermissions() ?? [],
            'dataScopes' => DataScope::options(),
            'presetRoles' => Role::presetDefinitions(),
        ]);
    }

    /**
     * Tạo mới một vai trò phân quyền tùy chỉnh (tự động mở rộng quyền ngụ ý và chống leo thang quyền).
     */
    public function store(RoleRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $data['permissions'] = Permissions::expandImplied($data['permissions'] ?? []);
        $this->ensureGrantable($request, $data['permissions']);
        $data['is_system'] = false;
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        Role::query()->create($data);

        return back()->with('success', 'Đã tạo vai trò phân quyền mới.');
    }

    /**
     * Cập nhật thông tin, phạm vi dữ liệu và ma trận quyền của vai trò (giữ ổn định slug với vai trò mặc định).
     */
    public function update(RoleRequest $request, Role $role): RedirectResponse
    {
        $this->ensureCanTouchRole($request, $role);

        $data = $request->validated();
        $data['permissions'] = Permissions::expandImplied($data['permissions'] ?? []);
        $this->ensureGrantable($request, $data['permissions']);
        if ($role->is_system) {
            $data['slug'] = $role->slug;
        }

        $role->update($data);

        return back()->with('success', 'Đã cập nhật vai trò phân quyền.');
    }

    /**
     * Nhân bản nhanh một vai trò có sẵn thành bản sao tùy chỉnh để chỉnh sửa lại quyền.
     */
    public function duplicate(Request $request, Role $role): RedirectResponse
    {
        $this->ensureCanManageRoles($request);
        $this->ensureCanTouchRole($request, $role);

        $baseSlug = preg_replace('/-copy(?:-\d+)?$/', '', $role->slug) ?: $role->slug;
        $slug = "{$baseSlug}-copy";
        $suffix = 2;
        while (Role::query()->where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-copy-{$suffix}";
            $suffix++;
        }

        $copyName = $suffix === 2
            ? "{$role->name} (Bản sao)"
            : "{$role->name} (Bản sao {$suffix})";

        $clone = Role::query()->create([
            'name' => mb_substr($copyName, 0, 120),
            'slug' => mb_substr($slug, 0, 80),
            'description' => $role->description,
            'permissions' => Permissions::expandImplied(is_array($role->permissions) ? $role->permissions : []),
            'data_scope' => $role->data_scope instanceof DataScope ? $role->data_scope->value : (string) $role->data_scope,
            'is_system' => false,
            'is_active' => true,
        ]);

        ActivityLogger::log(
            module: 'role',
            action: 'duplicated',
            description: "Nhân bản vai trò {$role->name} thành {$clone->name}",
            subject: $clone,
            properties: ['source_role_id' => $role->id, 'source_role_name' => $role->name],
            subjectLabel: $clone->name,
        );

        return back()->with('success', "Đã nhân bản vai trò thành \"{$clone->name}\".");
    }

    /**
     * Bật hoặc tạm dừng hiệu lực của một vai trò (tài khoản đang gắn vai trò tắt sẽ mất quyền ngay lập tức).
     */
    public function toggle(Request $request, Role $role): RedirectResponse
    {
        $this->ensureCanManageRoles($request);
        $this->ensureCanTouchRole($request, $role);

        $role->update(['is_active' => ! $role->is_active]);

        return back()->with('success', $role->is_active ? 'Đã kích hoạt vai trò.' : 'Đã tạm dừng vai trò.');
    }

    /**
     * Xóa vai trò tùy chỉnh nếu không phải vai trò mặc định và không có tài khoản nào đang sử dụng.
     */
    public function destroy(Request $request, Role $role): RedirectResponse
    {
        $this->ensureCanManageRoles($request);
        $this->ensureCanTouchRole($request, $role);

        if ($role->is_system) {
            throw ValidationException::withMessages(['role' => 'Không thể xóa vai trò mặc định của hệ thống.']);
        }

        if ($role->users()->exists()) {
            throw ValidationException::withMessages(['role' => 'Vai trò đang có tài khoản sử dụng; hãy chuyển người dùng sang vai trò khác trước khi xóa.']);
        }

        $role->delete();

        return back()->with('success', 'Đã xóa vai trò phân quyền.');
    }

    /**
     * Đảm bảo tài khoản có quyền `roles.manage`.
     */
    private function ensureCanManageRoles(Request $request): void
    {
        abort_unless($request->user()?->hasPermission('roles.manage'), 403);
    }

    /**
     * Chống leo thang quyền: chặn thao tác lên vai trò hiện có nếu vai trò đó chứa quyền người thao tác chưa có.
     */
    private function ensureCanTouchRole(Request $request, Role $role): void
    {
        $rawPerms = Permissions::expandImplied(is_array($role->permissions) ? $role->permissions : []);
        abort_unless($request->user()?->canGrantPermissions($rawPerms), 403);
    }

    /**
     * Chống leo thang quyền: báo lỗi nếu tập quyền gửi lên chứa quyền người thao tác không sở hữu.
     *
     * @param  list<string>  $permissions
     */
    private function ensureGrantable(Request $request, array $permissions): void
    {
        if (! ($request->user()?->canGrantPermissions($permissions) ?? false)) {
            throw ValidationException::withMessages([
                'permissions' => 'Bạn không thể cấp quyền vượt quá phạm vi quyền mà tài khoản của mình đang có.',
            ]);
        }
    }
}
