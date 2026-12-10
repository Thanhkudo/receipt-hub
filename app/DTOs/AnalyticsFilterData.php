<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Enums\InvoiceType;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * DTO chứa bộ tiêu chí lọc dữ liệu báo cáo & tổng quan tài chính (khoảng ngày, công ty, chi nhánh, loại bill, thuế, tiền tệ).
 */
final readonly class AnalyticsFilterData
{
    /** Mốc thời gian bắt đầu đã chuẩn hóa về 00:00:00 (hoặc null nếu không lọc). */
    public ?string $dateFrom;

    /** Mốc thời gian kết thúc đã chuẩn hóa về 23:59:59 (hoặc null nếu không lọc). */
    public ?string $dateTo;

    /**
     * Khởi tạo và chuẩn hóa khoảng ngày lọc; ném lỗi nếu ngày bắt đầu lớn hơn ngày kết thúc.
     */
    public function __construct(
        ?string $dateFrom = null,
        ?string $dateTo = null,
        public ?int $companyId = null,
        public ?int $restaurantId = null,
        public ?InvoiceType $type = null,
        public ?bool $isTaxable = null,
        public string $currency = 'EUR',
    ) {
        $this->dateFrom = $dateFrom === null ? null : CarbonImmutable::parse($dateFrom)->startOfDay()->format('Y-m-d H:i:s');
        $this->dateTo = $dateTo === null ? null : CarbonImmutable::parse($dateTo)->endOfDay()->format('Y-m-d H:i:s');
        if ($this->dateFrom !== null && $this->dateTo !== null && $this->dateFrom > $this->dateTo) {
            throw new InvalidArgumentException('date_from must not exceed date_to.');
        }
    }
}
