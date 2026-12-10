<?php

declare(strict_types=1);

namespace App\Services\Vision\Contracts;

use App\DTOs\ParsedReceiptData;

/**
 * Hợp đồng chung (interface) cho mọi dịch vụ AI / OCR phân tích ảnh hóa đơn trong hệ thống.
 */
interface ReceiptVisionProviderInterface
{
    /**
     * Gửi dữ liệu ảnh nhị phân cùng prompt hướng dẫn tới dịch vụ Vision và trả về DTO hóa đơn đã chuẩn hóa.
     */
    public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData;

    /**
     * Trả về tên định danh nội bộ của driver Vision (VD: 'gemini', 'openai').
     */
    public function name(): string;

    /**
     * Trả về tên model đang sử dụng của driver Vision.
     */
    public function model(): string;
}
