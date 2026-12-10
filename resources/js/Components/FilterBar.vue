<script setup>
/**
 * Thanh bộ lọc dữ liệu dùng chung cho Dashboard và Báo cáo:
 * hỗ trợ chọn nhanh mốc thời gian 1 chạm (Hôm nay, 7 ngày, Tháng này, Tháng trước, Năm nay),
 * tự động áp dụng khi đổi danh sách chọn và đếm số bộ lọc đang kích hoạt.
 */
import { computed, reactive, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';

const page = usePage();
const canSelectAllCompanies = computed(() => Boolean(page.props.auth?.user?.has_global_access));
const showMobileFilters = ref(false);

const props = defineProps({
  target: String,
  initial: { type: Object, default: () => ({}) },
  companies: { type: Array, default: () => [] },
  restaurants: { type: Array, default: () => [] },
  currencies: { type: Array, default: () => [] },
  showType: { type: Boolean, default: true },
  showTax: { type: Boolean, default: true },
});

const defaultCompanyId = () => (!canSelectAllCompanies.value && props.companies.length === 1 ? props.companies[0].id : '');

const form = reactive({
  date_from: props.initial.date_from || '',
  date_to: props.initial.date_to || '',
  company_id: props.initial.company_id || defaultCompanyId(),
  restaurant_id: props.initial.restaurant_id || '',
  type: props.initial.type || '',
  is_taxable: props.initial.is_taxable ?? '',
  currency: props.initial.currency || '',
});

/** Lọc danh sách chi nhánh theo công ty đang chọn. */
const visibleRestaurants = computed(() => props.restaurants.filter((r) => !form.company_id || String(r.company_id) === String(form.company_id)));

/** Định dạng đối tượng Date sang chuỗi YYYY-MM-DD theo múi giờ máy người dùng. */
function isoDate(d) {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

/** Danh sách mốc thời gian chọn nhanh 1 chạm. */
const datePresets = computed(() => {
  const now = new Date();
  const today = isoDate(now);

  const d7 = new Date(now);
  d7.setDate(now.getDate() - 6);

  const monthStart = new Date(now.getFullYear(), now.getMonth(), 1);
  const prevMonthStart = new Date(now.getFullYear(), now.getMonth() - 1, 1);
  const prevMonthEnd = new Date(now.getFullYear(), now.getMonth(), 0);
  const yearStart = new Date(now.getFullYear(), 0, 1);

  return [
    { key: 'today', label: 'Hôm nay', from: today, to: today },
    { key: '7d', label: '7 ngày qua', from: isoDate(d7), to: today },
    { key: 'month', label: 'Tháng này', from: isoDate(monthStart), to: today },
    { key: 'prev_month', label: 'Tháng trước', from: isoDate(prevMonthStart), to: isoDate(prevMonthEnd) },
    { key: 'year', label: 'Năm nay', from: isoDate(yearStart), to: today },
  ];
});

/** Đếm số tiêu chí lọc đang được áp dụng (không tính công ty bị khóa mặc định). */
const activeFilterCount = computed(() => {
  let count = 0;
  if (form.date_from || form.date_to) count += 1;
  if (canSelectAllCompanies.value && form.company_id) count += 1;
  if (form.restaurant_id) count += 1;
  if (form.type) count += 1;
  if (form.is_taxable !== '' && form.is_taxable !== null) count += 1;
  return count;
});

/** Áp dụng ngay một mốc thời gian nhanh. */
function pickPreset(preset) {
  if (form.date_from === preset.from && form.date_to === preset.to) {
    form.date_from = '';
    form.date_to = '';
  } else {
    form.date_from = preset.from;
    form.date_to = preset.to;
  }
  apply();
}

/** Gửi truy vấn GET với các tiêu chí lọc không rỗng để cập nhật dữ liệu trang. */
function apply() {
  router.get(
    props.target,
    Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '' && v !== null)),
    { preserveState: true, preserveScroll: true, replace: true },
  );
}

/** Đổi công ty thì reset chi nhánh rồi tự động áp dụng ngay. */
function onCompanyChange() {
  form.restaurant_id = '';
  apply();
}

/** Xóa toàn bộ bộ lọc (giữ nguyên công ty mặc định đối với tài khoản 1 công ty) và tải lại trang. */
function clear() {
  Object.keys(form).forEach((k) => { form[k] = ''; });
  form.company_id = defaultCompanyId();
  router.get(props.target, {}, { preserveScroll: true, replace: true });
}
</script>

<template>
  <div class="panel p-3.5 sm:p-4 lg:p-5">
    <div class="flex items-center justify-between gap-2 sm:mb-3.5">
      <div class="flex items-center gap-2">
        <span class="inline-flex items-center gap-1.5 text-xs font-extrabold uppercase tracking-[.1em] text-ink-2">
          <svg class="h-3.5 w-3.5 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3" /></svg>
          Bộ lọc nhanh
        </span>
        <span v-if="activeFilterCount" class="badge badge-green">{{ activeFilterCount }} đang lọc</span>
      </div>

      <div class="flex items-center gap-1.5">
        <button
          v-if="activeFilterCount"
          type="button"
          class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-bold text-danger-700 transition hover:bg-danger-50"
          @click="clear"
        >
          <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
          <span class="hidden sm:inline">Xóa bộ lọc</span>
          <span class="sm:hidden">Xóa</span>
        </button>
        <button
          type="button"
          class="inline-flex items-center gap-1 rounded-lg border border-line bg-surface-soft px-2.5 py-1 text-xs font-bold text-ink-2 transition sm:hidden"
          :class="showMobileFilters ? 'border-brand-200 bg-brand-50 text-brand-700' : ''"
          @click="showMobileFilters = !showMobileFilters"
        >
          <span>{{ showMobileFilters ? 'Thu gọn' : 'Lọc chi tiết' }}</span>
          <svg class="h-3.5 w-3.5 transition-transform" :class="showMobileFilters ? 'rotate-180' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9" /></svg>
        </button>
      </div>
    </div>

    <!-- Dải mốc thời gian 1 chạm: vuốt ngang 1 hàng trên mobile, tự xuống dòng trên desktop -->
    <div class="no-scrollbar -mx-1 mt-2.5 flex flex-nowrap items-center gap-1.5 overflow-x-auto px-1 pb-0.5 sm:mx-0 sm:mb-3.5 sm:mt-0 sm:flex-wrap sm:overflow-visible sm:px-0">
      <button
        v-for="preset in datePresets"
        :key="preset.key"
        type="button"
        class="pill-btn shrink-0"
        :class="form.date_from === preset.from && form.date_to === preset.to ? 'pill-active' : ''"
        @click="pickPreset(preset)"
      >
        {{ preset.label }}
      </button>
    </div>

    <form
      :class="showMobileFilters ? 'mt-3.5 grid border-t border-line pt-3.5' : 'hidden sm:grid'"
      class="gap-3 sm:mt-0 sm:grid-cols-2 sm:border-t-0 sm:pt-0 xl:grid-cols-8"
      @submit.prevent="apply"
    >
      <div>
        <label class="label">Từ ngày</label>
        <input v-model="form.date_from" type="date" class="input" @change="apply" />
      </div>
      <div>
        <label class="label">Đến ngày</label>
        <input v-model="form.date_to" type="date" class="input" @change="apply" />
      </div>
      <div>
        <label class="label">Công ty</label>
        <select v-model="form.company_id" class="input" :disabled="!canSelectAllCompanies && companies.length <= 1" @change="onCompanyChange">
          <option v-if="canSelectAllCompanies || companies.length !== 1" value="">Tất cả</option>
          <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
      </div>
      <div>
        <label class="label">Chi nhánh</label>
        <select v-model="form.restaurant_id" class="input" @change="apply">
          <option value="">Tất cả</option>
          <option v-for="r in visibleRestaurants" :key="r.id" :value="r.id">{{ r.name }}</option>
        </select>
      </div>
      <div v-if="showType">
        <label class="label">Loại bill</label>
        <select v-model="form.type" class="input" @change="apply">
          <option value="">Mua &amp; bán</option>
          <option value="buy">Mua vào</option>
          <option value="sell">Bán ra</option>
        </select>
      </div>
      <div v-if="showTax">
        <label class="label">Thuế</label>
        <select v-model="form.is_taxable" class="input" @change="apply">
          <option value="">Tất cả</option>
          <option value="1">Có thuế</option>
          <option value="0">Không thuế</option>
        </select>
      </div>
      <div>
        <label class="label">Tiền tệ</label>
        <select v-model="form.currency" class="input" @change="apply">
          <option v-for="currency in currencies.length ? currencies : ['EUR']" :key="currency" :value="currency">{{ currency }}</option>
        </select>
      </div>
      <div class="flex items-end">
        <button type="submit" class="btn-primary w-full">
          <span>Áp dụng</span>
          <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" /></svg>
        </button>
      </div>
    </form>

    <p v-if="page.props.errors?.date_to || page.props.errors?.date_from" class="mt-3 text-xs font-semibold text-danger-700">
      {{ page.props.errors.date_to || page.props.errors.date_from }}
    </p>
  </div>
</template>
