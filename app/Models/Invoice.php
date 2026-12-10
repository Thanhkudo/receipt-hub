<?php
declare(strict_types=1);

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Model đại diện cho Hóa đơn mua vào (`buy`) hoặc bán ra (`sell`), hỗ trợ xóa mềm, lưu ảnh gốc và metadata JSON.
 */
class Invoice extends Model
{
    use RecordsActivity, SoftDeletes, TracksUserAudit;

    protected $fillable = [
        'restaurant_id',
        'supplier_id',
        'type',
        'is_taxable',
        'status',
        'supplier_name',
        'supplier_address',
        'supplier_tax_id',
        'receipt_code',
        'issued_at',
        'currency',
        'subtotal_net',
        'tax_total',
        'discount_amount',
        'total_amount',
        'payable_amount',
        'payment_method',
        'notes',
        'image_path',
        'image_hash',
        'ai_provider',
        'ai_model',
        'json_params',
        'has_math_warning',
        'math_warning_note',
        'created_by',
        'updated_by',
    ];

    /**
     * Khai báo ép kiểu enum, ngày giờ theo đúng đồng hồ in trên bill (wall-clock), số tiền decimal và JSON metadata.
     */
    protected function casts(): array
    {
        return ['type' => InvoiceType::class, 'status' => InvoiceStatus::class, 'is_taxable' => 'boolean', 'issued_at' => 'datetime:Y-m-d H:i:s', 'subtotal_net' => 'decimal:2', 'tax_total' => 'decimal:2', 'discount_amount' => 'decimal:2', 'total_amount' => 'decimal:2', 'payable_amount' => 'decimal:2', 'json_params' => 'array', 'has_math_warning' => 'boolean'];
    }

    /** Chi nhánh / nhà hàng phát sinh hóa đơn. */
    public function restaurant(): BelongsTo { return $this->belongsTo(Restaurant::class); }

    /** Nhà cung cấp bán hàng (chỉ có giá trị với hóa đơn Mua vào). */
    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }

    /** Danh sách các dòng mặt hàng chi tiết của hóa đơn. */
    public function items(): HasMany { return $this->hasMany(InvoiceItem::class); }
}
