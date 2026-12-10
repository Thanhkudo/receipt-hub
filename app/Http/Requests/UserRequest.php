<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra quyền quản trị và dữ liệu tạo/sửa tài khoản nhân viên công ty (`/users`).
 */
class UserRequest extends FormRequest
{
    /**
     * Chỉ cho phép tài khoản quản trị toàn hệ thống quản lý nhân viên; chặn chỉnh sửa tài khoản quản trị tối cao hoặc gán/đổi quyền `role`.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null || ! $user->isSuperadmin()) {
            return false;
        }

        /** @var User|null $targetUser */
        $targetUser = $this->route('user');

        // Superadmin accounts are never editable via HTTP and roles cannot be assigned/changed (DB only).
        if ($targetUser !== null && $targetUser->isSuperadmin()) {
            return false;
        }

        if ($this->filled('role') && (string) $this->input('role') !== UserRole::User->value) {
            return false;
        }

        return true;
    }

    /**
     * Chuẩn hóa email về chữ thường và chuyển `company_id` rỗng thành null trước khi validate.
     */
    protected function prepareForValidation(): void
    {
        $merge = [];

        if (is_string($this->input('email'))) {
            $merge['email'] = mb_strtolower(trim($this->input('email')));
        }

        if ($this->input('company_id') === '') {
            $merge['company_id'] = null;
        }

        if ($this->input('restaurant_id') === '') {
            $merge['restaurant_id'] = null;
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * Quy tắc kiểm tra họ tên, email duy nhất, công ty bắt buộc, mật khẩu (tùy chọn khi cập nhật) và trạng thái kích hoạt.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User|null $targetUser */
        $targetUser = $this->route('user');
        $isCreate = $targetUser === null;

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($targetUser?->id),
            ],
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'restaurant_id' => [
                'nullable',
                'integer',
                Rule::exists('restaurants', 'id')
                    ->where('company_id', is_numeric($this->input('company_id')) ? (int) $this->input('company_id') : 0),
            ],
            'password' => $isCreate
                ? ['required', 'string', 'min:8', 'confirmed']
                : ['nullable', 'string', 'min:8', 'confirmed'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt cho form quản lý người dùng.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Vui lòng nhập họ tên.',
            'email.required' => 'Vui lòng nhập email.',
            'email.unique' => 'Email này đã tồn tại.',
            'company_id.required' => 'Nhân viên công ty bắt buộc phải gắn với một công ty.',
            'restaurant_id.exists' => 'Chi nhánh đã chọn không thuộc công ty này.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.min' => 'Mật khẩu cần ít nhất 8 ký tự.',
            'password.confirmed' => 'Xác nhận mật khẩu chưa khớp.',
        ];
    }
}
