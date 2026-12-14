<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ReportFilterRequest;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Restaurant;
use App\Services\Analytics\InvoiceAnalyticsService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller màn hình Tổng quan tài chính (Dashboard): hiển thị KPI, xu hướng theo ngày, đa tiền tệ và các hóa đơn gần đây.
 */
final class DashboardController extends Controller
{
    /**
     * Tổng hợp dữ liệu tổng quan theo bộ lọc và phạm vi công ty của người dùng đang đăng nhập.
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

        $recent = $hasData
            ? Invoice::query()->with('restaurant:id,name,company_id')
                ->where('status', 'confirmed')
                ->where('currency', $selectedCurrency)
                ->when($filters->companyId !== null, fn ($q) => $q->whereHas('restaurant', fn ($r) => $r->where('company_id', $filters->companyId)))
                ->when($filters->allowedRestaurantIds !== null, fn ($q) => $filters->allowedRestaurantIds === [] ? $q->whereRaw('1 = 0') : $q->whereIn('restaurant_id', $filters->allowedRestaurantIds))
                ->when($filters->createdByUserId !== null, fn ($q) => $q->where('created_by', $filters->createdByUserId))
                ->when($filters->restaurantId !== null, fn ($q) => $q->where('restaurant_id', $filters->restaurantId))
                ->when($filters->type, fn ($q, $type) => $q->where('type', $type))
                ->when($filters->isTaxable !== null, fn ($q) => $q->where('is_taxable', $filters->isTaxable))
                ->when($filters->dateFrom, fn ($q, $date) => $q->where('issued_at', '>=', $date))
                ->when($filters->dateTo, fn ($q, $date) => $q->where('issued_at', '<=', $date))
                ->latest('id')->limit(6)->get(['id', 'restaurant_id', 'type', 'status', 'supplier_name', 'receipt_code', 'issued_at', 'currency', 'total_amount', 'payable_amount', 'is_taxable'])
            : [];

        $responseFilters = [...$request->validated(), 'currency' => $selectedCurrency];
        if ($scopedCompanyId !== null) {
            $responseFilters['company_id'] = $scopedCompanyId > 0 ? $scopedCompanyId : null;
        }

        return Inertia::render('Dashboard', [
            'overview' => $hasData ? $analytics->overview($filters) : $analytics->emptyOverview(),
            'trend' => $hasData ? $analytics->trend($filters, 'day') : [],
            'recent' => $recent,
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
