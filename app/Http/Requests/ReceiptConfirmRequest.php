<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * FormRequest kiểm tra toàn bộ dữ liệu xác nhận lưu hóa đơn từ màn hình Đối soát (`POST /receipts/confirm`).
 */
final class ReceiptConfirmRequest extends FormRequest
{
    /**
     * Quyền sở hữu phiên quét và chi nhánh được kiểm tra trực tiếp trong ReceiptScanController::confirm().
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Quy tắc kiểm tra thông tin chung, mã Pos/Bed/Bon, tổng tiền, thanh toán và danh sách dòng mặt hàng.
     */
    public function rules(): array
    {
        return [
            'scan_id' => ['required', 'string'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'supplier_address' => ['nullable', 'string', 'max:255'],
            'supplier_tax_id' => ['nullable', 'string', 'max:100'],
            'receipt_code' => ['nullable', 'string', 'max:120'],
            'pos_terminal' => ['nullable', 'string', 'max:50'],
            'cashier_code' => ['nullable', 'string', 'max:50'],
            'bon_number' => ['nullable', 'string', 'max:50'],
            'issued_at' => ['nullable', 'date'],
            'currency' => ['required', 'string', 'size:3'],
            'is_taxable' => ['required', 'boolean'],
            'subtotal_net' => ['nullable', 'numeric'],
            'tax_total' => ['required', 'numeric'],
            'discount_amount' => ['required', 'numeric', 'min:0'],
            'discount_position' => ['nullable', 'in:before_total,after_total'],
            'total_amount' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'cash_given' => ['nullable', 'numeric', 'min:0'],
            'change_amount' => ['nullable', 'numeric'],
            'allow_duplicate' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.raw_name' => ['required', 'string', 'max:255'],
            'items.*.normalized_name' => ['required', 'string', 'max:255'],
            'items.*.category_name' => ['nullable', 'string', 'max:255'],
            'items.*.category_id' => ['nullable', 'integer', 'exists:product_categories,id'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.unit_price' => ['required', 'numeric'],
            'items.*.tax_code' => ['nullable', 'string', 'max:10'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'between:0,100'],
            'items.*.line_total' => ['required', 'numeric'],
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt rõ ràng kèm số thứ tự từng dòng hàng (`:position`).
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'scan_id.required' => 'Phiên quét hóa đơn không hợp lệ hoặc đã hết hạn. Vui lòng mở lại trang đối soát.',
            'supplier_id.exists' => 'Nhà cung cấp đã chọn không tồn tại.',
            'supplier_name.max' => 'Tên nhà cung cấp tối đa 255 ký tự.',
            'supplier_address.max' => 'Địa chỉ tối đa 255 ký tự.',
            'supplier_tax_id.max' => 'Mã số thuế tối đa 100 ký tự.',
            'receipt_code.max' => 'Mã hóa đơn tối đa 120 ký tự.',
            'pos_terminal.max' => 'Mã máy bán hàng (Pos) tối đa 50 ký tự.',
            'cashier_code.max' => 'Mã nhân viên (Bed) tối đa 50 ký tự.',
            'bon_number.max' => 'Số biên lai (Bon) tối đa 50 ký tự.',
            'issued_at.date' => 'Ngày giờ hóa đơn không đúng định dạng.',
            'currency.required' => 'Vui lòng nhập mã tiền tệ (VD: EUR, VND, USD).',
            'currency.size' => 'Mã tiền tệ phải gồm đúng 3 ký tự (VD: EUR, VND, USD).',
            'is_taxable.required' => 'Vui lòng xác nhận trạng thái thuế của hóa đơn.',
            'is_taxable.boolean' => 'Trạng thái thuế không hợp lệ.',
            'subtotal_net.numeric' => 'Tiền trước thuế phải là số hợp lệ.',
            'tax_total.required' => 'Vui lòng nhập tiền thuế (nhập 0 nếu không có thuế).',
            'tax_total.numeric' => 'Tiền thuế phải là số hợp lệ.',
            'discount_amount.required' => 'Vui lòng nhập số tiền giảm giá (nhập 0 nếu không giảm).',
            'discount_amount.numeric' => 'Số tiền giảm giá phải là số hợp lệ.',
            'discount_amount.min' => 'Số tiền giảm giá không được nhỏ hơn 0.',
            'discount_position.in' => 'Vị trí giảm giá trên bill không hợp lệ.',
            'total_amount.required' => 'Vui lòng nhập tổng tiền trên hóa đơn.',
            'total_amount.numeric' => 'Tổng tiền trên hóa đơn phải là số hợp lệ.',
            'total_amount.min' => 'Tổng tiền trên hóa đơn không được nhỏ hơn 0.',
            'cash_given.numeric' => 'Tiền khách đưa phải là số hợp lệ.',
            'cash_given.min' => 'Tiền khách đưa không được nhỏ hơn 0.',
            'change_amount.numeric' => 'Tiền thừa phải là số hợp lệ.',
            'items.required' => 'Hóa đơn cần có ít nhất 1 dòng mặt hàng.',
            'items.array' => 'Danh sách mặt hàng không hợp lệ.',
            'items.min' => 'Hóa đơn cần có ít nhất 1 dòng mặt hàng.',
            'items.max' => 'Hóa đơn vượt quá giới hạn tối đa 300 dòng mặt hàng.',
            'items.*.raw_name.required' => 'Dòng hàng #:position: Vui lòng nhập tên in trên bill.',
            'items.*.raw_name.max' => 'Dòng hàng #:position: Tên in trên bill tối đa 255 ký tự.',
            'items.*.normalized_name.required' => 'Dòng hàng #:position: Vui lòng nhập tên sản phẩm chuẩn hóa.',
            'items.*.normalized_name.max' => 'Dòng hàng #:position: Tên sản phẩm tối đa 255 ký tự.',
            'items.*.category_id.exists' => 'Dòng hàng #:position: Nhóm hàng đã chọn không tồn tại.',
            'items.*.product_id.exists' => 'Dòng hàng #:position: Sản phẩm đã chọn không tồn tại.',
            'items.*.quantity.required' => 'Dòng hàng #:position: Vui lòng nhập số lượng.',
            'items.*.quantity.integer' => 'Dòng hàng #:position: Số lượng phải là số nguyên.',
            'items.*.quantity.min' => 'Dòng hàng #:position: Số lượng phải lớn hơn hoặc bằng 1.',
            'items.*.unit.max' => 'Dòng hàng #:position: Đơn vị tối đa 30 ký tự.',
            'items.*.unit_price.required' => 'Dòng hàng #:position: Vui lòng nhập đơn giá.',
            'items.*.unit_price.numeric' => 'Dòng hàng #:position: Đơn giá phải là số hợp lệ.',
            'items.*.tax_rate.numeric' => 'Dòng hàng #:position: Thuế suất phải là số hợp lệ.',
            'items.*.tax_rate.between' => 'Dòng hàng #:position: Thuế suất phải nằm trong khoảng 0% đến 100%.',
            'items.*.line_total.required' => 'Dòng hàng #:position: Vui lòng nhập thành tiền.',
            'items.*.line_total.numeric' => 'Dòng hàng #:position: Thành tiền phải là số hợp lệ.',
        ];
    }
}
