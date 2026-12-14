<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ReportFilterRequest;
use App\Models\Company;
use App\Models\Restaurant;
use App\Services\Analytics\InvoiceAnalyticsService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller màn hình Báo cáo & Thống kê đa chiều (theo chi nhánh, nhà cung cấp, nhóm hàng, sản phẩm, thuế và xu hướng).
 */
final class ReportController extends Controller
{
    /**
     * Tổng hợp toàn bộ các bảng báo cáo theo bộ lọc, tiền tệ được chọn và phạm vi công ty của người dùng.
     */
    public function __invoke(ReportFilterRequest $request, InvoiceAnalyticsService $analytics): Response
    {
        $user = $request->user();
        $scopedCompanyId = $user?->effectiveCompanyId();
        $allowedRestaurantIds = $user?->allowedRestaurantIds();
        $currencySummaries = $analytics->currencySummaries($request->filters());
        $currencies = array_column($currencySummaries, 'currency');
        $selectedCurrency = strtoupper($request->validated('currency') ?? ($currencies[0] ?? 'EUR'));
        $filters = $request->filters($selectedCurrency);
        $hasData = $currencySummaries !== [];

        $responseFilters = [...$request->validated(), 'currency' => $selectedCurrency];
        if ($scopedCompanyId !== null) {
            $responseFilters['company_id'] = $scopedCompanyId > 0 ? $scopedCompanyId : null;
        }

        return Inertia::render('Reports', [
            'overview' => $hasData ? $analytics->overview($filters) : $analytics->emptyOverview(),
            'byRestaurant' => $hasData ? $analytics->byRestaurant($filters) : [],
            'bySupplier' => $hasData ? $analytics->bySupplier($filters) : [],
            'byCategory' => $hasData ? $analytics->byCategory($filters) : [],
            'byProduct' => $hasData ? $analytics->byProduct($filters) : [],
            'byTaxRate' => $hasData ? $analytics->byTaxRate($filters) : [],
            'trendDay' => $hasData ? $analytics->trend($filters, 'day') : [],
            'trendMonth' => $hasData ? $analytics->trend($filters, 'month') : [],
            'filters' => $responseFilters,
            'currencies' => $currencies,
            'currencySummaries' => $currencySummaries,
            'selectedCurrency' => $selectedCurrency,
            'companies' => Company::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('id', $scopedCompanyId))
                ->orderBy('name')->get(['id', 'name']),
            'restaurants' => Restaurant::query()
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('company_id', $scopedCompanyId))
                ->when($allowedRestaurantIds !== null, fn ($q) => $allowedRestaurantIds === [] ? $q->whereRaw('1 = 0') : $q->whereIn('id', $allowedRestaurantIds))
                ->orderBy('name')->get(['id', 'company_id', 'name']),
        ]);
    }
}
