<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra dữ liệu tạo mới / cập nhật nhóm hàng hóa (`product_categories`).
 */
final class CategoryRequest extends FormRequest
{
    /** Cho phép người dùng đã đăng nhập thao tác danh mục nhóm hàng. */
    public function authorize(): bool { return true; }

    /** Quy tắc kiểm tra tên nhóm, slug duy nhất, phạm vi (`buy`/`sell`/`both`) và mô tả. */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'alpha_dash:ascii', 'max:255', Rule::unique('product_categories', 'slug')->ignore($this->route('category'))],
            'scope' => ['required', Rule::in(['buy', 'sell', 'both'])],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
