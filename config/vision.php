<?php

declare(strict_types=1);

/**
 * Cấu hình dịch vụ Vision AI trích xuất hóa đơn:
 * driver mặc định, thời gian chờ (timeout), giới hạn dung lượng ảnh (MB) và khóa/model cho từng nhà cung cấp.
 */
return [
    'driver' => env('VISION_DRIVER', 'gemini'),
    'timeout' => (int) env('VISION_TIMEOUT', 60),
    'max_file_mb' => (int) env('VISION_MAX_FILE_MB', 15),
    'gemini' => ['api_key' => env('VISION_GEMINI_API_KEY'), 'model' => env('VISION_GEMINI_MODEL', 'gemini-3.5-flash-lite')],
    'openai' => ['api_key' => env('VISION_OPENAI_API_KEY'), 'model' => env('VISION_OPENAI_MODEL', 'gpt-4o-mini')],
    'veryfi' => [
        'endpoint' => env('VISION_VERYFI_ENDPOINT', 'https://api.veryfi.com/api/v8/partner/documents/'),
        'client_id' => env('VISION_VERYFI_CLIENT_ID'),
        'username' => env('VISION_VERYFI_USERNAME'),
        'api_key' => env('VISION_VERYFI_API_KEY'),
        'model' => env('VISION_VERYFI_MODEL', 'veryfi-ocr-v8'),
        'auto_delete' => env('VISION_VERYFI_AUTO_DELETE', true),
    ],
    'mindee' => [
        'api_key' => env('VISION_MINDEE_API_KEY'),
        'model_id' => env('VISION_MINDEE_MODEL_ID'),
        'endpoint_v1' => env('VISION_MINDEE_ENDPOINT_V1', 'https://api.mindee.net/v1/products/mindee/expense_receipts/v5/predict'),
        'endpoint_v2' => env('VISION_MINDEE_ENDPOINT_V2', 'https://api-v2.mindee.net/v2/products/extraction/enqueue'),
    ],
    'tabscanner' => [
        'api_key' => env('VISION_TABSCANNER_API_KEY'),
        'region' => env('VISION_TABSCANNER_REGION', 'de'),
        'process_url' => env('VISION_TABSCANNER_PROCESS_URL', 'https://api.tabscanner.com/api/2/process'),
        'result_url' => env('VISION_TABSCANNER_RESULT_URL', 'https://api.tabscanner.com/api/result'),
        'model' => env('VISION_TABSCANNER_MODEL', 'tabscanner-v2'),
    ],
];
