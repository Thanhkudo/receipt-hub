<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\AiCredential;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra quyền quản trị toàn hệ thống và tính hợp lệ khi tạo/cập nhật cấu hình API AI (`/ai-keys`).
 */
class AiCredentialRequest extends FormRequest
{
    /**
     * Chỉ tài khoản có quyền `ai_keys.manage` được phép tạo/sửa cấu hình API AI.
     */
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('ai_keys.manage') === true;
    }

    /**
     * Chuẩn hóa khoảng trắng và chuyển các trường rỗng tùy chọn thành null trước khi validate.
     */
    protected function prepareForValidation(): void
    {
        $trimFields = ['provider', 'name', 'model', 'api_key', 'client_id', 'username', 'endpoint', 'region', 'notes'];
        $merge = [];

        foreach ($trimFields as $field) {
            if (is_string($this->input($field))) {
                $val = trim($this->input($field));
                $merge[$field] = $val === '' ? null : $val;
            }
        }

        if (isset($merge['provider'])) {
            $merge['provider'] = strtolower($merge['provider']);
        }

        if ($this->input('priority') === '' || $this->input('priority') === null) {
            $merge['priority'] = 10;
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * Quy tắc kiểm tra động theo từng nhà cung cấp (khi cập nhật cùng hãng, bỏ trống khóa nghĩa là giữ nguyên khóa cũ).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var AiCredential|null $existing */
        $existing = $this->route('aiCredential');
        $provider = (string) $this->input('provider', $existing?->provider ?? '');
        $needsFreshSecrets = $existing === null || $existing->provider !== $provider;
        $isVeryfi = $provider === 'veryfi';

        return [
            'provider' => ['required', 'string', Rule::in(array_keys(AiCredential::PROVIDERS))],
            'name' => ['required', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            'api_key' => [$needsFreshSecrets ? 'required' : 'nullable', 'string', 'max:500'],
            'client_id' => [$isVeryfi && $needsFreshSecrets ? 'required' : 'nullable', 'string', 'max:255'],
            'username' => [$isVeryfi && $needsFreshSecrets ? 'required' : 'nullable', 'string', 'max:255'],
            'endpoint' => ['nullable', 'url', 'max:300'],
            'auto_delete' => ['sometimes', 'boolean'],
            'region' => ['nullable', 'string', 'max:10'],
            'priority' => ['required', 'integer', 'min:1', 'max:999'],
            'is_active' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt rõ ràng cho form quản lý API AI.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'provider.required' => 'Vui lòng chọn nhà cung cấp AI.',
            'provider.in' => 'Nhà cung cấp AI không được hỗ trợ.',
            'name.required' => 'Vui lòng nhập tên gợi nhớ cho cấu hình API.',
            'api_key.required' => 'Vui lòng nhập API Key.',
            'client_id.required' => 'Veryfi yêu cầu nhập Client ID.',
            'username.required' => 'Veryfi yêu cầu nhập Username.',
            'endpoint.url' => 'Đường dẫn Endpoint phải là URL hợp lệ.',
            'priority.min' => 'Thứ tự ưu tiên phải lớn hơn hoặc bằng 1.',
        ];
    }
}
