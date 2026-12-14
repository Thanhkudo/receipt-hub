<?php
declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Seeder khởi tạo công ty mẫu, 3 chi nhánh nhà hàng mẫu (Berlin, Hamburg)
 * và tài khoản nhân viên dùng thử (`demo@receipt-hub.test`) để thử nghiệm nhanh.
 */
class DemoOrganizationSeeder extends Seeder
{
    /**
     * Tạo hoặc cập nhật công ty DEMO-CHAIN, 3 chi nhánh trực thuộc và tài khoản nhân viên mẫu (an toàn khi chạy lặp lại).
     */
    public function run(): void
    {
        $company = Company::query()->updateOrCreate(
            ['code' => 'DEMO-CHAIN'],
            ['name' => 'Chuỗi nhà hàng mẫu', 'address' => 'Berlin, Đức', 'is_active' => true],
        );

        $firstBranch = null;
        foreach ([
            ['code' => 'BER-MITTE', 'name' => 'Berlin Mitte', 'address' => 'Alexanderplatz 1, 10178 Berlin, Đức'],
            ['code' => 'BER-KREUZBERG', 'name' => 'Berlin Kreuzberg', 'address' => 'Oranienstraße 10, 10997 Berlin, Đức'],
            ['code' => 'HAM-ALTSTADT', 'name' => 'Hamburg Altstadt', 'address' => 'Mönckebergstraße 7, 20095 Hamburg, Đức'],
        ] as $branch) {
            $restaurant = Restaurant::query()->updateOrCreate(
                ['code' => $branch['code']],
                ['company_id' => $company->id, 'name' => $branch['name'], 'address' => $branch['address'], 'is_active' => true],
            );
            $firstBranch ??= $restaurant;
        }

        $companyManagerRoleId = Role::idBySlug(RoleSeeder::SLUG_COMPANY_MANAGER);

        $demoUser = User::query()->firstOrCreate(
            ['email' => 'demo@receipt-hub.test'],
            [
                'name' => 'Nhân viên mẫu',
                'role' => UserRole::User,
                'role_id' => $companyManagerRoleId,
                'company_id' => $company->id,
                'restaurant_id' => $firstBranch?->id,
                'password' => Hash::make('password'),
                'is_active' => true,
                'email_verified_at' => now(),
            ],
        );

        $demoUpdates = [];
        if ($demoUser->restaurant_id === null && $firstBranch !== null) {
            $demoUpdates['restaurant_id'] = $firstBranch->id;
        }
        if ($demoUser->role_id === null && $companyManagerRoleId !== null) {
            $demoUpdates['role_id'] = $companyManagerRoleId;
        }
        if ($demoUpdates !== []) {
            $demoUser->forceFill($demoUpdates)->saveQuietly();
        }
    }
}
