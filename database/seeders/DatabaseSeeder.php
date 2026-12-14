<?php
declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeder chính của ứng dụng: khởi tạo dữ liệu tổ chức mẫu và tài khoản quản trị mặc định.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Chạy toàn bộ các seeder con theo thứ tự chuẩn.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            DemoOrganizationSeeder::class,
            SuperadminSeeder::class,
            HelpGuideSeeder::class,
        ]);
    }
}
