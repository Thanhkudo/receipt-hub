<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Model đại diện cho Sản phẩm / Món ăn chuẩn hóa, gắn với một nhóm hàng và có thể có nhiều tên viết tắt (aliases).
 */
class Product extends Model
{
    use RecordsActivity, TracksUserAudit;

    protected $fillable = [
        'category_id',
        'name',
        'slug',
        'default_unit',
        'default_tax_rate',
        'is_auto_created',
        'source_invoice_id',
        'created_by',
        'updated_by',
    ];

    /**
     * Khai báo ép kiểu thuế suất mặc định và cờ tự tạo cho bảng products.
     */
    protected function casts(): array
    {
        return ['default_tax_rate' => 'decimal:2', 'is_auto_created' => 'boolean'];
    }

    /** Nhóm hàng chứa sản phẩm này. */
    public function category(): BelongsTo { return $this->belongsTo(ProductCategory::class, 'category_id'); }

    /** Các tên viết tắt trên bill ánh xạ về sản phẩm chuẩn này. */
    public function aliases(): HasMany { return $this->hasMany(ProductAlias::class); }

    /** Các dòng hóa đơn tham chiếu tới sản phẩm này. */
    public function invoiceItems(): HasMany { return $this->hasMany(InvoiceItem::class); }

    /** Hóa đơn gốc đầu tiên đã tự động sinh ra sản phẩm này (null nếu tạo thủ công). */
    public function sourceInvoice(): BelongsTo { return $this->belongsTo(Invoice::class, 'source_invoice_id'); }
}
