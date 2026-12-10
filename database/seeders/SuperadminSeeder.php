<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Seeder khởi tạo tài khoản quản trị toàn hệ thống mặc định (`admin@receipt-hub.test`).
 */
class SuperadminSeeder extends Seeder
{
    /**
     * Tạo tài khoản quản trị mặc định nếu chưa tồn tại và đồng bộ tên hiển thị mặc định.
     */
    public function run(): void
    {
        $admin = User::query()->firstOrCreate(
            ['email' => 'admin@receipt-hub.test'],
            [
                'name' => 'Quản trị hệ thống',
                'role' => UserRole::Superadmin,
                'company_id' => null,
                'password' => Hash::make('password'),
                'is_active' => true,
                'email_verified_at' => now(),
            ],
        );

        if ($admin->name === 'Superadmin') {
            $admin->forceFill(['name' => 'Quản trị hệ thống'])->saveQuietly();
        }
    }
}
