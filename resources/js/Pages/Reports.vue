<script setup>
/**
 * Trang Báo cáo & Thống kê đa chiều: theo dõi xu hướng ngày/tháng và phân tích chi tiết
 * theo chi nhánh, nhà cung cấp, nhóm hàng, sản phẩm và mức thuế kèm thanh tỷ trọng & tìm nhanh tại chỗ.
 */
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../Layouts/AppLayout.vue';
import FilterBar from '../Components/FilterBar.vue';
import MetricCard from '../Components/MetricCard.vue';
import TrendChart from '../Components/TrendChart.vue';
import CurrencySummary from '../Components/CurrencySummary.vue';
import { money, number } from '../lib/format';
import { usePermissions } from '../lib/permissions';

const props = defineProps({
  overview: Object,
  byRestaurant: Array,
  bySupplier: { type: Array, default: () => [] },
  byCategory: Array,
  byProduct: Array,
  byTaxRate: Array,
  trendDay: Array,
  trendMonth: Array,
  filters: Object,
  companies: Array,
  restaurants: Array,
  currencies: Array,
  currencySummaries: Array,
  selectedCurrency: String,
});

/** Định dạng số tiền theo loại tiền tệ đang xem trên Báo cáo. */
const formatMoney = (value) => money(value, props.selectedCurrency);

const tab = ref('restaurant');
const period = ref('day');
const tableSearch = ref('');

const tabs = computed(() => [
  { id: 'restaurant', label: 'Chi nhánh', count: props.byRestaurant?.length || 0 },
  { id: 'supplier', label: 'Nhà cung cấp', count: props.bySupplier?.length || 0 },
  { id: 'category', label: 'Nhóm hàng', count: props.byCategory?.length || 0 },
  { id: 'product', label: 'Sản phẩm', count: props.byProduct?.length || 0 },
  { id: 'tax', label: 'Theo thuế', count: props.byTaxRate?.length || 0 },
]);

/** Lọc nhanh tức thì danh sách đang mở theo từ khóa người dùng gõ. */
const keyword = computed(() => tableSearch.value.trim().toLowerCase());
const filteredRestaurants = computed(() => !keyword.value ? props.byRestaurant : props.byRestaurant.filter((r) => `${r.restaurant_name} ${r.company_name} ${r.address || ''}`.toLowerCase().includes(keyword.value)));
const filteredSuppliers = computed(() => !keyword.value ? props.bySupplier : props.bySupplier.filter((r) => `${r.supplier_name} ${r.tax_id || ''}`.toLowerCase().includes(keyword.value)));
const filteredCategories = computed(() => !keyword.value ? props.byCategory : props.byCategory.filter((r) => String(r.category_name || '').toLowerCase().includes(keyword.value)));
const filteredProducts = computed(() => !keyword.value ? props.byProduct : props.byProduct.filter((r) => `${r.product_name} ${r.category_name || ''}`.toLowerCase().includes(keyword.value)));

/** Mức trần để vẽ thanh tỷ trọng trực quan cho Nhà cung cấp và Sản phẩm. */
const maxSupplierSpend = computed(() => Math.max(1, ...props.bySupplier.map((r) => Number(r.buy_total || 0))));
const maxProductVolume = computed(() => Math.max(1, ...props.byProduct.map((r) => Number(r.buy_total || 0) + Number(r.sell_total || 0))));

const isCurrentTabEmpty = computed(() => {
  if (tab.value === 'restaurant') return !filteredRestaurants.value.length;
  if (tab.value === 'supplier') return !filteredSuppliers.value.length;
  if (tab.value === 'category') return !filteredCategories.value.length;
  if (tab.value === 'product') return !filteredProducts.value.length;
  return false;
});

const { can } = usePermissions();

function drilldownInvoices(params) {
  if (!can('invoices.view')) return;
  router.get('/invoices', params);
}
</script>

<template>
  <Head title="Báo cáo" />
  <AppLayout title="Báo cáo & thống kê" subtitle="Phân tích hiệu quả từng chi nhánh, nhà cung cấp, nhóm hàng, sản phẩm và mức thuế.">
    <template #actions>
      <Link v-if="can('invoices.view')" href="/invoices" class="btn-soft">Xem hóa đơn</Link>
      <Link v-if="can('receipts.scan')" href="/receipts/scan" class="btn-primary">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>
        Quét bill mới
      </Link>
    </template>

    <FilterBar target="/reports" :initial="filters" :companies="companies" :restaurants="restaurants" :currencies="currencies" />
    <div class="mt-5">
      <CurrencySummary :rows="currencySummaries" :selected-currency="selectedCurrency" :filters="filters" target="/reports" />
    </div>

    <div class="mt-4 grid grid-cols-2 gap-2.5 sm:mt-5 sm:gap-4 xl:grid-cols-4">
      <MetricCard label="Bán ra" :value="formatMoney(overview.sell_total)" note="Tiền thực thu từ bill đã xác nhận" tone="green" icon="sell" />
      <MetricCard label="Mua vào" :value="formatMoney(overview.buy_total)" note="Tiền thực chi từ bill đã xác nhận" tone="amber" icon="buy" />
      <MetricCard label="Chênh lệch" :value="formatMoney(overview.net_total)" note="Bán ra − mua vào" tone="teal" icon="net" />
      <MetricCard label="Tổng thuế" :value="formatMoney(overview.tax_total)" :note="`${overview.invoice_count} hóa đơn trong bộ lọc`" tone="slate" icon="tax" />
    </div>

    <section class="panel mt-5 p-5 lg:p-6">
      <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="section-title">Xu hướng mua và bán</h2>
          <p class="mt-1 text-xs muted">Chuyển nhanh giữa xem theo ngày hoặc theo tháng, di chuột để xem số liệu từng mốc</p>
        </div>
        <div class="inline-flex rounded-xl border border-line bg-surface-soft p-1 text-xs font-bold">
          <button
            type="button"
            :class="period === 'day' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted hover:text-ink'"
            class="rounded-lg px-3.5 py-1.5 transition"
            @click="period = 'day'"
          >
            Theo ngày
          </button>
          <button
            type="button"
            :class="period === 'month' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted hover:text-ink'"
            class="rounded-lg px-3.5 py-1.5 transition"
            @click="period = 'month'"
          >
            Theo tháng
          </button>
        </div>
      </div>
      <TrendChart :rows="period === 'day' ? trendDay : trendMonth" :currency="selectedCurrency" />
    </section>

    <section class="panel mt-5 overflow-hidden">
      <div class="border-b border-line px-5 pb-4 pt-5 lg:px-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 class="section-title">Phân tích đa chiều</h2>
            <p class="mt-1 text-xs muted">Cùng một bộ lọc. Nhóm hàng và sản phẩm dùng giá trị dòng hàng trước voucher sau tổng</p>
          </div>

          <div v-if="tab !== 'tax'" class="relative w-full sm:w-64">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <input v-model="tableSearch" type="text" class="input pl-9 py-1.5 text-xs" placeholder="Lọc nhanh trong bảng..." />
          </div>
        </div>

        <div class="no-scrollbar -mx-1 mt-4 flex flex-nowrap gap-2 overflow-x-auto px-1 pb-0.5 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0">
          <button
            v-for="t in tabs"
            :key="t.id"
            type="button"
            class="pill-btn"
            :class="tab === t.id ? 'pill-active' : ''"
            @click="tab = t.id; tableSearch = ''"
          >
            <span>{{ t.label }}</span>
            <span
              class="rounded-full px-1.5 py-0.5 text-[10px] font-extrabold tabular-nums"
              :class="tab === t.id ? 'bg-white/20 text-white' : 'bg-surface-soft text-muted'"
            >
              {{ t.count }}
            </span>
          </button>
        </div>
      </div>

      <!-- Tab Chi nhánh -->
      <div v-if="tab === 'restaurant'" class="overflow-x-auto">
        <table class="data-table">
          <thead>
            <tr>
              <th>Chi nhánh / địa chỉ</th>
              <th>Công ty</th>
              <th class="text-right">Mua vào</th>
              <th class="text-right">Bán ra</th>
              <th class="text-right">Chênh lệch</th>
              <th class="text-right">Có / không thuế</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in filteredRestaurants"
              :key="row.restaurant_id"
              :class="can('invoices.view') ? 'row-clickable' : ''"
              @click="drilldownInvoices({ restaurant_id: row.restaurant_id })"
            >
              <td>
                <div class="font-bold text-brand-600">{{ row.restaurant_name }}</div>
                <div class="mt-0.5 text-xs muted">{{ row.address || 'Chưa cập nhật địa chỉ' }}</div>
              </td>
              <td>{{ row.company_name }}</td>
              <td class="text-right tabular-nums text-warm-700">{{ formatMoney(row.buy_total) }}</td>
              <td class="text-right tabular-nums text-brand-600">{{ formatMoney(row.sell_total) }}</td>
              <td class="text-right font-bold tabular-nums" :class="Number(row.net_total) >= 0 ? 'text-brand-700' : 'text-danger-700'">
                {{ formatMoney(row.net_total) }}
              </td>
              <td class="text-right tabular-nums">
                <span class="badge badge-green">{{ row.taxable_count }}</span>
                <span class="mx-1 text-xs muted">/</span>
                <span class="badge badge-slate">{{ row.non_taxable_count }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Tab Nhà cung cấp -->
      <div v-else-if="tab === 'supplier'" class="overflow-x-auto">
        <table class="data-table">
          <thead>
            <tr>
              <th>Nhà cung cấp</th>
              <th>Mã số thuế</th>
              <th class="text-right">Số bill mua</th>
              <th class="text-right">Tổng chi (Mua vào)</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(row, i) in filteredSuppliers"
              :key="row.supplier_id || `${row.supplier_name}-${i}`"
              :class="row.supplier_id && can('invoices.view') ? 'row-clickable' : ''"
              @click="row.supplier_id && drilldownInvoices({ supplier_id: row.supplier_id })"
            >
              <td>
                <Link v-if="row.supplier_id && can('invoices.view')" :href="`/invoices?supplier_id=${row.supplier_id}`" class="font-bold text-brand-600 hover:underline" @click.stop>
                  {{ row.supplier_name }}
                </Link>
                <div v-else class="font-bold">{{ row.supplier_name }}</div>
                <div class="mt-1.5 h-1.5 w-36 overflow-hidden rounded-full bg-surface-soft">
                  <div class="h-full rounded-full bg-gradient-to-r from-warm-700 to-warm-500" :style="{ width: `${Math.max(4, Math.round((Number(row.buy_total || 0) / maxSupplierSpend) * 100))}%` }"></div>
                </div>
              </td>
              <td class="font-mono text-xs muted">{{ row.tax_id || '—' }}</td>
              <td class="text-right tabular-nums"><span class="badge badge-slate">{{ row.invoice_count }} bill</span></td>
              <td class="text-right font-extrabold tabular-nums text-warm-700">{{ formatMoney(row.buy_total) }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Tab Nhóm hàng -->
      <div v-else-if="tab === 'category'" class="overflow-x-auto">
        <table class="data-table">
          <thead>
            <tr>
              <th>Nhóm hàng / món ăn</th>
              <th class="text-right">Số lượng</th>
              <th class="text-right">Mua vào</th>
              <th class="text-right">Bán ra</th>
              <th class="text-right">Tỷ trọng</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in filteredCategories" :key="row.category_id">
              <td class="font-bold text-ink">{{ row.category_name }}</td>
              <td class="text-right tabular-nums">{{ number(row.quantity, 3) }}</td>
              <td class="text-right tabular-nums text-warm-700">{{ formatMoney(row.buy_total) }}</td>
              <td class="text-right tabular-nums text-brand-600">{{ formatMoney(row.sell_total) }}</td>
              <td class="text-right tabular-nums">
                <div class="flex items-center justify-end gap-2.5">
                  <div class="h-2 w-24 overflow-hidden rounded-full bg-surface-soft">
                    <div class="h-full rounded-full bg-gradient-to-r from-brand-700 to-brand-500" :style="{ width: `${Math.min(100, row.share_percent)}%` }"></div>
                  </div>
                  <strong class="w-11 text-right text-brand-700">{{ row.share_percent }}%</strong>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Tab Sản phẩm -->
      <div v-else-if="tab === 'product'" class="overflow-x-auto">
        <table class="data-table">
          <thead>
            <tr>
              <th>Sản phẩm / món ăn</th>
              <th>Nhóm</th>
              <th class="text-right">Số lượng</th>
              <th class="text-right">Giá TB</th>
              <th class="text-right">Mua vào</th>
              <th class="text-right">Bán ra</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, i) in filteredProducts" :key="row.product_id">
              <td>
                <div class="flex items-center gap-2.5">
                  <span
                    class="flex h-6 w-6 shrink-0 items-center justify-center rounded-lg text-[11px] font-extrabold tabular-nums"
                    :class="i < 3 ? 'bg-brand-100 text-brand-700' : 'bg-surface-soft text-muted'"
                  >
                    {{ i + 1 }}
                  </span>
                  <div class="min-w-0">
                    <div class="font-bold text-ink">{{ row.product_name }}</div>
                    <div class="mt-1 h-1.5 w-28 overflow-hidden rounded-full bg-surface-soft">
                      <div class="h-full rounded-full bg-brand-500" :style="{ width: `${Math.max(4, Math.round(((Number(row.buy_total || 0) + Number(row.sell_total || 0)) / maxProductVolume) * 100))}%` }"></div>
                    </div>
                  </div>
                </div>
              </td>
              <td><span class="badge badge-slate">{{ row.category_name }}</span></td>
              <td class="text-right tabular-nums">{{ number(row.quantity, 3) }}</td>
              <td class="text-right tabular-nums muted">{{ formatMoney(row.average_unit_price) }}</td>
              <td class="text-right tabular-nums font-semibold text-warm-700">{{ formatMoney(row.buy_total) }}</td>
              <td class="text-right tabular-nums font-semibold text-brand-700">{{ formatMoney(row.sell_total) }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Tab Thuế -->
      <div v-else class="p-5 lg:p-6">
        <div class="grid gap-4 md:grid-cols-2">
          <div class="rounded-2xl border border-brand-200 bg-brand-50/70 p-5">
            <div class="flex items-center justify-between">
              <p class="text-xs font-extrabold uppercase tracking-wide text-brand-700">Bill có thuế</p>
              <span class="badge badge-green">VAT</span>
            </div>
            <p class="mt-3 text-3xl font-extrabold tabular-nums text-ink">{{ overview.taxable_count }}</p>
            <p class="mt-1 text-sm font-semibold tabular-nums text-brand-700">{{ formatMoney(overview.taxable_total) }}</p>
          </div>
          <div class="rounded-2xl border border-line bg-surface-soft p-5">
            <div class="flex items-center justify-between">
              <p class="text-xs font-extrabold uppercase tracking-wide muted">Bill không thuế</p>
              <span class="badge badge-slate">0%</span>
            </div>
            <p class="mt-3 text-3xl font-extrabold tabular-nums text-ink">{{ overview.non_taxable_count }}</p>
            <p class="mt-1 text-sm font-semibold tabular-nums muted">{{ formatMoney(overview.non_taxable_total) }}</p>
          </div>
        </div>
        <div v-if="byTaxRate.length" class="mt-5 overflow-x-auto rounded-2xl border border-line">
          <table class="data-table">
            <thead>
              <tr>
                <th>Mức thuế</th>
                <th class="text-right">Số bill</th>
                <th class="text-right">Giá trị dòng hàng</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in byTaxRate" :key="row.tax_rate">
                <td><span class="badge badge-blue tabular-nums">{{ row.tax_rate }}%</span></td>
                <td class="text-right tabular-nums">{{ row.invoice_count }}</td>
                <td class="text-right font-bold tabular-nums text-brand-700">{{ formatMoney(row.gross_total) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div v-if="isCurrentTabEmpty" class="px-6 py-14 text-center text-sm muted">
        {{ keyword ? `Không tìm thấy mục nào khớp "${tableSearch}".` : 'Chưa có dữ liệu cho bộ lọc này.' }}
      </div>
    </section>
  </AppLayout>
</template>
