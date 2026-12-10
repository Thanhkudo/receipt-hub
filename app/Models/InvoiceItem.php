<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\TracksUserAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Model đại diện cho từng dòng hàng chi tiết trong hóa đơn (số lượng, đơn giá, thuế suất, thành tiền và liên kết sản phẩm chuẩn).
 */
class InvoiceItem extends Model
{
    use TracksUserAudit;

    protected $fillable = [
        'invoice_id',
        'product_id',
        'raw_name',
        'quantity',
        'unit',
        'unit_price',
        'tax_code',
        'tax_rate',
        'line_total',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    /**
     * Khai báo ép kiểu số lượng (3 chữ số lẻ) và các cột tiền/thuế (2 chữ số lẻ).
     */
    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_price' => 'decimal:2', 'tax_rate' => 'decimal:2', 'line_total' => 'decimal:2'];
    }

    /** Hóa đơn cha chứa dòng hàng này. */
    public function invoice(): BelongsTo { return $this->belongsTo(Invoice::class); }

    /** Sản phẩm chuẩn hóa gắn với dòng hàng (có thể null nếu sản phẩm đã bị xóa). */
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
