<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Phạm vi dữ liệu (Row-level Data Scope) áp dụng cho từng vai trò trong phạm vi công ty trực thuộc.
 */
enum DataScope: string
{
    /** Xem và thao tác dữ liệu của toàn bộ chi nhánh thuộc công ty mình. */
    case AllCompany = 'all_company';

    /** Chỉ xem và thao tác dữ liệu của các chi nhánh được gán riêng cho tài khoản. */
    case AssignedBranches = 'assigned_branches';

    /** Chỉ xem hóa đơn do chính tài khoản mình tạo (trong các chi nhánh được gán). */
    case OwnOnly = 'own_only';

    /**
     * Trả về nhãn tiếng Việt ngắn gọn hiển thị trên giao diện.
     */
    public function label(): string
    {
        return match ($this) {
            self::AllCompany => 'Toàn công ty',
            self::AssignedBranches => 'Chi nhánh được gán',
            self::OwnOnly => 'Chỉ hóa đơn tự tạo',
        };
    }

    /**
     * Mô tả chi tiết quy tắc lọc dữ liệu để quản trị viên dễ chọn trên giao diện `/roles`.
     */
    public function description(): string
    {
        return match ($this) {
            self::AllCompany => 'Xem và thao tác dữ liệu trên tất cả các chi nhánh thuộc công ty.',
            self::AssignedBranches => 'Chỉ xem và thao tác dữ liệu của các chi nhánh được phân công.',
            self::OwnOnly => 'Chỉ xem hóa đơn do chính mình tạo trong các chi nhánh được phân công.',
        };
    }

    /**
     * Danh sách lựa chọn phục vụ form cấu hình vai trò.
     *
     * @return list<array{value: string, label: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $scope): array => [
                'value' => $scope->value,
                'label' => $scope->label(),
                'description' => $scope->description(),
            ],
            self::cases(),
        );
    }
}
