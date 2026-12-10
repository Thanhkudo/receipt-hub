<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Model đại diện cho Nhà hàng / Chi nhánh trực thuộc một công ty — nơi phát sinh hóa đơn mua vào và bán ra.
 */
class Restaurant extends Model
{
    use RecordsActivity, TracksUserAudit;

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'address',
        'phone',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * Khai báo ép kiểu thuộc tính của bảng restaurants.
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** Công ty chủ quản của chi nhánh. */
    public function company(): BelongsTo { return $this->belongsTo(Company::class); }

    /** Danh sách hóa đơn phát sinh tại chi nhánh này. */
    public function invoices(): HasMany { return $this->hasMany(Invoice::class); }
}
