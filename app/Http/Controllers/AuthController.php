<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Company;
use App\Models\User;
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
            throw ValidationException::withMessages([
                'email' => 'Email hoặc mật khẩu không đúng.',
            ]);
        }

        // 2. Chặn đăng nhập nếu tài khoản đang ở trạng thái bị khóa (`is_active = false`)
        /** @var User $user */
        $user = $request->user();
        if (! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => 'Tài khoản này đang bị khóa. Vui lòng liên hệ quản trị viên.',
            ]);
        }

        // 3. Làm mới session ID chống session fixation và điều hướng về trang đích
        $request->session()->regenerate();

        return redirect()->intended(route('home'))->with('success', 'Đăng nhập thành công.');
    }

    /**
     * Hiển thị trang đăng ký tài khoản kèm danh sách các công ty đang hoạt động.
     */
    public function showRegister(): Response
    {
        return Inertia::render('Auth/Register', [
            'companies' => Company::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'code']),
        ]);
    }

    /**
     * Tạo tài khoản người dùng mới (luôn gán quyền user), hỗ trợ tạo mới công ty cùng lúc trong transaction và tự động đăng nhập.
     */
    public function register(RegisterRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $user = DB::transaction(function () use ($data): User {
            $createdCompany = null;

            // 1. Tạo công ty mới (chế độ `new`) hoặc lấy ID công ty có sẵn (chế độ `existing`)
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
            } else {
                $companyId = (int) $data['company_id'];
            }

            // 2. Tạo tài khoản người dùng mới (luôn gán cứng quyền `user`, không cho tự nâng quyền)
            $user = User::query()->create([
                'company_id' => $companyId,
                'name' => trim((string) $data['name']),
                'email' => $data['email'],
                'role' => UserRole::User,
                'password' => $data['password'],
                'is_active' => true,
            ]);

            // 3. Tự ghi nhận audit `created_by` / `updated_by` cho chính user và công ty vừa tạo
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

            return $user;
        });

        // 4. Tự động đăng nhập ngay sau khi đăng ký thành công
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('home')->with('success', 'Đăng ký tài khoản thành công.');
    }

    /**
     * Đăng xuất, hủy toàn bộ session hiện tại và làm mới CSRF token.
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'Đã đăng xuất.');
    }
}
