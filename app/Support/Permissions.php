<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Danh mục chuẩn và duy nhất (Single Source of Truth) gồm 21 mã quyền trong Receipt Hub
 * (14 quyền nghiệp vụ + 7 quyền phân hệ Quản trị hệ thống).
 * Không lưu bảng permissions rời trong DB để hệ thống gọn nhẹ, không sai lệch mã quyền khi deploy.
 */
final class Permissions
{
    /** Khóa nhóm quyền dành riêng cho phân hệ Quản trị hệ thống. */
    public const ADMIN_GROUP = 'administration';

    /**
     * Toàn bộ nhóm quyền theo từng phân hệ (dùng dựng ma trận checkbox trên `/roles`).
     *
     * @var array<string, array{label: string, description: string, items: array<string, string>}>
     */
    public const GROUPS = [
        'analytics' => [
            'label' => 'Tổng quan & Báo cáo',
            'description' => 'Xem KPI dòng tiền, biểu đồ xu hướng và báo cáo đa chiều.',
            'items' => [
                'dashboard.view' => 'Xem Tổng quan tài chính (Dashboard)',
                'reports.view' => 'Xem Báo cáo & thống kê đa chiều',
            ],
        ],
        'receipts_invoices' => [
            'label' => 'Quét & Quản lý Hóa đơn',
            'description' => 'Quy trình quét AI, tra cứu, đối soát trạng thái và xóa mềm chứng từ.',
            'items' => [
                'receipts.scan' => 'Quét, đối soát & lưu hóa đơn mới',
                'invoices.view' => 'Xem danh sách, chi tiết & ảnh gốc hóa đơn',
                'invoices.update' => 'Đổi trạng thái (Nháp/Xác nhận) & sửa ghi chú hóa đơn',
                'invoices.delete' => 'Xóa mềm hóa đơn (chuyển vào thùng rác)',
            ],
        ],
        'organization' => [
            'label' => 'Tổ chức (Công ty & Chi nhánh)',
            'description' => 'Quản lý thông tin công ty và các địa điểm nhà hàng / chi nhánh.',
            'items' => [
                'companies.view' => 'Xem thông tin công ty trực thuộc',
                'companies.update' => 'Cập nhật thông tin công ty trực thuộc',
                'restaurants.view' => 'Xem danh sách chi nhánh',
                'restaurants.manage' => 'Thêm, sửa, xóa chi nhánh',
            ],
        ],
        'catalog' => [
            'label' => 'Danh mục hàng hóa & Đối tác',
            'description' => 'Quản lý nhà cung cấp, nhóm hàng, sản phẩm chuẩn và tên viết tắt Alias.',
            'items' => [
                'suppliers.view' => 'Xem danh sách nhà cung cấp',
                'suppliers.manage' => 'Thêm, sửa, xóa nhà cung cấp',
                'categories.manage' => 'Quản lý nhóm hàng / món ăn (xem, thêm, sửa, xóa)',
                'products.manage' => 'Quản lý sản phẩm & Alias (xem, thêm, sửa, xóa)',
            ],
        ],
        self::ADMIN_GROUP => [
            'label' => 'Quản trị hệ thống',
            'description' => 'Phân quyền quản lý tài khoản, vai trò, API AI, nhật ký hoạt động và hướng dẫn sử dụng.',
            'items' => [
                'users.view' => 'Xem danh sách tài khoản người dùng',
                'users.manage' => 'Thêm, sửa, khóa & xóa tài khoản người dùng',
                'roles.manage' => 'Quản lý vai trò & ma trận phân quyền',
                'ai_keys.manage' => 'Quản lý API Key & mô hình AI',
                'activity_logs.view' => 'Xem nhật ký hoạt động hệ thống',
                'activity_logs.prune' => 'Dọn dẹp nhật ký hoạt động cũ',
                'help_guides.manage' => 'Cấu hình tài liệu hướng dẫn theo URL',
            ],
        ],
    ];

    /**
     * Danh sách phẳng toàn bộ 21 mã quyền hợp lệ (gồm cả nghiệp vụ và quản trị).
     *
     * @return list<string>
     */
    public static function allCodes(): array
    {
        $codes = [];
        foreach (self::GROUPS as $group) {
            foreach (array_keys($group['items']) as $code) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Danh sách 14 mã quyền nghiệp vụ chuẩn (không gồm nhóm Quản trị hệ thống).
     * Dùng cho vai trò mặc định "Quản lý công ty" và tài khoản cũ chưa gắn `role_id`.
     *
     * @return list<string>
     */
    public static function operationalCodes(): array
    {
        $codes = [];
        foreach (self::GROUPS as $key => $group) {
            if ($key === self::ADMIN_GROUP) {
                continue;
            }
            foreach (array_keys($group['items']) as $code) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Danh sách 7 mã quyền thuộc nhóm Quản trị hệ thống.
     *
     * @return list<string>
     */
    public static function adminCodes(): array
    {
        return array_keys(self::GROUPS[self::ADMIN_GROUP]['items']);
    }

    /**
     * Dữ liệu nhóm quyền đã định dạng sẵn để trả ra giao diện Vue `/roles`.
     *
     * @return list<array{key: string, label: string, description: string, is_admin: bool, items: list<array{code: string, label: string}>}>
     */
    public static function groupsForUi(): array
    {
        $result = [];
        foreach (self::GROUPS as $key => $group) {
            $items = [];
            foreach ($group['items'] as $code => $label) {
                $items[] = ['code' => $code, 'label' => $label];
            }
            $result[] = [
                'key' => $key,
                'label' => $group['label'],
                'description' => $group['description'],
                'is_admin' => $key === self::ADMIN_GROUP,
                'items' => $items,
            ];
        }

        return $result;
    }

    /**
     * Lọc và giữ lại các mã quyền hợp lệ, loại bỏ trùng lặp.
     *
     * @param  array<mixed>  $codes
     * @return list<string>
     */
    public static function sanitize(array $codes): array
    {
        $valid = array_flip(self::allCodes());
        $clean = [];
        foreach ($codes as $code) {
            if (is_string($code) && isset($valid[$code])) {
                $clean[$code] = true;
            }
        }

        return array_keys($clean);
    }

    /**
     * Mở rộng quyền ngụ ý (VD: có `restaurants.manage` -> `restaurants.view`, `users.manage` -> `users.view`).
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public static function expandImplied(array $codes): array
    {
        $set = array_flip(self::sanitize($codes));
        $implied = [
            'invoices.update' => 'invoices.view',
            'invoices.delete' => 'invoices.view',
            'companies.update' => 'companies.view',
            'restaurants.manage' => 'restaurants.view',
            'suppliers.manage' => 'suppliers.view',
            'users.manage' => 'users.view',
            'activity_logs.prune' => 'activity_logs.view',
        ];

        foreach ($implied as $strong => $base) {
            if (isset($set[$strong])) {
                $set[$base] = true;
            }
        }

        return array_keys($set);
    }
}
