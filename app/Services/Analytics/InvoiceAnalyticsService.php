<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTOs\AnalyticsFilterData;
use App\Support\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Dịch vụ tổng hợp & phân tích dữ liệu tài chính từ các hóa đơn đã xác nhận (status = confirmed, chưa xóa mềm).
 */
final class InvoiceAnalyticsService
{
    /**
     * Thống kê tổng quan mua/bán theo từng loại tiền tệ (không lọc theo 1 tiền tệ đơn lẻ) để hiển thị bộ chuyển đổi tiền tệ.
     */
    public function currencySummaries(AnalyticsFilterData $filters): array
    {
        return $this->invoices($filters, false)
            ->selectRaw("i.currency, COUNT(*) AS invoice_count, MAX(i.id) AS latest_id,
                COALESCE(SUM(CASE WHEN i.type = 'buy' THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS buy_total,
                COALESCE(SUM(CASE WHEN i.type = 'sell' THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS sell_total")
            ->groupBy('i.currency')->orderByDesc('latest_id')->get()
            ->map(fn ($row): array => [
                'currency' => $row->currency,
                'invoice_count' => (int) $row->invoice_count,
                'buy_total' => Decimal::normalize($row->buy_total),
                'sell_total' => Decimal::normalize($row->sell_total),
            ])->all();
    }

    /**
     * Trả về cấu trúc số liệu tổng quan rỗng (0 đồng) khi bộ lọc không có hóa đơn nào khớp.
     */
    public function emptyOverview(): array
    {
        return [
            'invoice_count' => 0,
            'buy_total' => '0.00',
            'sell_total' => '0.00',
            'net_total' => '0.00',
            'tax_total' => '0.00',
            'taxable_count' => 0,
            'non_taxable_count' => 0,
            'taxable_total' => '0.00',
            'non_taxable_total' => '0.00',
        ];
    }

    /**
     * Tính các chỉ số KPI tổng quan: tổng mua, tổng bán, chênh lệch, tổng thuế và số lượng bill có/không thuế.
     */
    public function overview(AnalyticsFilterData $filters): array
    {
        $row = $this->invoices($filters)->selectRaw(
            "COUNT(*) AS invoice_count,
             COALESCE(SUM(CASE WHEN i.type = 'buy' THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS buy_total,
             COALESCE(SUM(CASE WHEN i.type = 'sell' THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS sell_total,
             COALESCE(SUM(i.tax_total), 0) AS tax_total,
             COALESCE(SUM(CASE WHEN i.is_taxable = 1 THEN 1 ELSE 0 END), 0) AS taxable_count,
             COALESCE(SUM(CASE WHEN i.is_taxable = 0 THEN 1 ELSE 0 END), 0) AS non_taxable_count,
             COALESCE(SUM(CASE WHEN i.is_taxable = 1 THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS taxable_total,
             COALESCE(SUM(CASE WHEN i.is_taxable = 0 THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS non_taxable_total"
        )->first();
        $buy = Decimal::cents($row->buy_total);
        $sell = Decimal::cents($row->sell_total);

        return [
            'invoice_count' => (int) $row->invoice_count,
            'buy_total' => Decimal::fromCents($buy), 'sell_total' => Decimal::fromCents($sell),
            'net_total' => Decimal::fromCents($sell - $buy),
            'tax_total' => Decimal::normalize($row->tax_total),
            'taxable_count' => (int) $row->taxable_count, 'non_taxable_count' => (int) $row->non_taxable_count,
            'taxable_total' => Decimal::normalize($row->taxable_total),
            'non_taxable_total' => Decimal::normalize($row->non_taxable_total),
        ];
    }

    /**
     * Tổng hợp doanh thu bán ra, chi phí mua vào và chênh lệch theo từng chi nhánh / nhà hàng.
     */
    public function byRestaurant(AnalyticsFilterData $filters): array
    {
        return $this->invoices($filters)->join('companies AS c', 'c.id', '=', 'r.company_id')
            ->selectRaw("r.id AS restaurant_id, r.name AS restaurant_name, r.address, c.id AS company_id, c.name AS company_name,
                COUNT(*) AS invoice_count,
                COALESCE(SUM(CASE WHEN i.type = 'buy' THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS buy_total,
                COALESCE(SUM(CASE WHEN i.type = 'sell' THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS sell_total,
                COALESCE(SUM(CASE WHEN i.is_taxable = 1 THEN 1 ELSE 0 END), 0) AS taxable_count,
                COALESCE(SUM(CASE WHEN i.is_taxable = 0 THEN 1 ELSE 0 END), 0) AS non_taxable_count")
            ->groupBy('r.id', 'r.name', 'r.address', 'c.id', 'c.name')->orderBy('r.name')
            ->get()->map(function ($row): array {
                $buy = Decimal::cents($row->buy_total);
                $sell = Decimal::cents($row->sell_total);

                return [
                    'restaurant_id' => $row->restaurant_id, 'restaurant_name' => $row->restaurant_name,
                    'address' => $row->address, 'company_id' => $row->company_id, 'company_name' => $row->company_name,
                    'invoice_count' => (int) $row->invoice_count, 'buy_total' => Decimal::fromCents($buy),
                    'sell_total' => Decimal::fromCents($sell), 'net_total' => Decimal::fromCents($sell - $buy),
                    'taxable_count' => (int) $row->taxable_count, 'non_taxable_count' => (int) $row->non_taxable_count,
                ];
            })->all();
    }

    /**
     * Tổng hợp số lượng, giá trị mua/bán và tỷ trọng phần trăm theo từng nhóm hàng hóa / món ăn.
     */
    public function byCategory(AnalyticsFilterData $filters): array
    {
        // 1. Tổng hợp số lượng và giá trị mua/bán theo từng nhóm sản phẩm
        $query = $this->items($filters)->join('products AS p', 'p.id', '=', 'ii.product_id')
            ->join('product_categories AS pc', 'pc.id', '=', 'p.category_id');
        $rows = $query->selectRaw("pc.id AS category_id, pc.name AS category_name, pc.slug,
                COALESCE(SUM(ii.quantity), 0) AS quantity,
                COALESCE(SUM(CASE WHEN i.type = 'buy' THEN ii.line_total ELSE 0 END), 0) AS buy_total,
                COALESCE(SUM(CASE WHEN i.type = 'sell' THEN ii.line_total ELSE 0 END), 0) AS sell_total")
            ->groupBy('pc.id', 'pc.name', 'pc.slug')->orderBy('pc.name')->get();

        // 2. Tính tổng doanh số toàn bộ nhóm (theo cent) để chia tỷ trọng phần trăm chính xác
        $grand = 0;
        foreach ($rows as $row) {
            $grand += Decimal::cents($row->buy_total) + Decimal::cents($row->sell_total);
        }

        // 3. Định dạng lại kết quả trả về cho bảng báo cáo
        return $rows->map(fn ($row): array => [
            'category_id' => $row->category_id, 'category_name' => $row->category_name, 'slug' => $row->slug,
            'quantity' => Decimal::normalize($row->quantity, 3),
            'buy_total' => Decimal::normalize($row->buy_total), 'sell_total' => Decimal::normalize($row->sell_total),
            'share_percent' => $grand === 0 ? 0.0 : round((Decimal::cents($row->buy_total) + Decimal::cents($row->sell_total)) / $grand * 100, 2),
        ])->all();
    }

    /**
     * Thống kê top sản phẩm / món ăn theo tổng giá trị, kèm số lượng và đơn giá trung bình.
     */
    public function byProduct(AnalyticsFilterData $filters, int $limit = 50): array
    {
        return $this->items($filters)->join('products AS p', 'p.id', '=', 'ii.product_id')
            ->join('product_categories AS pc', 'pc.id', '=', 'p.category_id')
            ->selectRaw("p.id AS product_id, p.name AS product_name, pc.name AS category_name,
                COALESCE(SUM(ii.quantity), 0) AS quantity,
                COALESCE(SUM(ii.line_total), 0) AS gross_total,
                COALESCE(SUM(CASE WHEN i.type = 'buy' THEN ii.line_total ELSE 0 END), 0) AS buy_total,
                COALESCE(SUM(CASE WHEN i.type = 'sell' THEN ii.line_total ELSE 0 END), 0) AS sell_total,
                CASE WHEN SUM(ii.quantity) = 0 THEN 0 ELSE SUM(ii.line_total) / SUM(ii.quantity) END AS average_unit_price")
            ->groupBy('p.id', 'p.name', 'pc.name')->orderByDesc('gross_total')->limit($limit)
            ->get()->map(fn ($row): array => [
                'product_id' => $row->product_id, 'product_name' => $row->product_name,
                'category_name' => $row->category_name, 'quantity' => Decimal::normalize($row->quantity, 3),
                'average_unit_price' => Decimal::normalize($row->average_unit_price),
                'buy_total' => Decimal::normalize($row->buy_total), 'sell_total' => Decimal::normalize($row->sell_total),
                'gross_total' => Decimal::normalize($row->gross_total),
            ])->all();
    }

    /**
     * Thống kê số lượng hóa đơn và tổng giá trị dòng hàng theo từng mức thuế suất (%).
     */
    public function byTaxRate(AnalyticsFilterData $filters): array
    {
        return $this->items($filters)->whereNotNull('ii.tax_rate')
            ->selectRaw('ii.tax_rate, COUNT(DISTINCT i.id) AS invoice_count, COALESCE(SUM(ii.line_total), 0) AS gross_total')
            ->groupBy('ii.tax_rate')->orderBy('ii.tax_rate')->get()
            ->map(fn ($row): array => [
                'tax_rate' => Decimal::normalize($row->tax_rate), 'invoice_count' => (int) $row->invoice_count,
                'gross_total' => Decimal::normalize($row->gross_total),
            ])->all();
    }

    /**
     * Tổng hợp tổng chi và số hóa đơn Mua vào (buy) theo từng nhà cung cấp.
     */
    public function bySupplier(AnalyticsFilterData $filters, int $limit = 50): array
    {
        $rows = $this->invoices($filters)
            ->where('i.type', 'buy')
            ->leftJoin('suppliers AS s', 's.id', '=', 'i.supplier_id')
            ->selectRaw("s.id AS supplier_id,
                COALESCE(s.name, i.supplier_name, 'Chưa rõ') AS supplier_name,
                COALESCE(s.tax_id, i.supplier_tax_id) AS tax_id,
                COUNT(*) AS invoice_count,
                COALESCE(SUM(COALESCE(i.payable_amount, i.total_amount)), 0) AS buy_total")
            ->groupByRaw("s.id, COALESCE(s.name, i.supplier_name, 'Chưa rõ'), COALESCE(s.tax_id, i.supplier_tax_id)")
            ->orderByDesc('buy_total')
            ->limit($limit)
            ->get();

        return $rows->map(fn ($row): array => [
            'supplier_id' => $row->supplier_id,
            'supplier_name' => $row->supplier_name,
            'tax_id' => $row->tax_id,
            'invoice_count' => (int) $row->invoice_count,
            'buy_total' => Decimal::normalize($row->buy_total),
        ])->all();
    }

    /**
     * Tổng hợp xu hướng mua vào, bán ra và chênh lệch theo từng ngày ('day') hoặc từng tháng ('month').
     */
    public function trend(AnalyticsFilterData $filters, string $period = 'day'): array
    {
        if (! in_array($period, ['day', 'month'], true)) {
            throw new InvalidArgumentException('Invalid trend period.');
        }
        $length = $period === 'month' ? 7 : 10;

        return $this->invoices($filters)->selectRaw("SUBSTR(i.issued_at, 1, {$length}) AS period,
                COALESCE(SUM(CASE WHEN i.type = 'buy' THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS buy_total,
                COALESCE(SUM(CASE WHEN i.type = 'sell' THEN COALESCE(i.payable_amount, i.total_amount) ELSE 0 END), 0) AS sell_total")
            ->whereNotNull('i.issued_at')->groupBy('period')->orderBy('period')->get()
            ->map(fn ($row): array => [
                'period' => $row->period, 'buy_total' => Decimal::normalize($row->buy_total),
                'sell_total' => Decimal::normalize($row->sell_total),
                'net_total' => Decimal::fromCents(Decimal::cents($row->sell_total) - Decimal::cents($row->buy_total)),
            ])->all();
    }

    /**
     * Khởi tạo query cơ sở trên bảng invoices nối với restaurants và áp dụng toàn bộ điều kiện lọc.
     */
    private function invoices(AnalyticsFilterData $filters, bool $applyCurrency = true): Builder
    {
        // 1. Chỉ lấy hóa đơn đã xác nhận và chưa bị xóa mềm
        $query = DB::table('invoices AS i')->join('restaurants AS r', 'r.id', '=', 'i.restaurant_id')
            ->where('i.status', 'confirmed')->whereNull('i.deleted_at');

        // 2. Áp dụng từng tiêu chí lọc tùy chọn (tiền tệ, thời gian, công ty, chi nhánh, loại bill, thuế)
        if ($applyCurrency) {
            $query->where('i.currency', $filters->currency);
        }
        if ($filters->dateFrom !== null) {
            $query->where('i.issued_at', '>=', $filters->dateFrom);
        }
        if ($filters->dateTo !== null) {
            $query->where('i.issued_at', '<=', $filters->dateTo);
        }
        if ($filters->companyId !== null) {
            $query->where('r.company_id', $filters->companyId);
        }
        if ($filters->allowedRestaurantIds !== null) {
            if ($filters->allowedRestaurantIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('i.restaurant_id', $filters->allowedRestaurantIds);
            }
        }
        if ($filters->restaurantId !== null) {
            $query->where('r.id', $filters->restaurantId);
        }
        if ($filters->createdByUserId !== null) {
            $query->where('i.created_by', $filters->createdByUserId);
        }
        if ($filters->type !== null) {
            $query->where('i.type', $filters->type->value);
        }
        if ($filters->isTaxable !== null) {
            $query->where('i.is_taxable', $filters->isTaxable);
        }

        return $query;
    }

    /**
     * Mở rộng query hóa đơn cơ sở bằng phép nối tới bảng invoice_items cho các báo cáo cấp dòng hàng.
     */
    private function items(AnalyticsFilterData $filters): Builder
    {
        return $this->invoices($filters)->join('invoice_items AS ii', 'ii.invoice_id', '=', 'i.id');
    }
}
