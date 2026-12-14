<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware kiểm tra quyền nghiệp vụ gắn trên route theo cú pháp `permission:code` hoặc `permission:code1|code2`.
 * - Tài khoản quản trị toàn hệ thống luôn được phép đi qua.
 * - Riêng trang chủ `/` nếu người dùng không có `dashboard.view` nhưng có quyền khác sẽ tự chuyển hướng tới màn hình phù hợp.
 */
class EnsureUserHasPermission
{
    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();
        if ($user === null) {
            abort(403, 'Bạn cần đăng nhập để thực hiện thao tác này.');
        }

        if ($user->isSuperadmin()) {
            return $next($request);
        }

        $required = array_values(array_filter(array_map('trim', explode('|', $permissions))));
        if ($required === [] || $user->hasAnyPermission($required)) {
            return $next($request);
        }

        if ($request->isMethod('GET') && $request->getPathInfo() === '/') {
            $fallbackUrl = $user->firstAccessibleUrl();
            if ($fallbackUrl !== '/') {
                return redirect($fallbackUrl);
            }
        }

        abort(403, 'Bạn không có quyền truy cập chức năng này.');
    }
}
