<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ProductRequest;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller quản lý Sản phẩm / Món ăn chuẩn hóa (`products`) cùng danh sách tên viết tắt (aliases).
 */
final class ProductController extends Controller
{
    /**
     * Hiển thị danh sách sản phẩm phân trang (lọc theo nhóm hàng/nguồn tạo) và đếm số dòng bill thuộc công ty của người dùng.
     */
    public function index(Request $request): Response
    {
        $categoryId = $request->query('category_id');
        $auto = $request->query('auto');
        $scopedCompanyId = $request->user()?->effectiveCompanyId();
        $products = Product::query()->with(['category:id,name', 'aliases:id,product_id,raw_name,supplier_name'])
            ->withCount(['invoiceItems' => function ($query) use ($scopedCompanyId): void {
                if ($scopedCompanyId !== null) {
                    $query->whereHas('invoice.restaurant', fn ($r) => $r->where('company_id', $scopedCompanyId));
                }
            }])
            ->when(is_numeric($categoryId), fn ($q) => $q->where('category_id', $categoryId))
            ->when(in_array($auto, ['0', '1'], true), fn ($q) => $q->where('is_auto_created', $auto === '1'))
            ->orderBy('name')->paginate(20)->withQueryString();
        return Inertia::render('Catalog/Products', [
            'products' => $products,
            'categories' => ProductCategory::query()->orderBy('name')->get(['id', 'name']),
            'filters' => ['category_id' => $categoryId, 'auto' => $auto],
        ]);
    }

    /**
     * Tạo mới một sản phẩm chuẩn thủ công.
     */
    public function store(ProductRequest $request): RedirectResponse
    {
        Product::query()->create($request->validated() + ['is_auto_created' => false]);
        return back()->with('success', 'Đã tạo sản phẩm.');
    }

    /**
     * Cập nhật thông tin sản phẩm chuẩn.
     */
    public function update(ProductRequest $request, Product $product): RedirectResponse
    {
        $product->update($request->validated());
        return back()->with('success', 'Đã cập nhật sản phẩm.');
    }

    /**
     * Xóa sản phẩm nếu sản phẩm chưa từng xuất hiện trong dòng hóa đơn nào.
     */
    public function destroy(Product $product): RedirectResponse
    {
        if ($product->invoiceItems()->exists()) {
            throw ValidationException::withMessages(['product' => 'Sản phẩm đã có trong hóa đơn; không thể xóa.']);
        }
        $product->delete();
        return back()->with('success', 'Đã xóa sản phẩm.');
    }
}
