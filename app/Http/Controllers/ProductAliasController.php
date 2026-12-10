<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AliasRequest;
use App\Models\Product;
use App\Models\ProductAlias;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Controller quản lý tên viết tắt trên bill (`product_aliases`) gắn với từng sản phẩm chuẩn.
 */
final class ProductAliasController extends Controller
{
    /**
     * Thêm một tên viết tắt mới cho sản phẩm (chuẩn hóa khóa tìm kiếm và kiểm tra trùng theo nhà cung cấp).
     */
    public function store(AliasRequest $request, Product $product): RedirectResponse
    {
        $data = $request->validated();
        $normalize = fn (string $value): string => mb_substr(mb_strtolower(trim(preg_replace('/\s+/u', ' ', Str::ascii($value)) ?? '')), 0, 190);
        $key = $normalize($data['raw_name']);
        $supplier = $data['supplier_name'] ?? null;
        $supplierKey = $normalize($supplier ?? '');
        if (ProductAlias::query()->where('normalized_key', $key)->where('supplier_key', $supplierKey)->exists()) {
            throw ValidationException::withMessages(['raw_name' => 'Alias đã tồn tại cho nhà cung cấp này.']);
        }
        $product->aliases()->create([
            'raw_name' => $data['raw_name'], 'normalized_key' => $key,
            'supplier_name' => $supplier, 'supplier_key' => $supplierKey,
        ]);
        return back()->with('success', 'Đã thêm alias.');
    }

    /**
     * Xóa một bản ghi alias khỏi sản phẩm.
     */
    public function destroy(ProductAlias $alias): RedirectResponse
    {
        $alias->delete();
        return back()->with('success', 'Đã xóa alias.');
    }
}
