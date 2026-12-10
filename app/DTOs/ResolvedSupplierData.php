<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * DTO chứa kết quả đối chiếu nhà cung cấp cho hóa đơn Mua vào (ID, thông tin khớp, cờ tạo mới và nguồn khớp).
 */
final readonly class ResolvedSupplierData
{
    /**
     * Khởi tạo kết quả nhận diện nhà cung cấp.
     */
    public function __construct(
        public ?int $supplierId,
        public ?string $name,
        public ?string $address,
        public ?string $taxId,
        public bool $isNew,
        public string $matchSource,
    ) {}
}
