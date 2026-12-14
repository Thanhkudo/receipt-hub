<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Trait tự động ghi nhật ký tạo mới / cập nhật (kèm bảng so sánh giá trị cũ → mới) / xóa
 * vào `activity_logs` mỗi khi có người dùng đăng nhập thao tác trên các model nghiệp vụ.
 */
trait RecordsActivity
{
    /**
     * Đăng ký các lifecycle hook (`created`, `updated`, `deleted`) cho model sử dụng trait.
     */
    public static function bootRecordsActivity(): void
    {
        static::created(function (Model $model): void {
            if (! self::shouldRecordModelActivity()) {
                return;
            }

            $module = $model->activityModule();
            $entityName = $model->activityEntityName();
            $label = $model->activitySubjectLabel();

            ActivityLogger::log(
                module: $module,
                action: 'created',
                description: "Tạo mới {$entityName}: {$label}",
                subject: $model,
                properties: array_filter([
                    'attributes' => $model->activitySnapshot(),
                ]),
                subjectLabel: $label,
            );
        });

        static::updated(function (Model $model): void {
            if (! self::shouldRecordModelActivity()) {
                return;
            }

            $changes = $model->activityDiff();
            if ($changes === []) {
                return;
            }

            $module = $model->activityModule();
            $entityName = $model->activityEntityName();
            $label = $model->activitySubjectLabel();

            ActivityLogger::log(
                module: $module,
                action: 'updated',
                description: "Cập nhật {$entityName}: {$label}",
                subject: $model,
                properties: ['changes' => $changes],
                subjectLabel: $label,
            );
        });

        static::deleted(function (Model $model): void {
            if (! self::shouldRecordModelActivity()) {
                return;
            }

            $module = $model->activityModule();
            $entityName = $model->activityEntityName();
            $label = $model->activitySubjectLabel();

            ActivityLogger::log(
                module: $module,
                action: 'deleted',
                description: "Xóa {$entityName}: {$label}",
                subject: $model,
                properties: array_filter([
                    'attributes' => $model->activitySnapshot(),
                ]),
                level: 'warning',
                subjectLabel: $label,
            );
        });
    }

    /**
     * Chỉ ghi tự động khi có người dùng đang đăng nhập và dịch vụ ghi log không tạm dừng.
     */
    protected static function shouldRecordModelActivity(): bool
    {
        return Auth::check() && ! ActivityLogger::isPaused();
    }

    /**
     * Trả về mã phân hệ tương ứng với model (có thể ghi đè trên từng model nếu cần).
     */
    public function activityModule(): string
    {
        return match (static::class) {
            \App\Models\Invoice::class => 'invoice',
            \App\Models\Company::class => 'company',
            \App\Models\Restaurant::class => 'restaurant',
            \App\Models\Supplier::class => 'supplier',
            \App\Models\ProductCategory::class => 'category',
            \App\Models\Product::class, \App\Models\ProductAlias::class => 'product',
            \App\Models\User::class => 'user',
            \App\Models\Role::class => 'role',
            \App\Models\HelpGuide::class => 'help_guide',
            default => 'system',
        };
    }

    /**
     * Tên tiếng Việt ngắn gọn của loại đối tượng để ghép vào mô tả nhật ký.
     */
    public function activityEntityName(): string
    {
        return match (static::class) {
            \App\Models\Invoice::class => 'hóa đơn',
            \App\Models\Company::class => 'công ty',
            \App\Models\Restaurant::class => 'chi nhánh',
            \App\Models\Supplier::class => 'nhà cung cấp',
            \App\Models\ProductCategory::class => 'nhóm hàng',
            \App\Models\Product::class => 'sản phẩm',
            \App\Models\ProductAlias::class => 'tên viết tắt (alias)',
            \App\Models\User::class => 'tài khoản người dùng',
            \App\Models\Role::class => 'vai trò phân quyền',
            \App\Models\HelpGuide::class => 'hướng dẫn sử dụng',
            default => class_basename(static::class),
        };
    }

    /**
     * Nhãn hiển thị ngắn gọn nhận diện bản ghi (tên, mã bill, email hoặc đường dẫn URL).
     */
    public function activitySubjectLabel(): string
    {
        foreach (['receipt_code', 'title', 'name', 'raw_name', 'email', 'url_pattern'] as $field) {
            $value = $this->getAttribute($field);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '#'.$this->getKey();
    }

    /**
     * Danh sách cột bỏ qua khi tính diff cập nhật (tránh ghi nhiễu kỹ thuật).
     *
     * @return list<string>
     */
    protected function activityIgnoredColumns(): array
    {
        return [
            'created_at',
            'updated_at',
            'deleted_at',
            'created_by',
            'updated_by',
            'remember_token',
            'email_verified_at',
            'json_params',
            'normalized_name',
            'normalized_tax_id',
            'normalized_raw_name',
            'image_hash',
        ];
    }

    /**
     * Trích xuất các cặp giá trị cũ -> mới cho những trường thực sự thay đổi khi cập nhật.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    protected function activityDiff(): array
    {
        $ignored = array_flip($this->activityIgnoredColumns());
        $changes = [];

        foreach ($this->getChanges() as $key => $newValue) {
            if (isset($ignored[$key])) {
                continue;
            }

            if ($key === 'password') {
                $changes['mat_khau'] = ['old' => '••••••', 'new' => 'Đã đổi mật khẩu'];
                continue;
            }

            $oldValue = $this->getOriginal($key);
            $normOld = self::normalizeActivityValue($oldValue);
            $normNew = self::normalizeActivityValue($newValue);

            if ($normOld === $normNew) {
                continue;
            }

            $changes[$key] = [
                'old' => $normOld,
                'new' => $normNew,
            ];
        }

        return $changes;
    }

    /**
     * Chụp nhanh các trường chính của bản ghi khi tạo mới hoặc xóa.
     *
     * @return array<string, mixed>
     */
    protected function activitySnapshot(): array
    {
        $ignored = array_flip(array_merge($this->activityIgnoredColumns(), ['password', 'content']));
        $snapshot = [];

        foreach ($this->getAttributes() as $key => $value) {
            if (isset($ignored[$key]) || $value === null || $value === '') {
                continue;
            }
            $snapshot[$key] = self::normalizeActivityValue($value);
        }

        return $snapshot;
    }

    /**
     * Chuẩn hóa giá trị enum/ngày giờ/boolean về kiểu nguyên thủy gọn sạch cho JSON log.
     */
    private static function normalizeActivityValue(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return $value;
    }
}
