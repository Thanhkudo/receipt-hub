<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra dữ liệu tạo mới / cập nhật Nhà cung cấp (`suppliers`).
 */
final class SupplierRequest extends FormRequest
{
    /**
     * Cho phép người dùng đã đăng nhập quản lý danh mục nhà cung cấp.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Quy tắc kiểm tra tên nhà cung cấp, slug duy nhất, MST, địa chỉ, SĐT, ghi chú và trạng thái.
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'alpha_dash:ascii', 'max:255', Rule::unique('suppliers', 'slug')->ignore($this->route('supplier'))],
            'tax_id' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
