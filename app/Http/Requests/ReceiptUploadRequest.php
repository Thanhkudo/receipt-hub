<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\InvoiceType;
use App\Models\Restaurant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra quyền công ty/chi nhánh và tính hợp lệ của ảnh hóa đơn tải lên khi quét (`POST /receipts/scan`).
 */
final class ReceiptUploadRequest extends FormRequest
{
    /**
     * Chặn người dùng thường quét hộ công ty hoặc chi nhánh không thuộc công ty của mình.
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

        if ($this->filled('company_id') && ! $user->canAccessCompany((int) $this->input('company_id'))) {
            return false;
        }

        if ($this->filled('restaurant_id')) {
            $restaurant = Restaurant::query()->find((int) $this->input('restaurant_id'));
            if ($restaurant !== null && ! $user->canAccessRestaurant($restaurant)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tự động gán `company_id` theo tài khoản nhân viên nếu client không gửi lên.
     * Không xóa các bản quét tạm đang mở ở tab khác để hỗ trợ nhiều tab quét song song an toàn.
     */
    protected function prepareForValidation(): void
    {
        $user = $this->user();
        if ($user !== null && ! $user->isSuperadmin() && ! $this->filled('company_id') && $user->company_id !== null) {
            $this->merge(['company_id' => $user->company_id]);
        }
    }

    /**
     * Quy tắc kiểm tra công ty, chi nhánh thuộc công ty, loại chứng từ, ngôn ngữ và định dạng/dung lượng ảnh.
     */
    public function rules(): array
    {
        return [
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'restaurant_id' => ['required', 'integer', Rule::exists('restaurants', 'id')->where('company_id', $this->input('company_id'))],
            'type' => ['required', Rule::enum(InvoiceType::class)],
            'language' => ['nullable', Rule::in(['de', 'vi'])],
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.((int) config('vision.max_file_mb', 15) * 1024)],
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt rõ ràng cho mọi trường hợp tải ảnh quét thất bại.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $maxMb = (int) config('vision.max_file_mb', 15);

        return [
            'company_id.required' => 'Vui lòng chọn công ty trước khi quét hóa đơn.',
            'company_id.integer' => 'Thông tin công ty không hợp lệ.',
            'company_id.exists' => 'Công ty đã chọn không tồn tại trong hệ thống.',
            'restaurant_id.required' => 'Vui lòng chọn chi nhánh / nhà hàng phát sinh hóa đơn.',
            'restaurant_id.integer' => 'Thông tin chi nhánh không hợp lệ.',
            'restaurant_id.exists' => 'Chi nhánh đã chọn không thuộc công ty này hoặc không tồn tại.',
            'type.required' => 'Vui lòng chọn loại chứng từ (Mua vào hoặc Bán ra).',
            'type.*' => 'Loại chứng từ không hợp lệ (chỉ hỗ trợ Mua vào hoặc Bán ra).',
            'language.in' => 'Ngôn ngữ hóa đơn không hợp lệ (chỉ hỗ trợ Tiếng Đức, Tiếng Việt hoặc Tự động).',
            'image.required' => 'Vui lòng chụp hoặc tải lên ảnh hóa đơn.',
            'image.file' => 'Tệp tải lên không hợp lệ. Vui lòng chọn lại ảnh hóa đơn.',
            'image.uploaded' => "Không tải được ảnh lên máy chủ (ảnh có thể quá lớn hoặc mạng bị gián đoạn). Vui lòng thử lại với ảnh nhỏ hơn {$maxMb} MB.",
            'image.mimes' => 'Định dạng ảnh không được hỗ trợ. Vui lòng chọn ảnh JPG, PNG hoặc WebP.',
            'image.max' => "Dung lượng ảnh vượt quá giới hạn tối đa {$maxMb} MB. Vui lòng nén ảnh hoặc chụp lại.",
        ];
    }
}
