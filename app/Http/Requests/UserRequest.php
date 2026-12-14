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
     * Chỉ cho phép tài khoản có quyền `users.manage` thao tác; luôn chặn chỉnh sửa tài khoản quản trị tối cao,
     * chặn đổi cột `role` qua HTTP, chặn thao tác chéo công ty và chống leo thang quyền.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null || ! $user->hasPermission('users.manage')) {
            return false;
        }

        /** @var User|null $targetUser */
        $targetUser = $this->route('user');

        // Tài khoản quản trị tối cao không bao giờ sửa qua HTTP và cột `role` không được gán/đổi qua HTTP.
        if ($targetUser !== null && $targetUser->isSuperadmin()) {
            return false;
        }

        if ($this->filled('role') && (string) $this->input('role') !== UserRole::User->value) {
            return false;
        }

        if (! $user->isSuperadmin()) {
            if ($targetUser !== null) {
                if (! $user->canAccessCompany($targetUser->company_id)) {
                    return false;
                }
                if (! $user->canGrantPermissions($targetUser->effectivePermissions())) {
                    return false;
                }
            }

            if ($this->filled('company_id') && ! $user->canAccessCompany((int) $this->input('company_id'))) {
                return false;
            }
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

        if ($this->input('role_id') === '') {
            $merge['role_id'] = null;
        }

        if ($this->has('restaurant_ids')) {
            $rawIds = $this->input('restaurant_ids');
            $cleanIds = [];
            if (is_array($rawIds)) {
                foreach ($rawIds as $id) {
                    if (is_numeric($id)) {
                        $cleanIds[] = (int) $id;
                    }
                }
            }
            $merge['restaurant_ids'] = array_values(array_unique($cleanIds));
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

        $companyId = is_numeric($this->input('company_id')) ? (int) $this->input('company_id') : 0;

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
                Rule::exists('restaurants', 'id')->where('company_id', $companyId),
            ],
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'restaurant_ids' => ['sometimes', 'array'],
            'restaurant_ids.*' => [
                'integer',
                Rule::exists('restaurants', 'id')->where('company_id', $companyId),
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
            'role_id.exists' => 'Vai trò phân quyền đã chọn không tồn tại.',
            'restaurant_ids.*.exists' => 'Danh sách chi nhánh phân công có chi nhánh không thuộc công ty này.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.min' => 'Mật khẩu cần ít nhất 8 ký tự.',
            'password.confirmed' => 'Xác nhận mật khẩu chưa khớp.',
        ];
    }
}
