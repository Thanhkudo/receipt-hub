<?php

declare(strict_types=1);

/**
 * Thông số vận hành mặc định cho dịch vụ Vision AI trích xuất hóa đơn (timeout, giới hạn MB, endpoint mặc định).
 * Toàn bộ API Key và cấu hình mô hình đang dùng được lưu mã hóa trong DB (`ai_credentials`), không đọc từ `.env`.
 */
return [
    'driver' => 'gemini',
    'timeout' => (int) env('VISION_TIMEOUT', 60),
    'max_file_mb' => (int) env('VISION_MAX_FILE_MB', 15),
    'gemini' => [
        'api_key' => null,
        'model' => 'gemini-2.5-flash',
    ],
    'openai' => [
        'api_key' => null,
        'model' => 'gpt-4o-mini',
    ],
    'veryfi' => [
        'endpoint' => 'https://api.veryfi.com/api/v8/partner/documents/',
        'client_id' => null,
        'username' => null,
        'api_key' => null,
        'model' => 'veryfi-ocr-v8',
        'auto_delete' => true,
    ],
    'mindee' => [
        'api_key' => null,
        'model_id' => null,
        'endpoint_v1' => 'https://api.mindee.net/v1/products/mindee/expense_receipts/v5/predict',
        'endpoint_v2' => 'https://api-v2.mindee.net/v2/products/extraction/enqueue',
    ],
    'tabscanner' => [
        'api_key' => null,
        'region' => 'de',
        'process_url' => 'https://api.tabscanner.com/api/2/process',
        'result_url' => 'https://api.tabscanner.com/api/result',
        'model' => 'tabscanner-v2',
    ],
];
