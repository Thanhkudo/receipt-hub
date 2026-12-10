<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Tiện ích chuẩn hóa và tính toán tiền tệ / số lượng chính xác theo đơn vị cent (tránh sai số dấu phẩy động float).
 */
final class Decimal
{
    /**
     * Chuẩn hóa chuỗi số theo định dạng Đức (1.234,56 €) hoặc Anh/Việt (1,234.56) về chuỗi thập phân chuẩn có $scale chữ số lẻ.
     */
    public static function normalize(mixed $value, int $scale = 2): string
    {
        // 1. Kiểm tra kiểu dữ liệu và loại bỏ ký hiệu tiền tệ, phần trăm, khoảng trắng không chuẩn
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new InvalidArgumentException('Invalid decimal value.');
        }
        $text = trim((string) $value);
        $text = preg_replace('/(?:EUR|USD|VND|CHF|GBP|%|€|\$|₫)/iu', '', $text) ?? '';
        $text = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $text) ?? '';

        // 2. Phân biệt dấu phân tách hàng nghìn và dấu thập phân giữa chuẩn Đức (1.234,56) và chuẩn Anh (1,234.56)
        if (str_contains($text, ',') && str_contains($text, '.')) {
            $text = strrpos($text, ',') > strrpos($text, '.')
                ? str_replace(',', '.', str_replace('.', '', $text))
                : str_replace(',', '', $text);
        } elseif (str_contains($text, ',')) {
            $text = str_replace(',', '.', $text);
        }
        if (! preg_match('/^-?\d+(?:\.\d+)?$/D', $text)) {
            throw new InvalidArgumentException('Invalid decimal value: '.$text);
        }

        // 3. Làm tròn chuẩn half-up bằng số nguyên đến đúng $scale chữ số thập phân (tránh sai số float)
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
        $negative = str_starts_with($whole, '-');
        $whole = ltrim($whole, '-0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = substr(str_pad($fraction, $scale + 1, '0'), 0, $scale + 1);
        $rounded = (int) substr($fraction, 0, $scale) + ((int) $fraction[$scale] >= 5 ? 1 : 0);
        if ($rounded >= 10 ** $scale) {
            $whole = (string) ((int) $whole + 1);
            $rounded = 0;
        }
        $result = $whole.($scale ? '.'.str_pad((string) $rounded, $scale, '0', STR_PAD_LEFT) : '');

        return $negative && (float) $result !== 0.0 ? '-'.$result : $result;
    }

    /**
     * Quy đổi giá trị tiền tệ sang số nguyên cent (x100) để cộng trừ so sánh chính xác tuyệt đối.
     */
    public static function cents(mixed $value): int
    {
        $number = self::normalize($value);
        $negative = str_starts_with($number, '-');
        [$whole, $fraction] = explode('.', ltrim($number, '-'));
        $cents = ((int) $whole * 100) + (int) $fraction;

        return $negative ? -$cents : $cents;
    }

    /**
     * Chuyển đổi ngược từ số nguyên cent sang chuỗi tiền tệ có 2 chữ số thập phân (VD: -147 -> "-1.47").
     */
    public static function fromCents(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }
}
