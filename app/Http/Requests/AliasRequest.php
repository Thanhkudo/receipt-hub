<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * FormRequest kiểm tra dữ liệu thêm mới tên viết tắt trên bill (`product_aliases`).
 */
final class AliasRequest extends FormRequest
{
    /** Cho phép người dùng đã đăng nhập thêm alias cho sản phẩm. */
    public function authorize(): bool { return true; }

    /** Quy tắc kiểm tra tên in trên bill (`raw_name`) và tên nhà cung cấp tùy chọn. */
    public function rules(): array
    {
        return [
            'raw_name' => ['required', 'string', 'max:255'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
        ];
    }
}
