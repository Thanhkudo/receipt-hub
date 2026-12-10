<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Model đại diện cho Nhà cung cấp bán hàng/nguyên liệu (chỉ tự động tạo và gắn cho hóa đơn Mua vào - buy).
 */
class Supplier extends Model
{
    use RecordsActivity, TracksUserAudit;

    protected $fillable = [
        'name',
        'slug',
        'tax_id',
        'normalized_tax_id',
        'address',
        'phone',
        'notes',
        'is_auto_created',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * Khai báo ép kiểu thuộc tính của bảng suppliers.
     */
    protected function casts(): array
    {
        return [
            'is_auto_created' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Chuẩn hóa mã số thuế (viết hoa, loại bỏ khoảng trắng và gạch ngang) để phục vụ tự động khớp trùng nhà cung cấp.
     */
    public static function normalizeTaxId(?string $taxId): ?string
    {
        $clean = strtoupper(preg_replace('/[\s-]+/', '', trim((string) ($taxId ?? ''))) ?? '');

        return $clean === '' ? null : mb_substr($clean, 0, 100);
    }

    /**
     * Danh sách hóa đơn Mua vào gắn với nhà cung cấp này.
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
