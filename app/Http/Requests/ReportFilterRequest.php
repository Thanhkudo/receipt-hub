<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\DTOs\AnalyticsFilterData;
use App\Enums\InvoiceType;
use App\Models\Restaurant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FormRequest kiểm tra bộ lọc cho Dashboard & Báo cáo, đồng thời đóng gói thành AnalyticsFilterData đã ép phạm vi công ty.
 */
final class ReportFilterRequest extends FormRequest
{
    /**
     * Cho phép mọi người dùng đã đăng nhập xem báo cáo trong phạm vi công ty của mình.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Quy tắc kiểm tra khoảng ngày, công ty, chi nhánh, loại chứng từ, trạng thái thuế và mã tiền tệ.
     */
    public function rules(): array
    {
        return [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => array_values(array_filter(['nullable', 'date_format:Y-m-d', $this->filled('date_from') ? 'after_or_equal:date_from' : null])),
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'restaurant_id' => ['nullable', 'integer', 'exists:restaurants,id'],
            'type' => ['nullable', Rule::enum(InvoiceType::class)],
            'is_taxable' => ['nullable', Rule::in(['0', '1'])],
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt cho bộ lọc ngày báo cáo.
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

    /**
     * Tạo đối tượng AnalyticsFilterData đã ép cứng `company_id` và kiểm tra quyền chi nhánh đối với tài khoản thường.
     */
    public function filters(?string $currency = null): AnalyticsFilterData
    {
        // 1. Lấy tham số lọc đã validate từ request
        $data = $this->validated();
        $user = $this->user();

        $companyId = isset($data['company_id']) ? (int) $data['company_id'] : null;
        $restaurantId = isset($data['restaurant_id']) ? (int) $data['restaurant_id'] : null;
        $allowedRestaurantIds = null;
        $createdByUserId = null;

        // 2. Ép phạm vi công ty, danh sách chi nhánh được phân công và phạm vi cá nhân (`own_only`) cho tài khoản thường
        if ($user !== null && ! $user->isSuperadmin()) {
            $companyId = $user->effectiveCompanyId();
            $allowedRestaurantIds = $user->allowedRestaurantIds();
            $createdByUserId = $user->onlyOwnRecords() ? (int) $user->id : null;

            if ($restaurantId !== null) {
                $belongsToCompany = Restaurant::query()
                    ->where('id', $restaurantId)
                    ->where('company_id', $companyId)
                    ->when($allowedRestaurantIds !== null, fn ($q) => $allowedRestaurantIds === [] ? $q->whereRaw('1 = 0') : $q->whereIn('id', $allowedRestaurantIds))
                    ->exists();
                if (! $belongsToCompany) {
                    $restaurantId = 0;
                }
            }
        }

        // 3. Khởi tạo DTO lọc báo cáo chuẩn hóa
        return new AnalyticsFilterData(
            $data['date_from'] ?? null, $data['date_to'] ?? null,
            $companyId,
            $restaurantId,
            isset($data['type']) ? InvoiceType::from($data['type']) : null,
            isset($data['is_taxable']) ? $data['is_taxable'] === '1' : null,
            strtoupper($currency ?? $data['currency'] ?? 'EUR'),
            $allowedRestaurantIds,
            $createdByUserId,
        );
    }
}
