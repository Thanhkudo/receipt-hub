<?php
declare(strict_types=1);

namespace App\Enums;

/**
 * Phân loại hướng chứng từ: hóa đơn Mua vào (nhập hàng/chi phí) hoặc Bán ra (doanh thu).
 */
enum InvoiceType: string
{
    case Buy = 'buy';
    case Sell = 'sell';
}
