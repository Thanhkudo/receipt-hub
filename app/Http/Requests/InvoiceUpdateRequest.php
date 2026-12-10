<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra quyền truy cập và dữ liệu khi cập nhật trạng thái hoặc ghi chú hóa đơn.
 */
final class InvoiceUpdateRequest extends FormRequest
{
    /**
     * Xác nhận người dùng có quyền truy cập vào hóa đơn đang chỉnh sửa trước khi validate.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $invoice = $this->route('invoice');

        return $user !== null && $invoice instanceof Invoice && $user->canAccessInvoice($invoice);
    }
    /**
     * Quy tắc kiểm tra trạng thái (`draft`/`confirmed`) và ghi chú nội bộ.
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['draft', 'confirmed'])],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
