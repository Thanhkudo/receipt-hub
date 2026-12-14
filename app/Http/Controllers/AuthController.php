<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Company;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityLogger;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller xử lý xác thực người dùng: đăng nhập, đăng ký (chọn công ty có sẵn hoặc tạo mới) và đăng xuất.
 */
final class AuthController extends Controller
{
    /**
     * Hiển thị trang đăng nhập.
     */
    public function showLogin(): Response
    {
        return Inertia::render('Auth/Login');
    }

    /**
     * Xác thực email/mật khẩu, kiểm tra trạng thái kích hoạt tài khoản và tái tạo session đăng nhập.
     */
    public function login(LoginRequest $request): RedirectResponse
    {
        // 1. Đối chiếu email và mật khẩu qua Laravel Auth
        $credentials = [
            'email' => $request->validated('email'),
            'password' => $request->validated('password'),
        ];

        $remember = (bool) $request->validated('remember', false);

        if (! Auth::attempt($credentials, $remember)) {
            ActivityLogger::log(
                module: 'auth',
                action: 'login_failed',
                description: "Đăng nhập thất bại: {$credentials['email']}",
                properties: ['reason' => 'invalid_credentials'],
                level: 'warning',
                actorEmailOverride: (string) $credentials['email'],
            );

            throw ValidationException::withMessages([
                'email' => 'Email hoặc mật khẩu không đúng.',
            ]);
        }

        // 2. Chặn đăng nhập nếu tài khoản đang ở trạng thái bị khóa (`is_active = false`)
        /** @var User $user */
        $user = $request->user();
        if (! $user->is_active) {
            ActivityLogger::log(
                module: 'auth',
                action: 'login_failed',
                description: "Chặn đăng nhập tài khoản bị khóa: {$user->email}",
                subject: $user,
                properties: ['reason' => 'account_inactive'],
                level: 'warning',
                actor: $user,
                subjectLabel: $user->email,
            );

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => 'Tài khoản này đang bị khóa. Vui lòng liên hệ quản trị viên.',
            ]);
        }

        // 3. Làm mới session ID chống session fixation, ghi nhận đăng nhập và điều hướng về trang đích
        $request->session()->regenerate();

        ActivityLogger::log(
            module: 'auth',
            action: 'login',
            description: "Đăng nhập hệ thống: {$user->name}",
            subject: $user,
            properties: ['remember' => $remember],
            actor: $user,
            subjectLabel: $user->email,
        );

        return redirect()->intended($user->firstAccessibleUrl())->with('success', 'Đăng nhập thành công.');
    }

    /**
     * Hiển thị trang đăng ký tài khoản kèm danh sách các công ty và chi nhánh đang hoạt động.
     */
    public function showRegister(): Response
    {
        return Inertia::render('Auth/Register', [
            'companies' => Company::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'code']),
            'restaurants' => Restaurant::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'company_id', 'name', 'address']),
        ]);
    }

    /**
     * Tạo tài khoản người dùng mới (luôn gán quyền user), hỗ trợ gắn chi nhánh mặc định hoặc tạo mới công ty + chi nhánh trong transaction.
     */
    public function register(RegisterRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $user = DB::transaction(function () use ($data): User {
            $createdCompany = null;
            $createdRestaurant = null;
            $restaurantId = null;

            // 1. Tạo công ty mới (chế độ `new`) hoặc lấy ID công ty + chi nhánh có sẵn (chế độ `existing`)
            if ($data['company_mode'] === 'new') {
                $createdCompany = Company::query()->create([
                    'name' => trim((string) $data['company_name']),
                    'code' => $data['company_code'] ?? null,
                    'tax_code' => isset($data['company_tax_code']) && trim((string) $data['company_tax_code']) !== ''
                        ? trim((string) $data['company_tax_code'])
                        : null,
                    'is_active' => true,
                ]);
                $companyId = $createdCompany->id;

                if (! empty($data['restaurant_name'])) {
                    $createdRestaurant = Restaurant::query()->create([
                        'company_id' => $companyId,
                        'name' => trim((string) $data['restaurant_name']),
                        'address' => trim((string) ($data['restaurant_address'] ?? '')),
                        'is_active' => true,
                    ]);
                    $restaurantId = $createdRestaurant->id;
                }
            } else {
                $companyId = (int) $data['company_id'];
                $restaurantId = isset($data['restaurant_id']) ? (int) $data['restaurant_id'] : null;
            }

            // 2. Tạo tài khoản người dùng mới (luôn gán cứng quyền `user`, gán vai trò mặc định phù hợp & chi nhánh mặc định)
            $defaultRoleId = $data['company_mode'] === 'new'
                ? Role::idBySlug(RoleSeeder::SLUG_COMPANY_MANAGER)
                : Role::idBySlug(RoleSeeder::SLUG_RECEIPT_STAFF);

            $user = User::query()->create([
                'company_id' => $companyId,
                'restaurant_id' => $restaurantId,
                'name' => trim((string) $data['name']),
                'email' => $data['email'],
                'role' => UserRole::User,
                'role_id' => $defaultRoleId,
                'password' => $data['password'],
                'is_active' => true,
            ]);

            if ($restaurantId !== null) {
                $user->assignedRestaurants()->sync([$restaurantId]);
            }

            // 3. Tự ghi nhận audit `created_by` / `updated_by` cho user, công ty và chi nhánh vừa tạo
            $user->forceFill([
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ])->saveQuietly();

            if ($createdCompany !== null) {
                $createdCompany->forceFill([
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                ])->saveQuietly();
            }

            if ($createdRestaurant !== null) {
                $createdRestaurant->forceFill([
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                ])->saveQuietly();
            }

            return $user;
        });

        // 4. Tự động đăng nhập ngay sau khi đăng ký thành công và ghi nhận nhật ký đăng ký
        Auth::login($user);
        $request->session()->regenerate();

        ActivityLogger::log(
            module: 'auth',
            action: 'register',
            description: "Đăng ký tài khoản mới: {$user->name}",
            subject: $user,
            properties: array_filter([
                'company_mode' => $data['company_mode'],
                'company_id' => $user->company_id,
                'restaurant_id' => $user->restaurant_id,
            ], static fn (mixed $v): bool => $v !== null),
            actor: $user,
            companyId: $user->company_id,
            subjectLabel: $user->email,
        );

        return redirect($user->firstAccessibleUrl())->with('success', 'Đăng ký tài khoản thành công.');
    }

    /**
     * Đăng xuất, hủy toàn bộ session hiện tại và làm mới CSRF token.
     */
    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user instanceof User) {
            ActivityLogger::log(
                module: 'auth',
                action: 'logout',
                description: "Đăng xuất hệ thống: {$user->name}",
                subject: $user,
                actor: $user,
                subjectLabel: $user->email,
            );
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'Đã đăng xuất.');
    }
}
