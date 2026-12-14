<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\DataScope;
use App\Models\Role;
use App\Support\Permissions;
use Illuminate\Database\Seeder;

/**
 * Seeder khởi tạo 4 vai trò phân quyền mẫu dùng ngay cho chuỗi nhà hàng / đa công ty:
 * Quản lý công ty, Quản lý chi nhánh, Nhân viên nhập bill và Kế toán đối soát.
 */
class RoleSeeder extends Seeder
{
    public const SLUG_COMPANY_MANAGER = 'company-manager';

    public const SLUG_BRANCH_MANAGER = 'branch-manager';

    public const SLUG_RECEIPT_STAFF = 'receipt-staff';

    public const SLUG_ACCOUNTANT = 'accountant';

    /**
     * Khởi tạo 4 vai trò mẫu nếu chưa tồn tại (an toàn khi chạy lặp lại, không ghi đè vai trò quản trị viên đã tùy chỉnh).
     */
    public function run(): void
    {
        foreach (self::definitions() as $def) {
            Role::query()->firstOrCreate(
                ['slug' => $def['slug']],
                [
                    'name' => $def['name'],
                    'description' => $def['description'],
                    'permissions' => $def['permissions'],
                    'data_scope' => $def['data_scope'],
                    'is_system' => true,
                    'is_active' => true,
                ],
            );
        }

        Role::clearCache();
    }

    /**
     * Bộ định nghĩa 4 vai trò phân quyền chuẩn.
     *
     * @return list<array{slug: string, name: string, description: string, data_scope: DataScope, permissions: list<string>}>
     */
    public static function definitions(): array
    {
        return [
            [
                'slug' => self::SLUG_COMPANY_MANAGER,
                'name' => 'Quản lý công ty',
                'description' => 'Toàn quyền nghiệp vụ trong phạm vi công ty: xem mọi chi nhánh, báo cáo, hóa đơn và quản lý danh mục.',
                'data_scope' => DataScope::AllCompany,
                'permissions' => Permissions::operationalCodes(),
            ],
            [
                'slug' => self::SLUG_BRANCH_MANAGER,
                'name' => 'Quản lý chi nhánh',
                'description' => 'Quét bill, đối soát/xóa hóa đơn, xem báo cáo và quản lý danh mục hàng hóa trong các chi nhánh được phân công.',
                'data_scope' => DataScope::AssignedBranches,
                'permissions' => [
                    'dashboard.view',
                    'reports.view',
                    'receipts.scan',
                    'invoices.view',
                    'invoices.update',
                    'invoices.delete',
                    'companies.view',
                    'restaurants.view',
                    'suppliers.view',
                    'suppliers.manage',
                    'categories.manage',
                    'products.manage',
                ],
            ],
            [
                'slug' => self::SLUG_RECEIPT_STAFF,
                'name' => 'Nhân viên nhập bill',
                'description' => 'Quét và xem hóa đơn do mình phụ trách tại chi nhánh được gán; ẩn báo cáo tổng hợp và không được xóa hóa đơn.',
                'data_scope' => DataScope::AssignedBranches,
                'permissions' => [
                    'dashboard.view',
                    'receipts.scan',
                    'invoices.view',
                    'restaurants.view',
                ],
            ],
            [
                'slug' => self::SLUG_ACCOUNTANT,
                'name' => 'Kế toán đối soát',
                'description' => 'Xem Dashboard, Báo cáo đa chiều, tra cứu hóa đơn và cập nhật trạng thái/ghi chú đối soát trên toàn công ty.',
                'data_scope' => DataScope::AllCompany,
                'permissions' => [
                    'dashboard.view',
                    'reports.view',
                    'invoices.view',
                    'invoices.update',
                    'companies.view',
                    'restaurants.view',
                    'suppliers.view',
                    'products.manage',
                ],
            ],
        ];
    }
}
