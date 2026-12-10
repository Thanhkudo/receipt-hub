<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * FormRequest kiểm tra dữ liệu đăng nhập (email, mật khẩu, tùy chọn ghi nhớ).
 */
class LoginRequest extends FormRequest
{
    /**
     * Cho phép mọi khách gọi request đăng nhập.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Chuẩn hóa email về chữ thường và bỏ khoảng trắng hai đầu trước khi validate.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge([
                'email' => mb_strtolower(trim($this->input('email'))),
            ]);
        }
    }

    /**
     * Quy tắc kiểm tra dữ liệu đăng nhập.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt cho form đăng nhập.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'Vui lòng nhập email đăng nhập.',
            'email.email' => 'Định dạng email không hợp lệ.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
        ];
    }
}
