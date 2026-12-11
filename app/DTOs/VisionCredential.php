<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * DTO bất biến mang thông số kết nối đã giải mã cho một nhà cung cấp Vision/OCR
 * (khởi tạo từ bảng `ai_credentials` trong DB).
 */
final readonly class VisionCredential
{
    /**
     * @param array<string, mixed> $extra Các thông số phụ theo hãng (client_id, username, endpoint, region, auto_delete...).
     */
    public function __construct(
        public string $provider,
        public ?string $model,
        public ?string $apiKey,
        public array $extra = [],
        public ?int $credentialId = null,
        public ?string $label = null,
    ) {}

    /**
     * Đọc một giá trị chuỗi tùy chọn từ mảng `extra` (trả về `$default` nếu rỗng).
     */
    public function extraString(string $key, string $default = ''): string
    {
        $val = trim((string) ($this->extra[$key] ?? ''));

        return $val !== '' ? $val : $default;
    }

    /**
     * Đọc một giá trị boolean từ mảng `extra`.
     */
    public function extraBool(string $key, bool $default = false): bool
    {
        if (! array_key_exists($key, $this->extra)) {
            return $default;
        }

        return filter_var($this->extra[$key], FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Kiểm tra DTO đã có đủ khóa xác thực tối thiểu cho hãng tương ứng hay chưa.
     */
    public function isConfigured(): bool
    {
        $key = trim((string) ($this->apiKey ?? ''));

        if ($this->provider === 'veryfi') {
            return $key !== ''
                && $this->extraString('client_id') !== ''
                && $this->extraString('username') !== '';
        }

        return $key !== '';
    }
}
