<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\RestaurantRequest;
use App\Models\Company;
use App\Models\Restaurant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller quản lý Chi nhánh / Nhà hàng (`restaurants`), tự động giới hạn trong phạm vi công ty của người dùng.
 */
final class RestaurantController extends Controller
{
    /**
     * Hiển thị danh sách chi nhánh thuộc công ty được phép truy cập kèm số lượng hóa đơn phát sinh.
     */
    public function index(Request $request): Response
    {
        $scopedCompanyId = $request->user()?->effectiveCompanyId();

        return Inertia::render('Restaurants/Index', [
            'restaurants' => Restaurant::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('company_id', $scopedCompanyId))
                ->with(['company:id,name', 'creator:id,name', 'updater:id,name'])
                ->withCount('invoices')
                ->orderBy('name')
                ->get(),
            'companies' => Company::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('id', $scopedCompanyId))
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    /**
     * Tạo mới một chi nhánh cho công ty mà người dùng có quyền quản lý.
     */
    public function store(RestaurantRequest $request): RedirectResponse
    {
        $data = $request->validated();
        abort_unless($request->user()?->canAccessCompany((int) $data['company_id']), 403);
        Restaurant::query()->create($data);
        return back()->with('success', 'Đã tạo chi nhánh.');
    }

    /**
     * Cập nhật thông tin chi nhánh (kiểm tra quyền trên cả chi nhánh cũ lẫn công ty đích).
     */
    public function update(RestaurantRequest $request, Restaurant $restaurant): RedirectResponse
    {
        abort_unless($request->user()?->canAccessRestaurant($restaurant), 403);
        $data = $request->validated();
        abort_unless($request->user()?->canAccessCompany((int) $data['company_id']), 403);
        $restaurant->update($data);
        return back()->with('success', 'Đã cập nhật chi nhánh.');
    }

    /**
     * Xóa chi nhánh nếu chi nhánh chưa phát sinh hóa đơn nào (kể cả hóa đơn trong thùng rác).
     */
    public function destroy(Request $request, Restaurant $restaurant): RedirectResponse
    {
        abort_unless($request->user()?->canAccessRestaurant($restaurant), 403);
        if ($restaurant->invoices()->withTrashed()->exists()) {
            throw ValidationException::withMessages(['restaurant' => 'Chi nhánh còn hóa đơn; không thể xóa.']);
        }
        $restaurant->delete();
        return back()->with('success', 'Đã xóa chi nhánh.');
    }
}
