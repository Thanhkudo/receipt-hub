<?php

declare(strict_types=1);

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\TracksUserAudit;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Model đại diện cho tài khoản người dùng (gồm nhân viên thuộc công ty và tài khoản quản trị toàn hệ thống).
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, RecordsActivity, TracksUserAudit;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'restaurant_id',
        'name',
        'email',
        'role',
        'password',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * Quan hệ tới công ty chủ quản của người dùng (null với tài khoản quản trị toàn hệ thống).
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Quan hệ tới chi nhánh / nhà hàng mặc định của nhân viên (tự động chọn sẵn khi quét hóa đơn).
     */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    /**
     * Kiểm tra người dùng có quyền quản trị tối cao toàn hệ thống hay không.
     */
    public function isSuperadmin(): bool
    {
        return $this->role === UserRole::Superadmin;
    }

    /**
     * Trả về company_id dùng để lọc dữ liệu: null nếu có toàn quyền, company_id nếu thuộc công ty, hoặc 0 nếu chưa gắn công ty.
     */
    public function effectiveCompanyId(): ?int
    {
        if ($this->isSuperadmin()) {
            return null;
        }

        return $this->company_id !== null ? (int) $this->company_id : 0;
    }

    /**
     * Kiểm tra người dùng có quyền truy cập dữ liệu của công ty có ID truyền vào hay không.
     */
    public function canAccessCompany(?int $companyId): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        return $this->company_id !== null
            && $companyId !== null
            && (int) $this->company_id === (int) $companyId;
    }

    /**
     * Kiểm tra người dùng có quyền truy cập vào một chi nhánh / nhà hàng cụ thể hay không.
     */
    public function canAccessRestaurant(Restaurant $restaurant): bool
    {
        return $this->canAccessCompany($restaurant->company_id !== null ? (int) $restaurant->company_id : null);
    }

    /**
     * Kiểm tra người dùng có quyền xem/sửa/xóa một hóa đơn cụ thể (dựa theo công ty chủ quản của chi nhánh phát sinh bill).
     */
    public function canAccessInvoice(Invoice $invoice): bool
    {
        if ($this->isSuperadmin()) {
            return true;
        }

        $invoice->loadMissing('restaurant:id,company_id');

        return $invoice->restaurant !== null
            && $this->canAccessRestaurant($invoice->restaurant);
    }
}
