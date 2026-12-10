<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra các tham số tìm kiếm và lọc danh sách hóa đơn trên màn hình `/invoices`.
 */
final class InvoiceFilterRequest extends FormRequest
{
    /** Cho phép mọi người dùng đã đăng nhập lọc danh sách hóa đơn (phạm vi công ty do Controller áp buộc). */
    public function authorize(): bool { return true; }

    /** Quy tắc kiểm tra bộ lọc công ty, chi nhánh, NCC, loại bill, thuế, trạng thái, từ khóa và khoảng ngày. */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'restaurant_id' => ['nullable', 'integer', 'exists:restaurants,id'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'type' => ['nullable', Rule::in(['buy', 'sell'])],
            'is_taxable' => ['nullable', Rule::in(['0', '1'])],
            'status' => ['nullable', Rule::in(['draft', 'confirmed'])],
            'supplier' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => array_values(array_filter(['nullable', 'date_format:Y-m-d', $this->filled('date_from') ? 'after_or_equal:date_from' : null])),
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt cho bộ lọc ngày hóa đơn.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date_from.date_format' => 'Ngày bắt đầu không đúng định dạng (YYYY-MM-DD).',
            'date_to.date_format' => 'Ngày kết thúc không đúng định dạng (YYYY-MM-DD).',
            'date_to.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
        ];
    }
}
