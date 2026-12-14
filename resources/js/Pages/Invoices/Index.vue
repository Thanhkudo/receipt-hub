<script setup>
/**
 * Trang danh sách & tra cứu Hóa đơn: thanh tìm kiếm nhanh tức thì, các thẻ lọc nhanh 1 chạm
 * (Mua/Bán, Thuế, Trạng thái), bộ lọc nâng cao có thể thu gọn và bấm trực tiếp vào dòng để xem chi tiết.
 */
import { computed, reactive, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import { money, date } from '../../lib/format';
import { usePermissions } from '../../lib/permissions';

const props = defineProps({
  invoices: Object,
  filters: Object,
  companies: Array,
  restaurants: Array,
});

const page = usePage();
const { can } = usePermissions();
const canSelectAllCompanies = computed(() => Boolean(page.props.auth?.user?.has_global_access));
const defaultCompanyId = () => (!canSelectAllCompanies.value && props.companies.length === 1 ? props.companies[0].id : '');

const form = reactive({
  q: props.filters.q || '',
  supplier: props.filters.supplier || '',
  supplier_id: props.filters.supplier_id || '',
  company_id: props.filters.company_id || defaultCompanyId(),
  restaurant_id: props.filters.restaurant_id || '',
  type: props.filters.type || '',
  is_taxable: props.filters.is_taxable ?? '',
  status: props.filters.status || '',
  date_from: props.filters.date_from || '',
  date_to: props.filters.date_to || '',
});

const hasAdvancedFilters = computed(() => Boolean(
  form.supplier
  || form.supplier_id
  || (canSelectAllCompanies.value && form.company_id)
  || form.restaurant_id
  || form.date_from
  || form.date_to,
));

const showAdvanced = ref(hasAdvancedFilters.value);

/** Lọc danh sách chi nhánh thuộc công ty đang chọn. */
const branches = computed(() => props.restaurants.filter((r) => !form.company_id || String(r.company_id) === String(form.company_id)));

/** Đếm số tiêu chí lọc đang kích hoạt. */
const activeFilterCount = computed(() => {
  let count = 0;
  if (form.q) count += 1;
  if (form.supplier || form.supplier_id) count += 1;
  if (canSelectAllCompanies.value && form.company_id) count += 1;
  if (form.restaurant_id) count += 1;
  if (form.type) count += 1;
  if (form.is_taxable !== '' && form.is_taxable !== null) count += 1;
  if (form.status) count += 1;
  if (form.date_from || form.date_to) count += 1;
  return count;
});

/** Áp dụng các tiêu chí lọc hóa đơn và tải lại danh sách. */
function apply() {
  router.get(
    '/invoices',
    Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '' && v !== null)),
    { replace: true, preserveState: true, preserveScroll: true },
  );
}

/** Bật/tắt nhanh một giá trị bộ lọc pill (bấm lại để bỏ chọn). */
function toggleQuick(field, value) {
  form[field] = String(form[field]) === String(value) ? '' : value;
  apply();
}

/** Chọn nhanh mốc thời gian (Hôm nay / 7 ngày / Tháng này). */
function applyDateRange(days) {
  const now = new Date();
  const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const to = iso(now);
  let from = to;
  if (days === 7) {
    const start = new Date(now);
    start.setDate(now.getDate() - 6);
    from = iso(start);
  } else if (days === 'month') {
    from = iso(new Date(now.getFullYear(), now.getMonth(), 1));
  }
  form.date_from = from;
  form.date_to = to;
  apply();
}

/** Xóa bộ lọc tìm kiếm (giữ nguyên công ty mặc định cho tài khoản 1 công ty). */
function clear() {
  Object.keys(form).forEach((k) => { form[k] = ''; });
  form.company_id = defaultCompanyId();
  router.get('/invoices', {}, { preserveScroll: true });
}

function openInvoice(id) {
  router.visit(`/invoices/${id}`);
}
</script>

<template>
  <Head title="Hóa đơn" />
  <AppLayout title="Hóa đơn" subtitle="Tra cứu, lọc nhanh và đối soát mọi chứng từ mua vào, bán ra của các chi nhánh.">
    <template #actions>
      <Link v-if="can('reports.view')" href="/reports" class="btn-soft">Xem báo cáo</Link>
      <Link v-if="can('receipts.scan')" href="/receipts/scan" class="btn-primary">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>
        Quét bill mới
      </Link>
    </template>

    <!-- Khối tìm kiếm tức thì & lọc nhanh 1 chạm -->
    <form class="panel p-4 lg:p-5" @submit.prevent="apply">
      <div class="flex flex-col gap-3 md:flex-row">
        <div class="relative flex-1">
          <svg class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
          <input
            v-model="form.q"
            class="input pl-10 pr-9"
            placeholder="Tìm nhanh theo mã bill, tên mặt hàng, số hóa đơn..."
          />
          <button
            v-if="form.q"
            type="button"
            class="absolute right-2.5 top-1/2 -translate-y-1/2 rounded-lg p-1 text-subtle hover:bg-surface-soft hover:text-ink"
            aria-label="Xóa từ khóa"
            @click="form.q = ''; apply()"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
          </button>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button type="submit" class="btn-primary flex-1 md:flex-none">Tìm kiếm</button>
          <button
            type="button"
            class="btn-soft flex-1 md:flex-none"
            :class="showAdvanced ? 'border-brand-200 bg-brand-50 text-brand-700' : ''"
            @click="showAdvanced = !showAdvanced"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><line x1="4" y1="21" x2="4" y2="14" /><line x1="4" y1="10" x2="4" y2="3" /><line x1="12" y1="21" x2="12" y2="12" /><line x1="12" y1="8" x2="12" y2="3" /><line x1="20" y1="21" x2="20" y2="16" /><line x1="20" y1="12" x2="20" y2="3" /><line x1="1" y1="14" x2="7" y2="14" /><line x1="9" y1="8" x2="15" y2="8" /><line x1="17" y1="16" x2="23" y2="16" /></svg>
            <span>Lọc nâng cao</span>
            <span v-if="activeFilterCount" class="badge badge-green !px-1.5 !py-0.5">{{ activeFilterCount }}</span>
          </button>
          <button v-if="activeFilterCount" type="button" class="rounded-xl px-2.5 py-2 text-xs font-bold text-danger-700 hover:bg-danger-50" @click="clear">
            Xóa lọc
          </button>
        </div>
      </div>

      <!-- Thẻ lọc nhanh 1 chạm: vuốt ngang 1 hàng trên mobile -->
      <div class="no-scrollbar -mx-1 mt-3.5 flex flex-nowrap items-center gap-1.5 overflow-x-auto border-t border-line px-1 pt-3.5 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0">
        <button type="button" class="pill-btn" :class="form.type === '' ? 'pill-active' : ''" @click="form.type = ''; apply()">Tất cả loại</button>
        <button type="button" class="pill-btn" :class="form.type === 'buy' ? 'pill-active' : ''" @click="toggleQuick('type', 'buy')">Mua vào</button>
        <button type="button" class="pill-btn" :class="form.type === 'sell' ? 'pill-active' : ''" @click="toggleQuick('type', 'sell')">Bán ra</button>

        <span class="mx-1 hidden h-4 w-px bg-line sm:inline-block"></span>

        <button type="button" class="pill-btn" :class="String(form.is_taxable) === '1' ? 'pill-active' : ''" @click="toggleQuick('is_taxable', '1')">Có thuế</button>
        <button type="button" class="pill-btn" :class="String(form.is_taxable) === '0' ? 'pill-active' : ''" @click="toggleQuick('is_taxable', '0')">Không thuế</button>

        <span class="mx-1 hidden h-4 w-px bg-line sm:inline-block"></span>

        <button type="button" class="pill-btn" :class="form.status === 'confirmed' ? 'pill-active' : ''" @click="toggleQuick('status', 'confirmed')">Đã xác nhận</button>
        <button type="button" class="pill-btn" :class="form.status === 'draft' ? 'pill-active' : ''" @click="toggleQuick('status', 'draft')">Nháp</button>

        <span class="mx-1 hidden h-4 w-px bg-line sm:inline-block"></span>

        <button type="button" class="pill-btn" @click="applyDateRange(0)">Hôm nay</button>
        <button type="button" class="pill-btn" @click="applyDateRange(7)">7 ngày</button>
        <button type="button" class="pill-btn" @click="applyDateRange('month')">Tháng này</button>
      </div>

      <!-- Bộ lọc nâng cao (thu gọn được) -->
      <div v-if="showAdvanced" class="animate-fade-up mt-4 grid gap-3 border-t border-line pt-4 sm:grid-cols-2 xl:grid-cols-5">
        <div>
          <label class="label">Nhà cung cấp</label>
          <input v-model="form.supplier" class="input" placeholder="Tên người bán / siêu thị" />
        </div>
        <div>
          <label class="label">Công ty</label>
          <select v-model="form.company_id" class="input" :disabled="!canSelectAllCompanies && companies.length <= 1" @change="form.restaurant_id = ''; apply()">
            <option v-if="canSelectAllCompanies || companies.length !== 1" value="">Tất cả công ty</option>
            <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </div>
        <div>
          <label class="label">Chi nhánh</label>
          <select v-model="form.restaurant_id" class="input" @change="apply">
            <option value="">Tất cả chi nhánh</option>
            <option v-for="r in branches" :key="r.id" :value="r.id">{{ r.name }}</option>
          </select>
        </div>
        <div>
          <label class="label">Từ ngày</label>
          <input v-model="form.date_from" type="date" class="input" @change="apply" />
        </div>
        <div>
          <label class="label">Đến ngày</label>
          <input v-model="form.date_to" type="date" class="input" @change="apply" />
        </div>
      </div>

      <p v-if="page.props.errors?.date_to || page.props.errors?.date_from" class="mt-3 text-xs font-semibold text-danger-700">
        {{ page.props.errors.date_to || page.props.errors.date_from }}
      </p>
    </form>

    <!-- Danh sách hóa đơn -->
    <section class="panel mt-5 overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Danh sách hóa đơn</h2>
          <p class="mt-0.5 text-xs muted">
            <strong class="text-ink">{{ invoices.total }}</strong> bill khớp bộ lọc · bấm vào dòng bất kỳ để mở chi tiết
          </p>
        </div>
        <span class="badge badge-slate">Trang {{ invoices.current_page }} / {{ invoices.last_page }}</span>
      </div>

      <!-- Dạng thẻ gọn cho điện thoại (không cần cuộn ngang bảng) -->
      <div v-if="invoices.data.length" class="divide-y divide-line md:hidden">
        <button
          v-for="invoice in invoices.data"
          :key="'m-' + invoice.id"
          type="button"
          class="flex w-full items-start justify-between gap-3 px-4 py-3.5 text-left transition active:bg-brand-50"
          @click="openInvoice(invoice.id)"
        >
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-1.5">
              <span class="truncate text-sm font-extrabold text-brand-700">{{ invoice.receipt_code || `#${invoice.id}` }}</span>
              <span v-if="invoice.has_math_warning" class="badge badge-amber">⚠ Lệch tiền</span>
            </div>
            <div class="mt-1 truncate text-xs font-semibold text-ink">{{ invoice.supplier?.name || invoice.supplier_name || '—' }}</div>
            <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-[11px] muted">
              <span>{{ invoice.restaurant?.name || '—' }}</span>
              <span>·</span>
              <span>{{ date(invoice.issued_at) }}</span>
            </div>
            <div class="mt-2 flex flex-wrap items-center gap-1">
              <span :class="invoice.type === 'buy' ? 'badge-amber' : 'badge-green'" class="badge">{{ invoice.type === 'buy' ? 'Mua' : 'Bán' }}</span>
              <span :class="invoice.is_taxable ? 'badge-blue' : 'badge-slate'" class="badge">{{ invoice.is_taxable ? 'Có thuế' : 'Không thuế' }}</span>
              <span :class="invoice.status === 'confirmed' ? 'badge-green' : 'badge-slate'" class="badge">{{ invoice.status === 'confirmed' ? 'Đã xác nhận' : 'Nháp' }}</span>
            </div>
          </div>
          <div class="shrink-0 text-right tabular-nums">
            <div class="text-sm font-extrabold text-brand-700">{{ money(invoice.payable_amount ?? invoice.total_amount, invoice.currency) }}</div>
            <div v-if="invoice.payable_amount && invoice.payable_amount !== invoice.total_amount" class="text-[11px] muted">{{ money(invoice.total_amount, invoice.currency) }}</div>
            <span class="mt-2 inline-flex items-center gap-0.5 text-[11px] font-bold text-brand-600">
              Xem ›
            </span>
          </div>
        </button>
      </div>

      <!-- Dạng bảng đầy đủ cho tablet & desktop -->
      <div v-if="invoices.data.length" class="hidden overflow-x-auto md:block">
        <table class="data-table">
          <thead>
            <tr>
              <th>Bill</th>
              <th>Người bán / khách</th>
              <th>Chi nhánh</th>
              <th>Ngày phát hành</th>
              <th>Phân loại</th>
              <th>Trạng thái</th>
              <th class="text-right">Tổng bill / Thực trả</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="invoice in invoices.data" :key="invoice.id" class="row-clickable" @click="openInvoice(invoice.id)">
              <td>
                <Link :href="`/invoices/${invoice.id}`" class="font-bold text-brand-600 hover:underline" @click.stop>
                  {{ invoice.receipt_code || `#${invoice.id}` }}
                </Link>
                <div v-if="invoice.has_math_warning" class="mt-1">
                  <span class="badge badge-amber">⚠ Lệch tiền</span>
                </div>
              </td>
              <td class="font-medium text-ink">{{ invoice.supplier?.name || invoice.supplier_name || '—' }}</td>
              <td>
                <div class="font-medium">{{ invoice.restaurant?.name || '—' }}</div>
                <div v-if="invoice.creator?.name" class="mt-0.5 text-[11px] muted">Tạo: {{ invoice.creator.name }}</div>
              </td>
              <td class="whitespace-nowrap muted">{{ date(invoice.issued_at) }}</td>
              <td>
                <div class="flex flex-wrap gap-1">
                  <span :class="invoice.type === 'buy' ? 'badge-amber' : 'badge-green'" class="badge">{{ invoice.type === 'buy' ? 'Mua' : 'Bán' }}</span>
                  <span :class="invoice.is_taxable ? 'badge-blue' : 'badge-slate'" class="badge">{{ invoice.is_taxable ? 'Có thuế' : 'Không thuế' }}</span>
                </div>
              </td>
              <td>
                <span :class="invoice.status === 'confirmed' ? 'badge-green' : 'badge-slate'" class="badge">
                  {{ invoice.status === 'confirmed' ? 'Đã xác nhận' : 'Nháp' }}
                </span>
              </td>
              <td class="text-right tabular-nums">
                <div class="text-xs muted">{{ money(invoice.total_amount, invoice.currency) }}</div>
                <strong class="text-brand-700">{{ money(invoice.payable_amount ?? invoice.total_amount, invoice.currency) }}</strong>
              </td>
              <td class="text-right">
                <Link :href="`/invoices/${invoice.id}`" class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-bold text-brand-600 hover:bg-brand-100" @click.stop>
                  <span>Mở</span>
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" /></svg>
                </Link>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-16 text-center">
        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-brand-50 text-brand-600">
          <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2z" /><path d="M9 8h6" /><path d="M9 12h6" /></svg>
        </div>
        <p class="mt-3 font-bold text-ink">Không có hóa đơn phù hợp</p>
        <p class="mt-1 text-sm muted">Thử bỏ bớt điều kiện lọc hoặc quét thêm hóa đơn mới.</p>
        <div class="mt-5 flex flex-wrap justify-center gap-2">
          <button v-if="activeFilterCount" type="button" class="btn-soft" @click="clear">Xóa bộ lọc</button>
          <Link v-if="can('receipts.scan')" href="/receipts/scan" class="btn-primary">Quét bill mới</Link>
        </div>
      </div>

      <div v-if="invoices.last_page > 1" class="flex flex-wrap justify-center gap-1.5 border-t border-line bg-surface-soft p-4">
        <template v-for="link in invoices.links" :key="link.label">
          <Link
            v-if="link.url"
            :href="link.url"
            v-html="link.label"
            :class="link.active ? 'border-brand-600 bg-brand-600 text-white shadow-xs' : 'border-line bg-white text-ink-2 hover:border-brand-200 hover:text-brand-600'"
            class="min-w-9 rounded-xl border px-3 py-1.5 text-center text-xs font-bold transition"
          />
          <span v-else v-html="link.label" class="min-w-9 rounded-xl px-3 py-1.5 text-center text-xs text-subtle"></span>
        </template>
      </div>
    </section>
  </AppLayout>
</template>
