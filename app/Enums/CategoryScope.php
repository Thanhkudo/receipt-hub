<?php
declare(strict_types=1);

namespace App\Enums;

/**
 * Phạm vi áp dụng của nhóm hàng hóa / món ăn (mua vào, bán ra hoặc dùng cho cả hai).
 */
enum CategoryScope: string
{
    case Buy = 'buy';
    case Sell = 'sell';
    case Both = 'both';
}
