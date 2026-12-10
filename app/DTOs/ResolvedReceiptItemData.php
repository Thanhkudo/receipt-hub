<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * DTO chứa kết quả đối chiếu một dòng hàng với sản phẩm & nhóm hàng chuẩn (kèm cờ tự tạo mới và nguồn khớp).
 */
final readonly class ResolvedReceiptItemData
{
    /**
     * Khởi tạo kết quả đối chiếu sản phẩm và nhóm hàng cho một dòng bill.
     */
    public function __construct(
        public ParsedReceiptItemData $item,
        public ?int $productId,
        public ?int $categoryId,
        public string $productName,
        public string $categoryName,
        public bool $isNewProduct,
        public bool $isNewCategory,
        public string $matchSource,
    ) {}
}
