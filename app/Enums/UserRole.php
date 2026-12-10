<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Vai trò phân quyền người dùng trong hệ thống (quản trị toàn hệ thống hoặc nhân viên theo công ty).
 */
enum UserRole: string
{
    case Superadmin = 'superadmin';
    case User = 'user';

    /**
     * Trả về tên hiển thị tiếng Việt tương ứng với từng vai trò.
     */
    public function label(): string
    {
        return match ($this) {
            self::Superadmin => 'Superadmin',
            self::User => 'Nhân viên công ty',
        };
    }
}
