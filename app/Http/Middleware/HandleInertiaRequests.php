<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\HelpGuide;
use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Middleware Inertia chia sẻ dữ liệu dùng chung (tên ứng dụng, thông tin tài khoản đăng nhập,
 * flash messages và hướng dẫn sử dụng khớp URL hiện tại) tới mọi trang Vue.
 */
class HandleInertiaRequests extends Middleware
{
    /** Blade view gốc dùng để mount ứng dụng Inertia. */
    protected $rootView = 'app';

    /**
     * Trả về mảng props dùng chung cho mọi phản hồi Inertia (ẩn các chi tiết vai trò nội bộ ra bên ngoài).
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $user?->loadMissing(['company:id,name', 'restaurant:id,company_id,name']);

        return array_merge(parent::share($request), [
            'appName' => config('app.name'),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'has_global_access' => $user->isSuperadmin(),
                    'company_id' => $user->company_id,
                    'company_name' => $user->company?->name,
                    'restaurant_id' => $user->restaurant_id,
                    'restaurant_name' => $user->restaurant?->name,
                ] : null,
            ],
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ],
            'currentHelpGuide' => fn () => (
                $user !== null
                || in_array(HelpGuide::normalizeUrlPattern($request->getPathInfo()), HelpGuide::PUBLIC_GUIDE_PATHS, true)
            ) ? HelpGuide::findForPath($request->getPathInfo()) : null,
        ]);
    }
}
