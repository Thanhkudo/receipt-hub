<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Model đại diện cho Công ty sở hữu một hoặc nhiều nhà hàng/chi nhánh và có các tài khoản nhân viên trực thuộc.
 */
class Company extends Model
{
    use RecordsActivity, TracksUserAudit;

    protected $fillable = [
        'name',
        'code',
        'tax_code',
        'address',
        'phone',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * Khai báo ép kiểu thuộc tính của bảng companies.
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** Danh sách chi nhánh / nhà hàng thuộc công ty. */
    public function restaurants(): HasMany { return $this->hasMany(Restaurant::class); }

    /** Danh sách tài khoản nhân viên thuộc công ty. */
    public function users(): HasMany { return $this->hasMany(User::class); }
}
