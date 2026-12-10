<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CategoryRequest;
use App\Models\ProductCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller quản lý Nhóm hàng hóa / Nhóm món ăn (`product_categories`).
 */
final class ProductCategoryController extends Controller
{
    /**
     * Hiển thị danh sách nhóm hàng kèm số lượng sản phẩm và bộ lọc nguồn tạo (AI tự tạo / thủ công).
     */
    public function index(Request $request): Response
    {
        $auto = $request->query('auto');
        $categories = ProductCategory::query()->withCount('products')
            ->when(in_array($auto, ['0', '1'], true), fn ($q) => $q->where('is_auto_created', $auto === '1'))
            ->orderBy('name')->get();
        return Inertia::render('Catalog/Categories', ['categories' => $categories, 'filters' => ['auto' => $auto]]);
    }

    /**
     * Tạo mới một nhóm hàng thủ công.
     */
    public function store(CategoryRequest $request): RedirectResponse
    {
        ProductCategory::query()->create($request->validated() + ['is_auto_created' => false]);
        return back()->with('success', 'Đã tạo danh mục.');
    }

    /**
     * Cập nhật thông tin nhóm hàng hiện có.
     */
    public function update(CategoryRequest $request, ProductCategory $category): RedirectResponse
    {
        $category->update($request->validated());
        return back()->with('success', 'Đã cập nhật danh mục.');
    }

    /**
     * Xóa nhóm hàng nếu chưa có sản phẩm nào trực thuộc.
     */
    public function destroy(ProductCategory $category): RedirectResponse
    {
        if ($category->products()->exists()) {
            throw ValidationException::withMessages(['category' => 'Danh mục còn sản phẩm; không thể xóa.']);
        }
        $category->delete();
        return back()->with('success', 'Đã xóa danh mục.');
    }
}
