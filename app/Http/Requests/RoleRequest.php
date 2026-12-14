<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\DataScope;
use App\Models\Role;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra dữ liệu tạo mới / cập nhật Vai trò phân quyền (`roles`).
 * Chỉ tài khoản quản trị toàn hệ thống mới có quyền thao tác.
 */
final class RoleRequest extends FormRequest
{
    /**
     * Chỉ cho phép tài khoản có quyền `roles.manage` tạo hoặc cập nhật vai trò.
     */
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('roles.manage') ?? false;
    }

    /**
     * Chuẩn hóa tên, mã định danh (`slug`), mô tả và danh sách quyền trước khi kiểm tra.
     * Nếu quản trị viên chọn chế độ tự động (`__auto__` hoặc bỏ trống), hệ thống tự sinh slug duy nhất từ tên vai trò.
     */
    protected function prepareForValidation(): void
    {
        /** @var Role|null $role */
        $role = $this->route('role');
        $name = is_string($this->input('name')) ? trim($this->input('name')) : '';
        $rawSlug = is_string($this->input('slug')) ? trim($this->input('slug')) : '';

        if ($role !== null && $role->is_system) {
            $slug = $role->slug;
        } elseif ($rawSlug === '' || $rawSlug === '__auto__') {
            $slug = Role::generateUniqueSlug($name, $role?->id);
        } else {
            $slug = Str::slug($rawSlug);
        }

        $permissions = $this->input('permissions', []);
        if (! is_array($permissions)) {
            $permissions = [];
        }

        $merge = [
            'name' => $name,
            'slug' => $slug,
            'description' => is_string($this->input('description')) && trim($this->input('description')) !== ''
                ? trim($this->input('description'))
                : null,
            'permissions' => array_values(array_unique(array_filter($permissions, static fn (mixed $item): bool => is_string($item) && $item !== ''))),
        ];

        if ($this->has('is_active')) {
            $merge['is_active'] = filter_var($this->input('is_active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        }

        $this->merge($merge);
    }

    /**
     * Quy tắc kiểm tra tên vai trò, slug duy nhất, phạm vi dữ liệu 3 tầng và danh sách mã quyền hợp lệ.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Role|null $role */
        $role = $this->route('role');
        $roleId = $role?->id;

        return [
            'name' => ['required', 'string', 'max:120'],
            'slug' => [
                'required',
                'string',
                'max:80',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('roles', 'slug')->ignore($roleId),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'data_scope' => ['required', Rule::enum(DataScope::class)],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::allCodes())],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt rõ ràng cho form cấu hình vai trò.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Vui lòng nhập tên vai trò.',
            'name.max' => 'Tên vai trò không được vượt quá 120 ký tự.',
            'slug.required' => 'Vui lòng nhập mã định danh vai trò.',
            'slug.regex' => 'Mã định danh chỉ được chứa chữ thường, số và dấu gạch ngang.',
            'slug.unique' => 'Mã định danh vai trò này đã tồn tại.',
            'data_scope.required' => 'Vui lòng chọn phạm vi dữ liệu.',
            'data_scope.enum' => 'Phạm vi dữ liệu không hợp lệ.',
            'permissions.*.in' => 'Danh sách quyền chứa mã quyền không hợp lệ.',
        ];
    }
}
