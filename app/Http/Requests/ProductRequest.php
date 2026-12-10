<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra dữ liệu tạo mới / cập nhật Sản phẩm chuẩn (`products`).
 */
final class ProductRequest extends FormRequest
{
    /** Cho phép người dùng đã đăng nhập thao tác danh mục sản phẩm. */
    public function authorize(): bool { return true; }

    /** Quy tắc kiểm tra nhóm hàng, tên sản phẩm, slug duy nhất, đơn vị và thuế suất mặc định. */
    public function rules(): array
    {
        return [
            'category_id' => ['required', 'integer', 'exists:product_categories,id'],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'alpha_dash:ascii', 'max:255', Rule::unique('products', 'slug')->ignore($this->route('product'))],
            'default_unit' => ['nullable', 'string', 'max:30'],
            'default_tax_rate' => ['nullable', 'numeric', 'between:0,100'],
        ];
    }
}
