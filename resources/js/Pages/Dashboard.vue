<script setup>
/**
 * Trang Tổng quan tài chính (Dashboard): dải thao tác nhanh 1 chạm, bộ lọc nhanh,
 * 4 thẻ KPI tài chính, biểu đồ xu hướng tương tác, cơ cấu thuế trực quan và bảng hóa đơn gần đây.
 */
import { computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../Layouts/AppLayout.vue';
import FilterBar from '../Components/FilterBar.vue';
import MetricCard from '../Components/MetricCard.vue';
import TrendChart from '../Components/TrendChart.vue';
import CurrencySummary from '../Components/CurrencySummary.vue';
import { money, date } from '../lib/format';
import { usePermissions } from '../lib/permissions';

const props = defineProps({
  overview: Object,
  trend: Array,
  recent: Array,
  filters: Object,
  companies: Array,
  restaurants: Array,
  currencies: Array,
  currencySummaries: Array,
  selectedCurrency: String,
});

const { can, canAny } = usePermissions();
const hasQuickActions = computed(() => canAny(['receipts.scan', 'invoices.view', 'reports.view', 'suppliers.view']));

/** Định dạng số tiền theo loại tiền tệ đang chọn trên Dashboard. */
const formatMoney = (value) => money(value, props.selectedCurrency);

/** Tính tỷ lệ % hóa đơn có thuế phục vụ vòng tròn SVG và thanh tỷ trọng. */
const taxablePercent = computed(() => {
  const total = Number(props.overview?.invoice_count || 0);
  if (!total) return 0;
  return Math.round((Number(props.overview?.taxable_count || 0) / total) * 100);
});

const ringCircumference = 2 * Math.PI * 52;
const taxableDash = computed(() => (taxablePercent.value / 100) * ringCircumference);

/** Mở nhanh chi tiết hóa đơn khi bấm trực tiếp vào một dòng bảng. */
function openInvoice(id) {
  if (!can('invoices.view')) return;
  router.visit(`/invoices/${id}`);
}
</script>

<template>
  <Head title="Dashboard" />
  <AppLayout title="Tổng quan tài chính" subtitle="Theo dõi nhanh dòng tiền mua vào, bán ra, cơ cấu thuế và các hóa đơn mới nhất.">
    <template #actions>
      <Link v-if="can('invoices.view')" href="/invoices" class="btn-soft">Tra cứu hóa đơn</Link>
      <Link v-if="can('receipts.scan')" href="/receipts/scan" class="btn-primary">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>
        Quét bill mới
      </Link>
    </template>

    <!-- Dải thao tác nhanh 1 chạm: gọn 2x2 trên mobile, 4 cột trên desktop -->
    <section v-if="hasQuickActions" class="mb-4 grid grid-cols-2 gap-2.5 sm:mb-5 sm:gap-3 xl:grid-cols-4">
      <Link
        v-if="can('receipts.scan')"
        href="/receipts/scan"
        class="group relative flex items-center gap-2.5 overflow-hidden rounded-2xl bg-gradient-to-br from-brand-600 via-brand-700 to-brand-900 p-3 text-white shadow-md transition hover:-translate-y-0.5 hover:shadow-lg sm:gap-3.5 sm:p-4"
      >
        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-white/14 text-brand-400 ring-1 ring-white/20 transition group-hover:scale-105 sm:h-11 sm:w-11">
          <svg class="h-4 w-4 sm:h-5 sm:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>
        </div>
        <div class="min-w-0 flex-1">
          <div class="truncate text-xs font-extrabold sm:text-sm">Quét hóa đơn</div>
          <div class="hidden truncate text-xs text-brand-100/80 sm:block">Chụp trực tiếp hoặc tải ảnh bill</div>
        </div>
        <svg class="hidden h-4 w-4 shrink-0 text-brand-400 transition group-hover:translate-x-0.5 sm:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" /></svg>
      </Link>

      <Link v-if="can('invoices.view')" href="/invoices" class="panel panel-interactive group flex items-center gap-2.5 p-3 sm:gap-3.5 sm:p-4">
        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-200/70 transition group-hover:bg-brand-600 group-hover:text-white sm:h-11 sm:w-11">
          <svg class="h-4 w-4 sm:h-5 sm:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2z" /><path d="M9 8h6" /><path d="M9 12h6" /></svg>
        </div>
        <div class="min-w-0 flex-1">
          <div class="truncate text-xs font-extrabold text-ink sm:text-sm">Hóa đơn</div>
          <div class="hidden truncate text-xs muted sm:block">Tìm nhanh theo mã, POS, NCC</div>
        </div>
        <svg class="hidden h-4 w-4 shrink-0 text-subtle transition group-hover:translate-x-0.5 group-hover:text-brand-600 sm:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" /></svg>
      </Link>

      <Link v-if="can('reports.view')" href="/reports" class="panel panel-interactive group flex items-center gap-2.5 p-3 sm:gap-3.5 sm:p-4">
        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-200/70 transition group-hover:bg-brand-600 group-hover:text-white sm:h-11 sm:w-11">
          <svg class="h-4 w-4 sm:h-5 sm:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18" /><path d="M7 15l4-4 3 3 5-6" /></svg>
        </div>
        <div class="min-w-0 flex-1">
          <div class="truncate text-xs font-extrabold text-ink sm:text-sm">Báo cáo</div>
          <div class="hidden truncate text-xs muted sm:block">Chi nhánh, NCC, sản phẩm &amp; thuế</div>
        </div>
        <svg class="hidden h-4 w-4 shrink-0 text-subtle transition group-hover:translate-x-0.5 group-hover:text-brand-600 sm:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" /></svg>
      </Link>

      <Link v-if="can('suppliers.view')" href="/suppliers" class="panel panel-interactive group flex items-center gap-2.5 p-3 sm:gap-3.5 sm:p-4">
        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-200/70 transition group-hover:bg-brand-600 group-hover:text-white sm:h-11 sm:w-11">
          <svg class="h-4 w-4 sm:h-5 sm:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M16 3H5a2 2 0 0 0-2 2v11h13V3z" /><path d="M16 8h4l2 3v5h-6V8z" /><circle cx="7.5" cy="18.5" r="2" /><circle cx="18.5" cy="18.5" r="2" /></svg>
        </div>
        <div class="min-w-0 flex-1">
          <div class="truncate text-xs font-extrabold text-ink sm:text-sm">Danh mục</div>
          <div class="hidden truncate text-xs muted sm:block">Nhà cung cấp, nhóm hàng &amp; món</div>
        </div>
        <svg class="hidden h-4 w-4 shrink-0 text-subtle transition group-hover:translate-x-0.5 group-hover:text-brand-600 sm:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" /></svg>
      </Link>
    </section>

    <div class="mb-4 sm:mb-5">
      <FilterBar target="/" :initial="filters" :companies="companies" :restaurants="restaurants" :currencies="currencies" />
    </div>

    <CurrencySummary :rows="currencySummaries" :selected-currency="selectedCurrency" :filters="filters" target="/" />

    <div class="grid grid-cols-2 gap-2.5 sm:gap-4 xl:grid-cols-4">
      <MetricCard label="Tổng bán ra" :value="formatMoney(overview.sell_total)" note="Tiền thực thu từ bill đã xác nhận" tone="green" icon="sell" />
      <MetricCard label="Tổng mua vào" :value="formatMoney(overview.buy_total)" note="Tiền thực chi từ bill đã xác nhận" tone="amber" icon="buy" />
      <MetricCard label="Chênh lệch" :value="formatMoney(overview.net_total)" note="Bán ra trừ mua vào" tone="teal" icon="net" />
      <MetricCard label="Hóa đơn" :value="String(overview.invoice_count)" :note="`${overview.taxable_count} có thuế · ${overview.non_taxable_count} không thuế`" tone="slate" icon="count" />
    </div>

    <div class="mt-5 grid gap-5 xl:grid-cols-[1.72fr_1fr]">
      <section class="panel p-5 lg:p-6">
        <div class="mb-4 flex flex-wrap items-start justify-between gap-2">
          <div>
            <h2 class="section-title">Dòng tiền theo thời gian</h2>
            <p class="mt-1 text-xs muted">Di chuột hoặc chạm vào từng mốc để xem chi tiết mua vào, bán ra và chênh lệch</p>
          </div>
          <span class="badge badge-green">● Đã xác nhận</span>
        </div>
        <TrendChart :rows="trend" :currency="selectedCurrency" />
      </section>

      <section class="panel flex flex-col justify-between p-5 lg:p-6">
        <div>
          <div class="flex items-start justify-between gap-2">
            <div>
              <h2 class="section-title">Cơ cấu thuế</h2>
              <p class="mt-1 text-xs muted">Tỷ trọng hóa đơn có thuế / không thuế</p>
            </div>
            <span class="badge badge-blue">{{ taxablePercent }}% có thuế</span>
          </div>

          <div class="mt-6 flex flex-col items-center gap-5 sm:flex-row">
            <div class="relative flex h-36 w-36 shrink-0 items-center justify-center">
              <svg class="h-full w-full -rotate-90" viewBox="0 0 128 128">
                <circle cx="64" cy="64" r="52" fill="none" stroke="#dde7e3" stroke-width="14" />
                <circle
                  cx="64"
                  cy="64"
                  r="52"
                  fill="none"
                  stroke="#0f6e5d"
                  stroke-width="14"
                  stroke-linecap="round"
                  :stroke-dasharray="`${taxableDash} ${ringCircumference}`"
                  class="transition-all duration-500"
                />
              </svg>
              <div class="absolute inset-0 flex flex-col items-center justify-center">
                <strong class="text-2xl font-extrabold tabular-nums text-ink">{{ overview.invoice_count }}</strong>
                <span class="text-[10px] font-bold uppercase tracking-wider muted">Hóa đơn</span>
              </div>
            </div>

            <div class="w-full min-w-0 flex-1 space-y-3 text-sm">
              <div class="rounded-xl bg-brand-50 px-3.5 py-2.5">
                <div class="flex items-center justify-between">
                  <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-ink-2">
                    <i class="h-2.5 w-2.5 rounded-full bg-brand-600"></i>Có thuế
                  </span>
                  <strong class="tabular-nums text-brand-700">{{ overview.taxable_count }}</strong>
                </div>
              </div>
              <div class="rounded-xl bg-surface-soft px-3.5 py-2.5">
                <div class="flex items-center justify-between">
                  <span class="inline-flex items-center gap-1.5 text-xs font-semibold muted">
                    <i class="h-2.5 w-2.5 rounded-full bg-line-strong"></i>Không thuế
                  </span>
                  <strong class="tabular-nums text-ink-2">{{ overview.non_taxable_count }}</strong>
                </div>
              </div>
              <div class="flex items-center justify-between border-t border-line pt-2.5 text-xs">
                <span class="muted">Tổng tiền thuế</span>
                <strong class="text-sm font-extrabold tabular-nums text-ink">{{ formatMoney(overview.tax_total) }}</strong>
              </div>
            </div>
          </div>
        </div>

        <Link v-if="can('reports.view')" href="/reports" class="btn-soft mt-6 w-full justify-between">
          <span>Xem phân tích thuế &amp; báo cáo chi tiết</span>
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" /></svg>
        </Link>
      </section>
    </div>

    <section class="panel mt-5 overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Hóa đơn gần đây</h2>
          <p class="mt-0.5 text-xs muted">Bấm trực tiếp vào bất kỳ dòng nào để mở chi tiết hóa đơn</p>
        </div>
        <Link v-if="can('invoices.view')" href="/invoices" class="btn-soft text-xs">
          <span>Xem tất cả</span>
          <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" /></svg>
        </Link>
      </div>

      <!-- Dạng thẻ tối ưu cho điện thoại -->
      <div v-if="recent.length" class="divide-y divide-line md:hidden">
        <button
          v-for="invoice in recent"
          :key="'m-' + invoice.id"
          type="button"
          class="flex w-full items-start justify-between gap-3 px-4 py-3.5 text-left transition active:bg-brand-50"
          @click="openInvoice(invoice.id)"
        >
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-1.5">
              <span class="truncate text-sm font-extrabold text-brand-700">{{ invoice.receipt_code || `#${invoice.id}` }}</span>
              <span :class="invoice.type === 'buy' ? 'badge-amber' : 'badge-green'" class="badge">{{ invoice.type === 'buy' ? 'Mua' : 'Bán' }}</span>
            </div>
            <div class="mt-1 truncate text-xs font-semibold text-ink">{{ invoice.supplier_name || 'Chưa rõ nhà cung cấp' }}</div>
            <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-[11px] muted">
              <span>{{ invoice.restaurant?.name || '—' }}</span>
              <span>·</span>
              <span>{{ date(invoice.issued_at) }}</span>
            </div>
          </div>
          <div class="shrink-0 text-right tabular-nums">
            <div class="text-sm font-extrabold text-brand-700">{{ money(invoice.payable_amount ?? invoice.total_amount, invoice.currency || 'EUR') }}</div>
            <div v-if="invoice.payable_amount && invoice.payable_amount !== invoice.total_amount" class="text-[11px] muted">{{ money(invoice.total_amount, invoice.currency || 'EUR') }}</div>
          </div>
        </button>
      </div>

      <!-- Dạng bảng cho máy tính bảng & desktop -->
      <div v-if="recent.length" class="hidden overflow-x-auto md:block">
        <table class="data-table">
          <thead>
            <tr>
              <th>Mã bill</th>
              <th>Nhà cung cấp / khách</th>
              <th>Chi nhánh</th>
              <th>Ngày</th>
              <th>Loại &amp; thuế</th>
              <th class="text-right">Tổng bill / Thực trả</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="invoice in recent" :key="invoice.id" :class="can('invoices.view') ? 'row-clickable' : ''" @click="openInvoice(invoice.id)">
              <td>
                <Link v-if="can('invoices.view')" :href="`/invoices/${invoice.id}`" class="font-bold text-brand-600 hover:underline" @click.stop>
                  {{ invoice.receipt_code || `#${invoice.id}` }}
                </Link>
                <span v-else class="font-bold text-ink">{{ invoice.receipt_code || `#${invoice.id}` }}</span>
              </td>
              <td class="font-medium text-ink">{{ invoice.supplier_name || '—' }}</td>
              <td>{{ invoice.restaurant?.name || '—' }}</td>
              <td class="whitespace-nowrap muted">{{ date(invoice.issued_at) }}</td>
              <td>
                <span :class="invoice.type === 'buy' ? 'badge-amber' : 'badge-green'" class="badge">
                  {{ invoice.type === 'buy' ? 'Mua vào' : 'Bán ra' }}
                </span>
              </td>
              <td class="text-right tabular-nums">
                <div class="text-xs muted">{{ money(invoice.total_amount, invoice.currency || 'EUR') }}</div>
                <strong class="text-brand-700">{{ money(invoice.payable_amount ?? invoice.total_amount, invoice.currency || 'EUR') }}</strong>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-14 text-center">
        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-brand-50 text-brand-600">
          <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2z" /><path d="M9 8h6" /><path d="M9 12h6" /></svg>
        </div>
        <p class="mt-3 font-bold text-ink">Chưa có hóa đơn nào trong khoảng lọc này</p>
        <p class="mt-1 text-sm muted">Bắt đầu bằng cách quét hóa đơn đầu tiên để hệ thống tự bóc tách dữ liệu.</p>
        <Link v-if="can('receipts.scan')" href="/receipts/scan" class="btn-primary mt-5">Quét bill mới ngay</Link>
      </div>
    </section>
  </AppLayout>
</template>
