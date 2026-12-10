<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Model lưu ánh xạ giữa tên viết tắt in trên hóa đơn (`raw_name`) và sản phẩm chuẩn (`product_id`) để tự khớp ở các lần quét sau.
 */
class ProductAlias extends Model
{
    use RecordsActivity, TracksUserAudit;

    protected $fillable = [
        'product_id',
        'raw_name',
        'normalized_key',
        'supplier_name',
        'supplier_key',
        'created_by',
        'updated_by',
    ];

    /**
     * Khai báo ép kiểu thuộc tính của bảng product_aliases.
     */
    protected function casts(): array
    {
        return [];
    }

    /** Sản phẩm chuẩn mà tên viết tắt này trỏ tới. */
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
