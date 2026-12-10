<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CompanyRequest;
use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller quản lý danh sách Công ty (phân quyền theo công ty chủ quản; chỉ quản trị toàn hệ thống mới được tạo/xóa công ty).
 */
final class CompanyController extends Controller
{
    /**
     * Hiển thị danh sách công ty trong phạm vi quyền truy cập của người dùng kèm số lượng chi nhánh.
     */
    public function index(Request $request): Response
    {
        $scopedCompanyId = $request->user()?->effectiveCompanyId();

        return Inertia::render('Companies/Index', [
            'companies' => Company::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('id', $scopedCompanyId))
                ->with(['creator:id,name', 'updater:id,name'])
                ->withCount('restaurants')
                ->orderBy('name')
                ->get(),
        ]);
    }

    /**
     * Tạo mới một công ty (chỉ dành cho tài khoản có toàn quyền hệ thống).
     */
    public function store(CompanyRequest $request): RedirectResponse
    {
        abort_unless($request->user()?->isSuperadmin(), 403);
        Company::query()->create($request->validated());
        return back()->with('success', 'Đã tạo công ty.');
    }

    /**
     * Cập nhật thông tin công ty thuộc phạm vi được phép truy cập.
     */
    public function update(CompanyRequest $request, Company $company): RedirectResponse
    {
        abort_unless($request->user()?->canAccessCompany($company->id), 403);
        $company->update($request->validated());
        return back()->with('success', 'Đã cập nhật công ty.');
    }

    /**
     * Xóa công ty nếu công ty không còn chi nhánh trực thuộc (chỉ dành cho tài khoản quản trị toàn hệ thống).
     */
    public function destroy(Request $request, Company $company): RedirectResponse
    {
        abort_unless($request->user()?->isSuperadmin(), 403);
        if ($company->restaurants()->exists()) {
            throw ValidationException::withMessages(['company' => 'Công ty còn chi nhánh; hãy xử lý chi nhánh trước.']);
        }
        $company->delete();
        return back()->with('success', 'Đã xóa công ty.');
    }
}
