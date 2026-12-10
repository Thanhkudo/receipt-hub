<?php
declare(strict_types=1);

namespace App\Models;

use App\Enums\CategoryScope;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Model đại diện cho Nhóm hàng hóa (mua vào) hoặc Nhóm món ăn (bán ra) dùng cho phân loại và báo cáo.
 */
class ProductCategory extends Model
{
    use RecordsActivity, TracksUserAudit;

    protected $fillable = [
        'name',
        'slug',
        'scope',
        'description',
        'is_auto_created',
        'created_by',
        'updated_by',
    ];

    /**
     * Khai báo ép kiểu enum scope và cờ tự tạo cho bảng product_categories.
     */
    protected function casts(): array
    {
        return ['scope' => CategoryScope::class, 'is_auto_created' => 'boolean'];
    }

    /** Danh sách sản phẩm thuộc nhóm hàng này. */
    public function products(): HasMany { return $this->hasMany(Product::class, 'category_id'); }
}
