<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Restaurant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra quyền công ty và dữ liệu khi tạo mới / cập nhật Chi nhánh (`restaurants`).
 */
final class RestaurantRequest extends FormRequest
{
    /**
     * Đảm bảo nhân viên chỉ được tạo/sửa chi nhánh thuộc đúng công ty của mình; tài khoản quản trị toàn hệ thống có toàn quyền.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }
        if ($user->isSuperadmin()) {
            return true;
        }

        $restaurant = $this->route('restaurant');
        if ($restaurant instanceof Restaurant && ! $user->canAccessRestaurant($restaurant)) {
            return false;
        }

        if ($this->filled('company_id') && ! $user->canAccessCompany((int) $this->input('company_id'))) {
            return false;
        }

        return true;
    }
    /**
     * Quy tắc kiểm tra công ty chủ quản, tên, mã nội bộ duy nhất, địa chỉ, SĐT và trạng thái hoạt động.
     */
    public function rules(): array
    {
        return [
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:80', Rule::unique('restaurants', 'code')->ignore($this->route('restaurant'))],
            'address' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
