<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SupplierRequest;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller quản lý Nhà cung cấp (`suppliers`) cho các hóa đơn Mua vào.
 */
final class SupplierController extends Controller
{
    /**
     * Hiển thị danh sách nhà cung cấp phân trang có tìm kiếm, lọc nguồn tạo và đếm hóa đơn thuộc công ty của người dùng.
     */
    public function index(Request $request): Response
    {
        $auto = $request->query('auto');
        $q = trim((string) $request->query('q', ''));
        $user = $request->user();
        $scopedCompanyId = $user?->effectiveCompanyId();
        $allowedRestaurantIds = $user?->allowedRestaurantIds();
        $onlyOwn = $user?->onlyOwnRecords() ?? false;
        $suppliers = Supplier::query()
            ->withCount(['invoices' => function ($query) use ($scopedCompanyId, $allowedRestaurantIds, $onlyOwn, $user): void {
                if ($scopedCompanyId !== null) {
                    $query->whereHas('restaurant', fn ($r) => $r->where('company_id', $scopedCompanyId));
                }
                if ($allowedRestaurantIds !== null) {
                    $allowedRestaurantIds === []
                        ? $query->whereRaw('1 = 0')
                        : $query->whereIn('restaurant_id', $allowedRestaurantIds);
                }
                if ($onlyOwn && $user !== null) {
                    $query->where('created_by', $user->id);
                }
            }])
            ->when(in_array($auto, ['0', '1'], true), fn ($query) => $query->where('is_auto_created', $auto === '1'))
            ->when($q !== '', fn ($query) => $query->where(function ($sub) use ($q): void {
                $term = '%'.$q.'%';
                $sub->where('name', 'like', $term)
                    ->orWhere('tax_id', 'like', $term)
                    ->orWhere('address', 'like', $term);
            }))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Catalog/Suppliers', [
            'suppliers' => $suppliers,
            'filters' => ['auto' => $auto, 'q' => $q],
        ]);
    }

    /**
     * Tạo mới một nhà cung cấp thủ công kèm mã số thuế chuẩn hóa.
     */
    public function store(SupplierRequest $request): RedirectResponse
    {
        $data = $request->validated();
        Supplier::query()->create($data + [
            'normalized_tax_id' => Supplier::normalizeTaxId($data['tax_id'] ?? null),
            'is_auto_created' => false,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return back()->with('success', 'Đã tạo nhà cung cấp.');
    }

    /**
     * Cập nhật thông tin nhà cung cấp và đồng bộ lại `normalized_tax_id`.
     */
    public function update(SupplierRequest $request, Supplier $supplier): RedirectResponse
    {
        $data = $request->validated();
        $supplier->update($data + [
            'normalized_tax_id' => Supplier::normalizeTaxId($data['tax_id'] ?? null),
        ]);

        return back()->with('success', 'Đã cập nhật nhà cung cấp.');
    }

    /**
     * Xóa nhà cung cấp nếu chưa có hóa đơn nào tham chiếu tới.
     */
    public function destroy(Supplier $supplier): RedirectResponse
    {
        if ($supplier->invoices()->withTrashed()->exists()) {
            throw ValidationException::withMessages(['supplier' => 'Nhà cung cấp đã có hóa đơn; không thể xóa.']);
        }
        $supplier->delete();

        return back()->with('success', 'Đã xóa nhà cung cấp.');
    }
}
