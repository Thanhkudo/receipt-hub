<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra dữ liệu đăng ký tài khoản mới (hỗ trợ chọn công ty có sẵn hoặc khởi tạo công ty mới).
 */
class RegisterRequest extends FormRequest
{
    /**
     * Cho phép mọi khách gọi request đăng ký tài khoản.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Chuẩn hóa email về chữ thường và chuyển chuỗi rỗng ở mã công ty thành null trước khi validate.
     */
    protected function prepareForValidation(): void
    {
        $merge = [];

        if (is_string($this->input('email'))) {
            $merge['email'] = mb_strtolower(trim($this->input('email')));
        }

        if (is_string($this->input('company_code'))) {
            $code = trim($this->input('company_code'));
            $merge['company_code'] = $code === '' ? null : $code;
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * Quy tắc validate thông tin cá nhân và thông tin công ty theo chế độ `existing` hoặc `new`.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'company_mode' => ['required', Rule::in(['existing', 'new'])],
            'company_id' => [
                'exclude_unless:company_mode,existing',
                'required',
                'integer',
                Rule::exists('companies', 'id')->where('is_active', true),
            ],
            'company_name' => [
                'exclude_unless:company_mode,new',
                'required',
                'string',
                'max:255',
            ],
            'company_code' => [
                'exclude_unless:company_mode,new',
                'nullable',
                'string',
                'max:50',
                'unique:companies,code',
            ],
            'company_tax_code' => [
                'exclude_unless:company_mode,new',
                'nullable',
                'string',
                'max:100',
            ],
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt cho form đăng ký tài khoản.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Vui lòng nhập họ tên.',
            'email.required' => 'Vui lòng nhập email.',
            'email.email' => 'Định dạng email không hợp lệ.',
            'email.unique' => 'Email này đã được đăng ký.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.min' => 'Mật khẩu cần ít nhất 8 ký tự.',
            'password.confirmed' => 'Xác nhận mật khẩu chưa khớp.',
            'company_id.required' => 'Vui lòng chọn công ty.',
            'company_id.exists' => 'Công ty đã chọn không tồn tại hoặc đang ngừng hoạt động.',
            'company_name.required' => 'Vui lòng nhập tên công ty mới.',
            'company_code.unique' => 'Mã công ty này đã tồn tại.',
        ];
    }
}
