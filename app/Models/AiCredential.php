<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use App\Services\Vision\AiCredentialResolver;
use Illuminate\Database\Eloquent\Model;

/**
 * Model lưu trữ cấu hình API Key và mô hình AI trích xuất hóa đơn (`ai_credentials`).
 * Cột `credentials` được tự động mã hóa AES-256 tại DB, không bao giờ xuất ra giao diện hoặc nhật ký.
 */
class AiCredential extends Model
{
    use RecordsActivity {
        activityIgnoredColumns as baseActivityIgnoredColumns;
    }
    use TracksUserAudit;

    /** Danh sách nhà cung cấp AI/OCR được hỗ trợ kèm siêu dữ liệu hiển thị và model gợi ý. */
    public const PROVIDERS = [
        'gemini' => [
            'label' => 'Google Gemini Vision',
            'short' => 'Gemini',
            'default_model' => 'gemini-2.5-flash',
            'suggested_models' => ['gemini-2.5-flash', 'gemini-2.5-flash-lite', 'gemini-3.5-flash-lite', 'gemini-2.5-pro'],
            'description' => 'Đọc tốt bill tiếng Đức & tiếng Việt, linh hoạt với hóa đơn mờ/nhăn.',
        ],
        'openai' => [
            'label' => 'OpenAI Vision',
            'short' => 'OpenAI',
            'default_model' => 'gpt-4o-mini',
            'suggested_models' => ['gpt-4o-mini', 'gpt-4.1-mini', 'gpt-4o'],
            'description' => 'Sử dụng OpenAI Responses API với JSON Schema nghiêm ngặt.',
        ],
        'veryfi' => [
            'label' => 'Veryfi Receipt OCR',
            'short' => 'Veryfi',
            'default_model' => 'veryfi-ocr-v8',
            'suggested_models' => ['veryfi-ocr-v8'],
            'description' => 'Chuyên sâu hóa đơn bán lẻ (cần Client ID, Username và API Key).',
        ],
        'mindee' => [
            'label' => 'Mindee Receipt OCR',
            'short' => 'Mindee',
            'default_model' => '',
            'suggested_models' => [],
            'description' => 'Để trống Model ID để dùng V1 Expense Receipts v5, hoặc nhập Model ID cho V2.',
        ],
        'tabscanner' => [
            'label' => 'Tabscanner OCR',
            'short' => 'Tabscanner',
            'default_model' => 'tabscanner-v2',
            'suggested_models' => ['tabscanner-v2'],
            'description' => 'OCR hóa đơn bất đồng bộ 2 bước, hỗ trợ tham số vùng (de, us, vn...).',
        ],
    ];

    protected $fillable = [
        'provider',
        'name',
        'model',
        'credentials',
        'key_hint',
        'is_default',
        'is_active',
        'priority',
        'notes',
        'usage_count',
        'failure_count',
        'last_used_at',
        'last_error_at',
        'last_error_message',
        'cooldown_until',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'credentials',
    ];

    /**
     * Mã hóa mảng `credentials` và ép kiểu trạng thái, số đếm và mốc thời gian.
     */
    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'priority' => 'integer',
            'usage_count' => 'integer',
            'failure_count' => 'integer',
            'last_used_at' => 'datetime',
            'last_error_at' => 'datetime',
            'cooldown_until' => 'datetime',
        ];
    }

    /**
     * Tự động xóa cache định tuyến API AI mỗi khi có cấu hình được thêm, sửa hoặc xóa.
     */
    protected static function booted(): void
    {
        static::saved(fn () => AiCredentialResolver::clearCache());
        static::deleted(fn () => AiCredentialResolver::clearCache());
    }

    /** Mã phân hệ riêng trên màn hình Nhật ký hoạt động. */
    public function activityModule(): string
    {
        return 'ai_key';
    }

    /** Tên tiếng Việt hiển thị trên mô tả nhật ký. */
    public function activityEntityName(): string
    {
        return 'cấu hình API AI';
    }

    /**
     * Loại trừ tuyệt đối cột `credentials` đã mã hóa và các bộ đếm runtime khỏi bảng diff `activity_logs`.
     *
     * @return list<string>
     */
    protected function activityIgnoredColumns(): array
    {
        return array_merge($this->baseActivityIgnoredColumns(), [
            'credentials',
            'usage_count',
            'failure_count',
            'last_used_at',
            'last_error_at',
            'last_error_message',
            'cooldown_until',
        ]);
    }

    /**
     * Che phần giữa của chuỗi API Key để hiển thị an toàn trên giao diện (VD: `sk-sv…0TQA`).
     */
    public static function maskKey(?string $secret): ?string
    {
        $clean = trim((string) ($secret ?? ''));
        if ($clean === '') {
            return null;
        }

        $len = mb_strlen($clean);
        if ($len <= 8) {
            return str_repeat('•', $len);
        }

        return mb_substr($clean, 0, 5).'…'.mb_substr($clean, -4);
    }

    /**
     * Kiểm tra cấu hình hiện có đủ thông số xác thực tối thiểu cho hãng tương ứng hay không.
     */
    public function hasRequiredSecrets(): bool
    {
        $creds = is_array($this->credentials) ? $this->credentials : [];
        $apiKey = trim((string) ($creds['api_key'] ?? ''));

        if ($this->provider === 'veryfi') {
            return $apiKey !== ''
                && trim((string) ($creds['client_id'] ?? '')) !== ''
                && trim((string) ($creds['username'] ?? '')) !== '';
        }

        return $apiKey !== '';
    }

    /**
     * Kiểm tra key có đang trong thời gian tạm nghỉ (cooldown) do quá giới hạn hay không.
     */
    public function isInCooldown(): bool
    {
        return $this->cooldown_until !== null && $this->cooldown_until->isFuture();
    }
}
