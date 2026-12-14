<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\HelpGuide;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra quyền quản trị toàn hệ thống và xác thực dữ liệu tạo/sửa hướng dẫn sử dụng theo URL.
 */
final class HelpGuideRequest extends FormRequest
{
    /**
     * Chỉ tài khoản có quyền `help_guides.manage` mới được tạo hoặc chỉnh sửa hướng dẫn sử dụng.
     */
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('help_guides.manage');
    }

    /**
     * Chuẩn hóa đường dẫn URL trước khi kiểm tra trùng lặp để `/invoices/` và `invoices` được coi là cùng một URL.
     */
    protected function prepareForValidation(): void
    {
        $rawUrl = $this->input('url_pattern');

        $this->merge([
            'url_pattern' => is_string($rawUrl) && trim($rawUrl) !== ''
                ? HelpGuide::normalizeUrlPattern($rawUrl)
                : '',
            'title' => is_string($this->input('title')) ? trim($this->input('title')) : $this->input('title'),
            'summary' => is_string($this->input('summary')) && trim($this->input('summary')) !== ''
                ? trim($this->input('summary'))
                : null,
            'sort_order' => $this->input('sort_order') === '' || $this->input('sort_order') === null
                ? 0
                : (int) $this->input('sort_order'),
        ]);
    }

    /**
     * Luật kiểm tra hợp lệ cho mẫu URL, tiêu đề, tóm tắt, nội dung, trạng thái và thứ tự ưu tiên.
     */
    public function rules(): array
    {
        /** @var HelpGuide|null $guide */
        $guide = $this->route('helpGuide');

        return [
            'url_pattern' => [
                'required',
                'string',
                'max:255',
                Rule::unique('help_guides', 'url_pattern')->ignore($guide?->id),
            ],
            'title' => ['required', 'string', 'max:255'],
            'summary' => ['nullable', 'string', 'max:500'],
            'content' => ['required', 'string', 'max:50000'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt rõ ràng khi nhập liệu không hợp lệ.
     */
    public function messages(): array
    {
        return [
            'url_pattern.required' => 'Vui lòng nhập đường dẫn URL áp dụng hướng dẫn (VD: /receipts/scan hoặc /invoices/*).',
            'url_pattern.unique' => 'Đường dẫn URL này đã có hướng dẫn sử dụng. Hãy chỉnh sửa mục hiện có thay vì tạo trùng.',
            'url_pattern.max' => 'Đường dẫn URL không được vượt quá 255 ký tự.',
            'title.required' => 'Vui lòng nhập tiêu đề hướng dẫn.',
            'title.max' => 'Tiêu đề không được vượt quá 255 ký tự.',
            'summary.max' => 'Mô tả ngắn không được vượt quá 500 ký tự.',
            'content.required' => 'Vui lòng nhập nội dung hướng dẫn sử dụng.',
            'sort_order.integer' => 'Thứ tự ưu tiên phải là số nguyên.',
            'sort_order.min' => 'Thứ tự ưu tiên không được nhỏ hơn 0.',
        ];
    }
}
