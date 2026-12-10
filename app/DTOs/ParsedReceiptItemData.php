<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Support\Decimal;
use InvalidArgumentException;

/**
 * DTO bất biến biểu diễn một dòng hàng (mặt hàng / món ăn) trích xuất từ hóa đơn.
 */
final readonly class ParsedReceiptItemData
{
    /**
     * Khởi tạo dữ liệu một dòng mặt hàng trên hóa đơn.
     */
    public function __construct(
        public string $rawName,
        public string $normalizedName,
        public ?string $categoryName,
        public ?string $categorySlug,
        public string $quantity,
        public ?string $unit,
        public ?string $unitPrice,
        public ?string $taxCode,
        public ?string $taxRate,
        public ?string $lineTotal,
        public ?int $selectedProductId = null,
        public ?int $selectedCategoryId = null,
    ) {}

    /**
     * Chuẩn hóa mảng dữ liệu dòng hàng từ AI/form: tách phần đơn giá×số lượng dính trong raw_name,
     * suy luận thuế suất theo mã thuế (A/B) và tự điền đơn giá bằng thành tiền khi số lượng = 1.
     */
    public static function fromArray(array $item, array $taxRates = []): self
    {
        $raw = trim((string) ($item['raw_name'] ?? ''));
        $cleanedRaw = trim((string) (preg_replace('/\s+\d+[,.]\d{2}\s*(?:€|EUR)?\s*[x×*]\s*\d+(?:[,.]\d+)?(?:\s+\d+[,.]\d{2}(?:\s+[A-Z]{1,2})?)?$/iu', '', $raw) ?? $raw));
        if ($cleanedRaw !== '') {
            $raw = $cleanedRaw;
        }
        $raw = mb_substr($raw, 0, 255);
        if ($raw === '') {
            throw new InvalidArgumentException('Receipt item needs raw_name.');
        }
        $code = mb_substr(strtoupper(trim((string) ($item['tax_code'] ?? ''))), 0, 10);
        $rate = self::optional($item['tax_rate'] ?? null) ?? self::optional($taxRates[$code] ?? null);

        $quantity = Decimal::normalize($item['quantity'] ?? '1', 3);
        $lineTotal = isset($item['line_total']) && trim((string) $item['line_total']) !== ''
            ? Decimal::normalize($item['line_total'])
            : null;
        $unitPrice = isset($item['unit_price']) && trim((string) $item['unit_price']) !== ''
            ? Decimal::normalize($item['unit_price'])
            : null;
        if ($unitPrice === null && $lineTotal !== null && $quantity === '1.000') {
            $unitPrice = $lineTotal;
        }
        $unit = self::optional($item['unit'] ?? null);

        return new self(
            $raw,
            mb_substr(trim((string) ($item['normalized_name'] ?? $raw)) ?: $raw, 0, 255),
            self::optional($item['category_name'] ?? null),
            self::optional($item['category_slug'] ?? null),
            $quantity,
            $unit !== null ? mb_substr($unit, 0, 30) : null,
            $unitPrice,
            $code ?: null,
            $rate === null ? null : Decimal::normalize($rate),
            $lineTotal,
            isset($item['product_id']) ? (int) $item['product_id'] : null,
            isset($item['category_id']) ? (int) $item['category_id'] : null,
        );
    }

    /**
     * Cắt khoảng trắng và trả về null nếu rỗng.
     */
    private static function optional(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }
}
