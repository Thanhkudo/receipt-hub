<?php
declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái của hóa đơn: Nháp (chưa tính vào báo cáo) hoặc Đã xác nhận (tính vào báo cáo).
 */
enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
}
