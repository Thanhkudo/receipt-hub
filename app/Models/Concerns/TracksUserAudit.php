<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Trait tự động ghi nhận ID người tạo (`created_by`) và người cập nhật gần nhất (`updated_by`)
 * cho mọi model Eloquent khi có người dùng đăng nhập thực hiện thao tác.
 */
trait TracksUserAudit
{
    /**
     * Đăng ký các Eloquent lifecycle hook (`creating`, `updating`) để tự gán `created_by` và `updated_by`.
     */
    public static function bootTracksUserAudit(): void
    {
        static::creating(function (Model $model): void {
            $userId = Auth::id();
            if ($userId === null) {
                return;
            }

            if ($model->getAttribute('created_by') === null) {
                $model->setAttribute('created_by', $userId);
            }

            if ($model->getAttribute('updated_by') === null) {
                $model->setAttribute('updated_by', $userId);
            }
        });

        static::updating(function (Model $model): void {
            $userId = Auth::id();
            if ($userId === null) {
                return;
            }

            $model->setAttribute('updated_by', $userId);
        });
    }

    /**
     * Quan hệ tới người dùng đã tạo bản ghi.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Quan hệ tới người dùng cập nhật bản ghi gần nhất.
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
