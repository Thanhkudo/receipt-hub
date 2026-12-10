<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware kiểm tra tài khoản đang đăng nhập vẫn ở trạng thái hoạt động (`is_active = true`);
 * nếu tài khoản vừa bị khóa sẽ lập tức đăng xuất, hủy session và chuyển về trang đăng nhập.
 */
class EnsureUserIsActive
{
    /**
     * Chặn truy cập và thu hồi phiên nếu tài khoản đã bị vô hiệu hóa.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')
                ->withErrors(['email' => 'Tài khoản này đang bị khóa. Vui lòng liên hệ quản trị viên.']);
        }

        return $next($request);
    }
}
