<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\UserRequest;
use App\Models\Company;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller quản lý tài khoản nhân viên công ty (chỉ tài khoản quản trị toàn hệ thống được truy cập;
 * ẩn hoàn toàn tài khoản quản trị tối cao và không cho phép tạo/sửa quyền qua HTTP).
 */
final class UserController extends Controller
{
    /**
     * Hiển thị danh sách tài khoản nhân viên công ty kèm công ty chủ quản và thông tin người tạo/cập nhật.
     */
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->isSuperadmin(), 403);

        $users = User::query()
            ->where('role', UserRole::User)
            ->with(['company:id,name', 'restaurant:id,company_id,name', 'creator:id,name', 'updater:id,name'])
            ->orderBy('name')
            ->get()
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'company_id' => $u->company_id,
                'company' => $u->company ? ['id' => $u->company->id, 'name' => $u->company->name] : null,
                'restaurant_id' => $u->restaurant_id,
                'restaurant' => $u->restaurant ? ['id' => $u->restaurant->id, 'name' => $u->restaurant->name] : null,
                'is_active' => $u->is_active,
                'creator' => $u->creator ? ['id' => $u->creator->id, 'name' => $u->creator->name] : null,
                'updater' => $u->updater ? ['id' => $u->updater->id, 'name' => $u->updater->name] : null,
                'created_at' => $u->created_at?->toDateTimeString(),
                'updated_at' => $u->updated_at?->toDateTimeString(),
            ]);

        return Inertia::render('Users/Index', [
            'users' => $users,
            'companies' => Company::query()->orderBy('name')->get(['id', 'name', 'code', 'is_active']),
            'restaurants' => Restaurant::query()->orderBy('name')->get(['id', 'company_id', 'name', 'is_active']),
        ]);
    }

    /**
     * Tạo mới một tài khoản nhân viên công ty (luôn gán cứng vai trò `user`).
     */
    public function store(UserRequest $request): RedirectResponse
    {
        $data = $request->validated();

        User::query()->create([
            'name' => trim((string) $data['name']),
            'email' => $data['email'],
            'role' => UserRole::User,
            'company_id' => (int) $data['company_id'],
            'restaurant_id' => isset($data['restaurant_id']) ? (int) $data['restaurant_id'] : null,
            'password' => $data['password'],
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);

        return back()->with('success', 'Đã tạo người dùng.');
    }

    /**
     * Cập nhật thông tin tài khoản nhân viên công ty (chặn chỉnh sửa tài khoản quản trị tối cao và không đổi cột `role`).
     */
    public function update(UserRequest $request, User $user): RedirectResponse
    {
        abort_if($user->isSuperadmin(), 403);

        $data = $request->validated();
        $newCompanyId = (int) $data['company_id'];
        $restaurantId = array_key_exists('restaurant_id', $data)
            ? ($data['restaurant_id'] !== null ? (int) $data['restaurant_id'] : null)
            : ($newCompanyId === (int) $user->company_id ? $user->restaurant_id : null);

        $payload = [
            'name' => trim((string) $data['name']),
            'email' => $data['email'],
            'company_id' => $newCompanyId,
            'restaurant_id' => $restaurantId,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $user->is_active,
        ];

        if (! empty($data['password'])) {
            $payload['password'] = $data['password'];
        }

        $user->update($payload);

        return back()->with('success', 'Đã cập nhật người dùng.');
    }

    /**
     * Xóa tài khoản nhân viên công ty (chặn xóa tài khoản quản trị tối cao và chặn tự xóa chính mình).
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()?->isSuperadmin(), 403);
        abort_if($user->isSuperadmin(), 403);

        if ($user->id === $request->user()?->id) {
            throw ValidationException::withMessages([
                'user' => 'Không thể tự xóa tài khoản đang đăng nhập.',
            ]);
        }

        $user->delete();

        return back()->with('success', 'Đã xóa người dùng.');
    }
}
