<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Models\Restaurant;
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

        if ($this->input('restaurant_id') === '') {
            $merge['restaurant_id'] = null;
        }

        foreach (['restaurant_name', 'restaurant_address'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $merge[$field] = $trimmed === '' ? null : $trimmed;
            }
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
            'restaurant_id' => [
                'exclude_unless:company_mode,existing',
                Rule::requiredIf(fn (): bool => $this->input('company_mode') === 'existing'
                    && is_numeric($this->input('company_id'))
                    && Restaurant::query()
                        ->where('company_id', (int) $this->input('company_id'))
                        ->where('is_active', true)
                        ->exists()),
                'nullable',
                'integer',
                Rule::exists('restaurants', 'id')
                    ->where('company_id', is_numeric($this->input('company_id')) ? (int) $this->input('company_id') : 0)
                    ->where('is_active', true),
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
            'restaurant_name' => [
                'exclude_unless:company_mode,new',
                'nullable',
                'string',
                'max:255',
            ],
            'restaurant_address' => [
                'exclude_unless:company_mode,new',
                'nullable',
                'string',
                'max:255',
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
            'restaurant_id.required' => 'Vui lòng chọn chi nhánh thuộc công ty.',
            'restaurant_id.exists' => 'Chi nhánh đã chọn không thuộc công ty này hoặc đang ngừng hoạt động.',
            'company_name.required' => 'Vui lòng nhập tên công ty mới.',
            'company_code.unique' => 'Mã công ty này đã tồn tại.',
        ];
    }
}
