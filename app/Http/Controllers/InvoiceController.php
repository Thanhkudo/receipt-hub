<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\InvoiceFilterRequest;
use App\Http\Requests\InvoiceUpdateRequest;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controller quản lý Hóa đơn: tra cứu/lọc phân trang, xem chi tiết, tải ảnh gốc bảo mật, cập nhật trạng thái/ghi chú và xóa mềm.
 */
final class InvoiceController extends Controller
{
    /**
     * Hiển thị danh sách hóa đơn phân trang có tìm kiếm/lọc và tự động giới hạn theo công ty của người dùng.
     */
    public function index(InvoiceFilterRequest $request): Response
    {
        // 1. Xác định phạm vi công ty, chi nhánh được phân công và phạm vi cá nhân (`own_only`)
        $data = $request->validated();
        $user = $request->user();
        $scopedCompanyId = $user?->effectiveCompanyId();
        $allowedRestaurantIds = $user?->allowedRestaurantIds();
        $onlyOwn = $user?->onlyOwnRecords() ?? false;
        $effectiveCompanyId = $scopedCompanyId !== null
            ? $scopedCompanyId
            : (isset($data['company_id']) ? (int) $data['company_id'] : null);
        $restaurantId = isset($data['restaurant_id']) ? (int) $data['restaurant_id'] : null;

        if ($scopedCompanyId !== null && $restaurantId !== null) {
            $belongs = Restaurant::query()
                ->where('id', $restaurantId)
                ->where('company_id', $scopedCompanyId)
                ->when($allowedRestaurantIds !== null, fn ($q) => $allowedRestaurantIds === [] ? $q->whereRaw('1 = 0') : $q->whereIn('id', $allowedRestaurantIds))
                ->exists();
            if (! $belongs) {
                $restaurantId = 0;
            }
        }

        // 2. Xây dựng truy vấn hóa đơn theo phạm vi dữ liệu 3 tầng và bộ lọc tìm kiếm
        $query = Invoice::query()->with(['restaurant:id,name,company_id', 'supplier:id,name', 'creator:id,name'])
            ->when($effectiveCompanyId !== null, fn ($q) => $q->whereHas('restaurant', fn ($r) => $r->where('company_id', $effectiveCompanyId)))
            ->when($allowedRestaurantIds !== null, fn ($q) => $allowedRestaurantIds === [] ? $q->whereRaw('1 = 0') : $q->whereIn('restaurant_id', $allowedRestaurantIds))
            ->when($onlyOwn && $user !== null, fn ($q) => $q->where('created_by', $user->id))
            ->when($restaurantId !== null, fn ($q) => $q->where('restaurant_id', $restaurantId))
            ->when($data['supplier_id'] ?? null, fn ($q, $id) => $q->where('supplier_id', $id));
        foreach (['type', 'status', 'is_taxable'] as $field) {
            if (isset($data[$field])) { $query->where($field, $data[$field]); }
        }
        if (! empty($data['supplier'])) { $query->where('supplier_name', 'like', '%'.$data['supplier'].'%'); }
        if (! empty($data['q'])) {
            $term = '%'.$data['q'].'%';
            $query->where(fn ($q) => $q->where('receipt_code', 'like', $term)
                ->orWhere('supplier_name', 'like', $term)
                ->orWhereHas('items', fn ($items) => $items->where('raw_name', 'like', $term)));
        }
        if (! empty($data['date_from'])) { $query->where('issued_at', '>=', CarbonImmutable::parse($data['date_from'])->startOfDay()); }
        if (! empty($data['date_to'])) { $query->where('issued_at', '<=', CarbonImmutable::parse($data['date_to'])->endOfDay()); }

        if ($scopedCompanyId !== null) {
            $data['company_id'] = $scopedCompanyId > 0 ? $scopedCompanyId : null;
        }

        // 3. Phân trang hóa đơn và trả về danh sách dropdown đã lọc theo phạm vi dữ liệu
        return Inertia::render('Invoices/Index', [
            'invoices' => $query->select(['id', 'restaurant_id', 'supplier_id', 'type', 'status', 'is_taxable', 'supplier_name', 'receipt_code', 'issued_at', 'currency', 'total_amount', 'payable_amount', 'has_math_warning', 'created_by'])->latest('id')->paginate(15)->withQueryString(),
            'filters' => $data,
            'companies' => Company::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('id', $scopedCompanyId))
                ->orderBy('name')->get(['id', 'name']),
            'restaurants' => Restaurant::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('company_id', $scopedCompanyId))
                ->when($allowedRestaurantIds !== null, fn ($q) => $allowedRestaurantIds === [] ? $q->whereRaw('1 = 0') : $q->whereIn('id', $allowedRestaurantIds))
                ->orderBy('name')->get(['id', 'company_id', 'name']),
        ]);
    }

    /**
     * Hiển thị chi tiết một hóa đơn (ảnh gốc, text gốc, JSON, danh sách mặt hàng, người tạo/cập nhật), ẩn thông tin AI nội bộ.
     */
    public function show(Request $request, Invoice $invoice): Response
    {
        abort_unless($request->user()?->canAccessInvoice($invoice), 403);

        $payload = $invoice->load(
            'restaurant.company',
            'supplier:id,name,tax_id,address',
            'items.product.category',
            'creator:id,name',
            'updater:id,name',
        )->toArray();
        $payload['scanned_by_ai'] = ! empty($payload['ai_provider']);
        unset($payload['ai_provider'], $payload['ai_model']);
        if (is_array($payload['json_params']['ai_meta'] ?? null)) {
            unset($payload['json_params']['ai_meta']['provider'], $payload['json_params']['ai_meta']['model']);
        }

        return Inertia::render('Invoices/Show', ['invoice' => $payload]);
    }

    /**
     * Trả về luồng ảnh gốc của hóa đơn từ thư mục private sau khi kiểm tra quyền truy cập theo công ty.
     */
    public function image(Request $request, Invoice $invoice): StreamedResponse
    {
        abort_unless($request->user()?->canAccessInvoice($invoice), 403);
        abort_unless(Storage::disk('local')->exists($invoice->image_path), 404);
        return Storage::disk('local')->response($invoice->image_path, null, ['Cache-Control' => 'private, max-age=3600, must-revalidate']);
    }

    /**
     * Cập nhật trạng thái (`draft`/`confirmed`) và ghi chú đối soát nội bộ cho hóa đơn.
     */
    public function update(InvoiceUpdateRequest $request, Invoice $invoice): RedirectResponse
    {
        abort_unless($request->user()?->canAccessInvoice($invoice), 403);
        $invoice->update($request->validated());
        return back()->with('success', 'Đã cập nhật hóa đơn.');
    }

    /**
     * Xóa mềm hóa đơn (chuyển vào thùng rác để loại khỏi các thống kê báo cáo).
     */
    public function destroy(Request $request, Invoice $invoice): RedirectResponse
    {
        abort_unless($request->user()?->canAccessInvoice($invoice), 403);
        $invoice->delete();
        return redirect()->route('invoices.index')->with('success', 'Đã chuyển hóa đơn vào thùng rác.');
    }
}
