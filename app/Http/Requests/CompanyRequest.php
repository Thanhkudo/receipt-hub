<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Company;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra quyền và dữ liệu khi tạo mới hoặc cập nhật Công ty (`companies`).
 */
final class CompanyRequest extends FormRequest
{
    /**
     * Chỉ cho phép quản trị toàn hệ thống tạo/sửa mọi công ty, còn nhân viên chỉ được sửa đúng công ty của mình.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }
        if ($user->isSuperadmin()) {
            return true;
        }

        $company = $this->route('company');

        return $company instanceof Company && $user->canAccessCompany($company->id);
    }
    /**
     * Quy tắc kiểm tra tên công ty, mã nội bộ duy nhất, MST, địa chỉ, SĐT và trạng thái hoạt động.
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:80', Rule::unique('companies', 'code')->ignore($this->route('company'))],
            'tax_code' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
