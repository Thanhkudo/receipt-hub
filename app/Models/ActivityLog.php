<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Model đại diện cho một dòng Nhật ký hoạt động (`activity_logs`), ghi lại thao tác người dùng và sự kiện hệ thống.
 */
class ActivityLog extends Model
{
    /** Bảng nhật ký chỉ ghi nối tiếp (append-only), không dùng cột `updated_at`. */
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'company_id',
        'actor_name',
        'actor_email',
        'module',
        'action',
        'level',
        'subject_type',
        'subject_id',
        'subject_label',
        'description',
        'properties',
        'ip_address',
        'user_agent',
        'url',
        'method',
        'created_at',
    ];

    /**
     * Ép kiểu JSON cho cột `properties` và thời gian `created_at`.
     */
    protected function casts(): array
    {
        return [
            'properties' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** Người dùng thực hiện thao tác (có thể null nếu tài khoản đã bị xóa hoặc đăng nhập thất bại). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Công ty liên quan đến thao tác. */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
