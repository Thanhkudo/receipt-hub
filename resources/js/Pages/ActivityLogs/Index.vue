<script setup>
/**
 * Màn hình theo dõi Nhật ký hoạt động hệ thống (chỉ dành cho tài khoản quản trị toàn hệ thống):
 * hiển thị 4 chỉ số tổng quan, tìm kiếm tức thì, lọc nhanh 1 chạm, bộ lọc nâng cao,
 * ngăn kéo chi tiết đối chiếu thay đổi (Trước -> Sau) và công cụ dọn nhật ký cũ.
 */
import { computed, reactive, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';
import { number } from '../../lib/format';
import { usePermissions } from '../../lib/permissions';

const props = defineProps({
  logs: { type: Object, required: true },
  stats: { type: Object, required: true },
  filters: { type: Object, required: true },
  users: { type: Array, default: () => [] },
  companies: { type: Array, default: () => [] },
  modules: { type: Array, default: () => [] },
  actions: { type: Array, default: () => [] },
});

const { can } = usePermissions();
const canPruneLogs = computed(() => can('activity_logs.prune'));

const form = reactive({
  q: props.filters.q || '',
  module: props.filters.module || '',
  action: props.filters.action || '',
  level: props.filters.level || '',
  user_id: props.filters.user_id || '',
  company_id: props.filters.company_id || '',
  date_from: props.filters.date_from || '',
  date_to: props.filters.date_to || '',
});

const hasAdvancedFilters = computed(() => Boolean(
  form.action
  || form.user_id
  || form.company_id
  || form.date_from
  || form.date_to
  || (form.module && !['auth', 'receipt', 'invoice', 'catalog', 'user', 'help_guide'].includes(form.module)),
));

const showAdvanced = ref(hasAdvancedFilters.value);
const selectedLog = ref(null);
const copiedJson = ref(false);
const refreshing = ref(false);

const pruneOpen = ref(false);
const pruneForm = useForm({ days: 90 });

/** Đếm số tiêu chí lọc đang kích hoạt. */
const activeFilterCount = computed(() => {
  let count = 0;
  if (form.q) count += 1;
  if (form.module) count += 1;
  if (form.action) count += 1;
  if (form.level) count += 1;
  if (form.user_id) count += 1;
  if (form.company_id) count += 1;
  if (form.date_from || form.date_to) count += 1;
  return count;
});

/** Ánh xạ tên trường dữ liệu sang nhãn tiếng Việt dễ đọc trong ngăn kéo chi tiết. */
const FIELD_LABELS = {
  name: 'Tên',
  email: 'Email',
  code: 'Mã',
  tax_code: 'Mã số thuế',
  tax_id: 'Mã số thuế',
  address: 'Địa chỉ',
  phone: 'Số điện thoại',
  notes: 'Ghi chú',
  is_active: 'Trạng thái hoạt động',
  status: 'Trạng thái',
  type: 'Loại',
  company_id: 'ID công ty',
  restaurant_id: 'ID chi nhánh',
  role_id: 'ID vai trò',
  data_scope: 'Phạm vi dữ liệu',
  permissions: 'Danh sách quyền',
  source_role_id: 'ID vai trò gốc',
  source_role_name: 'Vai trò gốc',
  supplier_id: 'ID nhà cung cấp',
  supplier_name: 'Nhà cung cấp',
  category_id: 'ID nhóm hàng',
  product_id: 'ID sản phẩm',
  source_invoice_id: 'Hóa đơn nguồn',
  receipt_code: 'Mã hóa đơn',
  issued_at: 'Ngày hóa đơn',
  currency: 'Tiền tệ',
  is_taxable: 'Có thuế',
  subtotal_net: 'Tiền trước thuế',
  tax_total: 'Tiền thuế',
  discount_amount: 'Giảm giá',
  total_amount: 'Tổng hóa đơn',
  payable_amount: 'Thực trả',
  pos_terminal: 'Máy POS',
  cashier_code: 'Mã nhân viên (Bed)',
  bon_number: 'Số biên lai (Bon)',
  mat_khau: 'Mật khẩu',
  title: 'Tiêu đề',
  summary: 'Tóm tắt',
  url_pattern: 'Đường dẫn URL',
  sort_order: 'Thứ tự ưu tiên',
  raw_name: 'Tên gốc trên bill',
  scope: 'Phạm vi',
  provider: 'Dịch vụ AI',
  driver: 'Cấu hình AI',
  model: 'Mô hình AI',
  items_count: 'Số dòng hàng',
  is_duplicate: 'Nghi trùng bill',
  scan_id: 'Mã phiên quét',
  reason: 'Lý do',
  error: 'Thông báo lỗi',
  company_mode: 'Chế độ công ty',
  days: 'Giữ lại (ngày)',
  deleted_count: 'Số dòng đã xóa',
  cutoff: 'Mốc cắt thời gian',
  remember: 'Ghi nhớ đăng nhập',
  filename: 'Tên tệp',
  url: 'Đường dẫn tệp',
};

/** Áp dụng bộ lọc và tải lại danh sách nhật ký. */
function apply() {
  router.get(
    '/activity-logs',
    Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '' && v !== null)),
    { replace: true, preserveState: true, preserveScroll: true },
  );
}

/** Bật/tắt nhanh một thẻ lọc 1 chạm (bấm lại để bỏ chọn). */
function toggleQuick(field, value) {
  form[field] = String(form[field]) === String(value) ? '' : value;
  apply();
}

/** Bỏ chọn nhanh bộ lọc phân hệ & mức độ về trạng thái tất cả. */
function showAllEvents() {
  form.module = '';
  form.level = '';
  apply();
}

/** Định dạng ngày ISO YYYY-MM-DD theo múi giờ máy hiện tại. */
function isoDate(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** Áp dụng nhanh mốc thời gian (Hôm nay / 7 ngày / 30 ngày). */
function applyDateRange(days, extras = {}) {
  const now = new Date();
  const to = isoDate(now);
  let from = to;
  if (days > 1) {
    const start = new Date(now);
    start.setDate(now.getDate() - (days - 1));
    from = isoDate(start);
  }
  form.date_from = from;
  form.date_to = to;
  if ('module' in extras) form.module = extras.module;
  if ('level' in extras) form.level = extras.level;
  apply();
}

/** Xóa toàn bộ bộ lọc hiện tại. */
function clearFilters() {
  Object.keys(form).forEach((k) => { form[k] = ''; });
  router.get('/activity-logs', {}, { preserveScroll: true });
}

/** Làm mới nhanh danh sách nhật ký và 4 thẻ thống kê. */
function refreshNow() {
  refreshing.value = true;
  router.reload({
    only: ['logs', 'stats'],
    onFinish: () => { refreshing.value = false; },
  });
}

/** Mở ngăn kéo xem chi tiết một dòng nhật ký. */
function openDetail(log) {
  selectedLog.value = log;
  copiedJson.value = false;
}

/** Đóng ngăn kéo chi tiết. */
function closeDetail() {
  selectedLog.value = null;
  copiedJson.value = false;
}

/** Gửi yêu cầu dọn các dòng nhật ký cũ hơn số ngày đã chọn. */
function submitPrune() {
  pruneForm.delete('/activity-logs/prune', {
    preserveScroll: true,
    onSuccess: () => { pruneOpen.value = false; },
  });
}

/** Sao chép JSON chi tiết của sự kiện đang xem vào clipboard. */
async function copyJson() {
  if (!selectedLog.value?.properties) return;
  try {
    await navigator.clipboard.writeText(JSON.stringify(selectedLog.value.properties, null, 2));
    copiedJson.value = true;
    setTimeout(() => { copiedJson.value = false; }, 2000);
  } catch {
    copiedJson.value = false;
  }
}

/** Định dạng đầy đủ ngày giờ kèm giây (dd/mm/yyyy HH:mm:ss). */
function formatDateTime(value) {
  if (!value) return '—';
  const parsed = new Date(typeof value === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(value)
    ? value.replace(' ', 'T')
    : value);
  if (Number.isNaN(parsed.getTime())) return value;
  return new Intl.DateTimeFormat('vi-VN', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  }).format(parsed);
}

/** Tạo 2 ký tự đại diện từ họ tên hoặc email. */
function initials(name, email) {
  const source = (name || email || 'HT').trim();
  const parts = source.split(/\s+/).filter(Boolean);
  if (parts.length >= 2) return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
  return source.slice(0, 2).toUpperCase();
}

/** Trả về lớp badge màu ngữ nghĩa cho mức độ sự kiện. */
function levelBadgeClass(level) {
  if (level === 'error') return 'badge-red';
  if (level === 'warning') return 'badge-amber';
  return 'badge-slate';
}

/** Nhãn tiếng Việt cho mức độ sự kiện. */
function levelLabel(level) {
  if (level === 'error') return 'Lỗi';
  if (level === 'warning') return 'Cảnh báo';
  return 'Thông tin';
}

/** Trả về lớp badge màu ngữ nghĩa cho hành động. */
function actionBadgeClass(action, level) {
  if (level === 'error' || action === 'scan_failed' || action === 'login_failed') return 'badge-red';
  if (action === 'deleted' || action === 'pruned') return 'badge-amber';
  if (action === 'created' || action === 'login' || action === 'register' || action === 'scan_success') return 'badge-green';
  if (action === 'updated' || action === 'upload_image') return 'badge-blue';
  return 'badge-slate';
}

/** Trả về danh sách cặp thay đổi (Trước -> Sau) của sự kiện đang mở. */
const selectedChanges = computed(() => {
  const changes = selectedLog.value?.properties?.changes;
  if (!changes || typeof changes !== 'object') return [];
  return Object.entries(changes).map(([key, diff]) => ({
    key,
    label: FIELD_LABELS[key] || key,
    oldVal: formatValue(diff?.old),
    newVal: formatValue(diff?.new),
  }));
});

/** Trả về các thuộc tính phẳng bổ sung (ngoài `changes`) để hiển thị bảng dễ đọc. */
const selectedMetaEntries = computed(() => {
  const propsObj = selectedLog.value?.properties;
  if (!propsObj || typeof propsObj !== 'object') return [];

  const flat = {};
  if (propsObj.attributes && typeof propsObj.attributes === 'object') {
    Object.assign(flat, propsObj.attributes);
  }
  for (const [k, v] of Object.entries(propsObj)) {
    if (k === 'changes' || k === 'attributes') continue;
    flat[k] = v;
  }

  return Object.entries(flat).map(([key, value]) => ({
    key,
    label: FIELD_LABELS[key] || key,
    value: formatValue(value),
  }));
});

/** Đếm số trường thay đổi trên một dòng log để gắn chip gợi ý trong bảng. */
function changesCount(log) {
  const changes = log?.properties?.changes;
  return changes && typeof changes === 'object' ? Object.keys(changes).length : 0;
}

/** Định dạng gọn giá trị nguyên thủy / boolean / mảng / null trong ngăn kéo chi tiết. */
function formatValue(val) {
  if (val === null || val === undefined || val === '') return '—';
  if (typeof val === 'boolean') return val ? 'Có / Bật' : 'Không / Tắt';
  if (typeof val === 'object') return JSON.stringify(val);
  return String(val);
}

/** Chuyển nhãn phân trang Laravel sang tiếng Việt sạch (không cần v-html). */
function pageLinkLabel(label) {
  const clean = String(label || '');
  if (clean.includes('Previous') || clean.includes('&laquo;')) return '‹ Trước';
  if (clean.includes('Next') || clean.includes('&raquo;')) return 'Sau ›';
  return clean;
}

/** Kiểm tra sự kiện đang xem có thể mở thẳng trang chi tiết hóa đơn hay không. */
const selectedInvoiceHref = computed(() => {
  const log = selectedLog.value;
  if (!log || log.subject_type !== 'Invoice' || !log.subject_id || log.action === 'deleted') return null;
  return `/invoices/${log.subject_id}`;
});
</script>

<template>
  <Head title="Nhật ký hoạt động" />
  <AppLayout
    title="Nhật ký hoạt động"
    subtitle="Theo dõi lịch sử đăng nhập, quét hóa đơn AI và mọi thao tác tạo, sửa, xóa trên toàn hệ thống."
  >
    <template #actions>
      <button type="button" class="btn-soft" :disabled="refreshing" @click="refreshNow">
        <svg class="h-4 w-4" :class="refreshing ? 'animate-spin' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
          <polyline points="23 4 23 10 17 10" />
          <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10" />
        </svg>
        <span>Làm mới</span>
      </button>
      <button v-if="canPruneLogs" type="button" class="btn-soft" @click="pruneOpen = true">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
          <polyline points="3 6 5 6 21 6" />
          <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" />
          <path d="M10 11v6" />
          <path d="M14 11v6" />
        </svg>
        <span>Dọn nhật ký cũ</span>
      </button>
    </template>

    <!-- 4 thẻ chỉ số tổng quan (2x2 trên mobile, bấm vào để lọc nhanh) -->
    <div class="mb-4 grid grid-cols-2 gap-2.5 sm:mb-5 sm:gap-3 xl:grid-cols-4">
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-500 to-brand-700"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Khớp bộ lọc hiện tại</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-ink">{{ number(stats.filtered_total) }}</p>
        <p class="mt-1 text-xs muted">Tổng số dòng nhật ký</p>
      </div>

      <button
        type="button"
        class="panel panel-interactive relative overflow-hidden p-4 text-left"
        @click="applyDateRange(1, { module: '', level: '' })"
      >
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-teal-500 to-teal-700"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Hoạt động hôm nay</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-brand-700">{{ number(stats.today_total) }}</p>
        <p class="mt-1 text-xs font-semibold text-teal-700">Bấm để lọc hôm nay →</p>
      </button>

      <button
        type="button"
        class="panel panel-interactive relative overflow-hidden p-4 text-left"
        @click="applyDateRange(1, { module: 'receipt', level: '' })"
      >
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-600 to-teal-500"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Lượt quét AI hôm nay</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-ink">{{ number(stats.scans_today) }}</p>
        <p class="mt-1 text-xs font-semibold text-brand-600">Xem sự kiện quét AI →</p>
      </button>

      <button
        type="button"
        class="panel panel-interactive relative overflow-hidden p-4 text-left"
        @click="applyDateRange(7, { module: '', level: 'alerts' })"
      >
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-warm-500 to-danger-500"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Cảnh báo &amp; Lỗi (7 ngày)</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums" :class="stats.alerts_7d > 0 ? 'text-warm-700' : 'text-ink'">
          {{ number(stats.alerts_7d) }}
        </p>
        <p class="mt-1 text-xs font-semibold text-warm-700">Kiểm tra sự cố gần đây →</p>
      </button>
    </div>

    <!-- Thanh tìm kiếm tức thì, thẻ lọc 1 chạm và bộ lọc nâng cao -->
    <form class="panel mb-5 p-4 lg:p-5" @submit.prevent="apply">
      <div class="flex flex-col gap-3 md:flex-row">
        <div class="relative flex-1">
          <svg class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
          <input
            v-model="form.q"
            class="input pl-10 pr-9"
            placeholder="Tìm theo mô tả thao tác, tên/email người dùng, mã hóa đơn, IP hoặc đường dẫn..."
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
          <button v-if="activeFilterCount" type="button" class="rounded-xl px-2.5 py-2 text-xs font-bold text-danger-700 hover:bg-danger-50" @click="clearFilters">
            Xóa lọc
          </button>
        </div>
      </div>

      <!-- Các thẻ lọc nhanh 1 chạm: vuốt ngang 1 hàng trên mobile -->
      <div class="no-scrollbar -mx-1 mt-3.5 flex flex-nowrap items-center gap-1.5 overflow-x-auto border-t border-line px-1 pt-3.5 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0">
        <button type="button" class="pill-btn" :class="!form.module && !form.level ? 'pill-active' : ''" @click="showAllEvents">Tất cả</button>
        <button type="button" class="pill-btn" :class="form.module === 'auth' ? 'pill-active' : ''" @click="toggleQuick('module', 'auth')">Xác thực</button>
        <button type="button" class="pill-btn" :class="form.module === 'receipt' ? 'pill-active' : ''" @click="toggleQuick('module', 'receipt')">Quét AI</button>
        <button type="button" class="pill-btn" :class="form.module === 'invoice' ? 'pill-active' : ''" @click="toggleQuick('module', 'invoice')">Hóa đơn</button>
        <button type="button" class="pill-btn" :class="form.module === 'catalog' ? 'pill-active' : ''" @click="toggleQuick('module', 'catalog')">Danh mục</button>
        <button type="button" class="pill-btn" :class="form.module === 'user' ? 'pill-active' : ''" @click="toggleQuick('module', 'user')">Người dùng</button>
        <button type="button" class="pill-btn" :class="form.module === 'help_guide' ? 'pill-active' : ''" @click="toggleQuick('module', 'help_guide')">Hướng dẫn</button>

        <span class="mx-1 hidden h-4 w-px bg-line sm:inline-block"></span>

        <button type="button" class="pill-btn" :class="form.level === 'alerts' ? 'pill-active' : ''" @click="toggleQuick('level', 'alerts')">⚠ Cảnh báo &amp; Lỗi</button>
        <button type="button" class="pill-btn" :class="form.level === 'error' ? 'pill-active' : ''" @click="toggleQuick('level', 'error')">Lỗi nghiêm trọng</button>

        <span class="mx-1 hidden h-4 w-px bg-line sm:inline-block"></span>

        <button type="button" class="pill-btn" @click="applyDateRange(1)">Hôm nay</button>
        <button type="button" class="pill-btn" @click="applyDateRange(7)">7 ngày</button>
        <button type="button" class="pill-btn" @click="applyDateRange(30)">30 ngày</button>
      </div>

      <!-- Bộ lọc nâng cao có thể thu gọn -->
      <div v-if="showAdvanced" class="mt-4 grid gap-3 border-t border-line pt-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
        <div>
          <label class="label">Phân hệ</label>
          <select v-model="form.module" class="input !py-2 text-xs" @change="apply">
            <option value="">Tất cả phân hệ</option>
            <option value="catalog">Danh mục (Công ty, Chi nhánh, NCC, Hàng)</option>
            <option v-for="m in modules" :key="m.value" :value="m.value">{{ m.label }}</option>
          </select>
        </div>

        <div>
          <label class="label">Hành động</label>
          <select v-model="form.action" class="input !py-2 text-xs" @change="apply">
            <option value="">Tất cả hành động</option>
            <option v-for="a in actions" :key="a.value" :value="a.value">{{ a.label }}</option>
          </select>
        </div>

        <div>
          <label class="label">Người thực hiện</label>
          <select v-model="form.user_id" class="input !py-2 text-xs" @change="apply">
            <option value="">Tất cả tài khoản</option>
            <option v-for="u in users" :key="u.id" :value="String(u.id)">{{ u.name }} ({{ u.email }})</option>
          </select>
        </div>

        <div>
          <label class="label">Công ty liên quan</label>
          <select v-model="form.company_id" class="input !py-2 text-xs" @change="apply">
            <option value="">Tất cả công ty</option>
            <option v-for="c in companies" :key="c.id" :value="String(c.id)">{{ c.name }}</option>
          </select>
        </div>

        <div>
          <label class="label">Từ ngày</label>
          <input v-model="form.date_from" type="date" class="input !py-2 text-xs" @change="apply" />
        </div>

        <div>
          <label class="label">Đến ngày</label>
          <input v-model="form.date_to" type="date" class="input !py-2 text-xs" @change="apply" />
        </div>
      </div>
    </form>

    <!-- Bảng danh sách nhật ký hoạt động -->
    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Dòng sự kiện hệ thống</h2>
          <p class="mt-0.5 text-xs muted">
            Hiển thị {{ logs.data.length }} / {{ number(logs.total) }} bản ghi · Bấm vào từng dòng để xem chi tiết thay đổi &amp; IP
          </p>
        </div>
        <span class="badge badge-slate">Trang {{ logs.current_page }} / {{ logs.last_page }}</span>
      </div>

      <!-- Dạng thẻ tối ưu cho điện thoại (bấm mở ngăn kéo chi tiết) -->
      <div v-if="logs.data.length" class="divide-y divide-line md:hidden">
        <button
          v-for="log in logs.data"
          :key="'m-' + log.id"
          type="button"
          class="block w-full px-4 py-3.5 text-left transition active:bg-brand-50"
          @click="openDetail(log)"
        >
          <div class="flex items-start justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1">
              <span class="badge badge-slate">{{ log.module_label }}</span>
              <span class="badge" :class="actionBadgeClass(log.action, log.level)">{{ log.action_label }}</span>
            </div>
            <span class="badge shrink-0" :class="levelBadgeClass(log.level)">{{ levelLabel(log.level) }}</span>
          </div>
          <div class="mt-2 text-xs font-bold leading-5 text-ink">{{ log.description }}</div>
          <div class="mt-1.5 flex flex-wrap items-center justify-between gap-2 text-[11px] muted">
            <span class="truncate font-semibold text-ink-2">
              {{ log.actor_name || log.actor_email || 'Hệ thống' }}
              <template v-if="log.company_name"> · {{ log.company_name }}</template>
            </span>
            <span class="shrink-0 tabular-nums">{{ formatDateTime(log.created_at) }}</span>
          </div>
        </button>
      </div>

      <div v-if="logs.data.length" class="hidden overflow-x-auto md:block">
        <table class="data-table">
          <thead>
            <tr>
              <th>Thời gian</th>
              <th>Người thực hiện</th>
              <th>Phân hệ &amp; Hành động</th>
              <th>Nội dung thao tác</th>
              <th>Công ty</th>
              <th class="text-right">Mức độ</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="log in logs.data"
              :key="log.id"
              class="row-clickable"
              @click="openDetail(log)"
            >
              <td class="whitespace-nowrap">
                <div class="text-xs font-bold tabular-nums text-ink">{{ formatDateTime(log.created_at) }}</div>
                <div v-if="log.ip_address" class="mt-0.5 font-mono text-[11px] muted">{{ log.ip_address }}</div>
              </td>

              <td>
                <div class="flex items-center gap-2.5">
                  <div
                    class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl text-[11px] font-extrabold"
                    :class="log.user_id ? 'bg-brand-100 text-brand-700' : 'bg-surface-soft text-muted ring-1 ring-line'"
                  >
                    {{ initials(log.actor_name, log.actor_email) }}
                  </div>
                  <div class="min-w-0">
                    <div class="truncate text-xs font-bold text-ink">
                      {{ log.actor_name || (log.actor_email ? 'Khách / Chưa đăng nhập' : 'Hệ thống') }}
                    </div>
                    <div class="truncate text-[11px] muted">{{ log.actor_email || '—' }}</div>
                  </div>
                </div>
              </td>

              <td class="whitespace-nowrap">
                <div class="flex flex-wrap items-center gap-1">
                  <span class="badge badge-slate">{{ log.module_label }}</span>
                  <span class="badge" :class="actionBadgeClass(log.action, log.level)">{{ log.action_label }}</span>
                </div>
              </td>

              <td>
                <div class="max-w-md font-semibold text-ink">{{ log.description }}</div>
                <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] muted">
                  <span v-if="log.subject_label" class="rounded-md bg-surface-soft px-1.5 py-0.5 font-medium text-ink-2 ring-1 ring-line">
                    {{ log.subject_label }}
                  </span>
                  <span v-if="changesCount(log) > 0" class="rounded-md bg-teal-50 px-1.5 py-0.5 font-bold text-teal-700 ring-1 ring-teal-200">
                    {{ changesCount(log) }} trường thay đổi
                  </span>
                  <span v-if="log.method && log.url" class="font-mono text-[10.5px] text-subtle">
                    {{ log.method }} {{ log.url }}
                  </span>
                </div>
              </td>

              <td class="whitespace-nowrap text-xs">
                <span v-if="log.company_name" class="font-semibold text-ink">{{ log.company_name }}</span>
                <span v-else class="muted">Toàn hệ thống</span>
              </td>

              <td class="whitespace-nowrap text-right">
                <div class="inline-flex items-center gap-1.5">
                  <span class="badge" :class="levelBadgeClass(log.level)">{{ levelLabel(log.level) }}</span>
                  <svg class="h-3.5 w-3.5 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" /></svg>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-16 text-center">
        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-brand-50 text-brand-600">
          <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12" /></svg>
        </div>
        <p class="mt-3 font-bold text-ink">Chưa có dòng nhật ký phù hợp</p>
        <p class="mt-1 text-sm muted">Thử bỏ bớt điều kiện lọc hoặc thực hiện một thao tác để xem log xuất hiện tức thì.</p>
        <div v-if="activeFilterCount" class="mt-4">
          <button type="button" class="btn-soft" @click="clearFilters">Xóa toàn bộ bộ lọc</button>
        </div>
      </div>

      <div v-if="logs.last_page > 1" class="flex flex-wrap justify-center gap-1.5 border-t border-line bg-surface-soft p-4">
        <template v-for="(link, idx) in logs.links" :key="idx">
          <Link
            v-if="link.url"
            :href="link.url"
            :class="link.active ? 'border-brand-600 bg-brand-600 text-white shadow-xs' : 'border-line bg-white text-ink-2 hover:border-brand-200 hover:text-brand-600'"
            class="min-w-9 rounded-xl border px-3 py-1.5 text-center text-xs font-bold transition"
          >
            {{ pageLinkLabel(link.label) }}
          </Link>
          <span v-else class="min-w-9 rounded-xl px-3 py-1.5 text-center text-xs text-subtle">
            {{ pageLinkLabel(link.label) }}
          </span>
        </template>
      </div>
    </section>

    <!-- Ngăn kéo xem chi tiết một sự kiện hoạt động -->
    <CrudDrawer
      v-if="selectedLog"
      size="lg"
      :title="`Chi tiết sự kiện #${selectedLog.id}`"
      :subtitle="`${selectedLog.module_label} · ${selectedLog.action_label} · ${formatDateTime(selectedLog.created_at)}`"
      @close="closeDetail"
    >
      <div class="space-y-5">
        <!-- Tóm tắt mô tả sự kiện -->
        <div class="rounded-2xl border border-line bg-surface-soft p-4">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1.5">
              <span class="badge badge-slate">{{ selectedLog.module_label }}</span>
              <span class="badge" :class="actionBadgeClass(selectedLog.action, selectedLog.level)">{{ selectedLog.action_label }}</span>
              <span class="badge" :class="levelBadgeClass(selectedLog.level)">{{ levelLabel(selectedLog.level) }}</span>
            </div>
            <Link v-if="selectedInvoiceHref" :href="selectedInvoiceHref" class="text-xs font-bold text-brand-600 hover:underline">
              Mở hóa đơn #{{ selectedLog.subject_id }} →
            </Link>
          </div>
          <p class="mt-2.5 text-sm font-bold leading-6 text-ink">{{ selectedLog.description }}</p>
        </div>

        <!-- Thông tin ngữ cảnh người dùng, đối tượng, mạng -->
        <div class="grid gap-3 sm:grid-cols-2">
          <div class="rounded-xl border border-line bg-white p-3.5">
            <div class="text-[11px] font-extrabold uppercase tracking-[.06em] muted">Người thực hiện</div>
            <div class="mt-1 text-sm font-bold text-ink">
              {{ selectedLog.actor_name || (selectedLog.actor_email ? 'Khách / Chưa đăng nhập' : 'Hệ thống') }}
            </div>
            <div class="mt-0.5 text-xs muted">{{ selectedLog.actor_email || 'Không có email' }}</div>
          </div>

          <div class="rounded-xl border border-line bg-white p-3.5">
            <div class="text-[11px] font-extrabold uppercase tracking-[.06em] muted">Công ty &amp; Đối tượng</div>
            <div class="mt-1 text-sm font-bold text-ink">{{ selectedLog.company_name || 'Toàn hệ thống' }}</div>
            <div class="mt-0.5 text-xs muted">
              <template v-if="selectedLog.subject_type">
                {{ selectedLog.subject_type }}<template v-if="selectedLog.subject_id"> #{{ selectedLog.subject_id }}</template>
                <template v-if="selectedLog.subject_label"> · {{ selectedLog.subject_label }}</template>
              </template>
              <template v-else>{{ selectedLog.subject_label || 'Không gắn bản ghi cụ thể' }}</template>
            </div>
          </div>

          <div class="rounded-xl border border-line bg-white p-3.5">
            <div class="text-[11px] font-extrabold uppercase tracking-[.06em] muted">Địa chỉ IP &amp; Thời gian</div>
            <div class="mt-1 font-mono text-xs font-bold text-ink">{{ selectedLog.ip_address || '—' }}</div>
            <div class="mt-0.5 text-xs tabular-nums muted">{{ formatDateTime(selectedLog.created_at) }}</div>
          </div>

          <div class="rounded-xl border border-line bg-white p-3.5">
            <div class="text-[11px] font-extrabold uppercase tracking-[.06em] muted">Yêu cầu HTTP</div>
            <div class="mt-1 break-all font-mono text-xs font-bold text-ink">
              {{ selectedLog.method || '—' }} {{ selectedLog.url || '' }}
            </div>
            <div v-if="selectedLog.user_agent" class="mt-1 line-clamp-2 text-[11px] muted" :title="selectedLog.user_agent">
              {{ selectedLog.user_agent }}
            </div>
          </div>
        </div>

        <!-- Bảng so sánh giá trị Trước -> Sau khi có cập nhật -->
        <div v-if="selectedChanges.length" class="overflow-hidden rounded-2xl border border-line bg-white">
          <div class="border-b border-line bg-surface-soft px-4 py-3">
            <h3 class="text-xs font-extrabold uppercase tracking-[.06em] text-ink-2">
              So sánh dữ liệu thay đổi ({{ selectedChanges.length }} trường)
            </h3>
          </div>
          <div class="divide-y divide-line">
            <div v-for="row in selectedChanges" :key="row.key" class="grid gap-2 px-4 py-3 sm:grid-cols-[150px_1fr]">
              <div class="text-xs font-bold text-ink-2">{{ row.label }}</div>
              <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="rounded-lg bg-danger-50 px-2 py-1 font-medium text-danger-700 line-through decoration-danger-500/60">
                  {{ row.oldVal }}
                </span>
                <span class="font-bold text-subtle">→</span>
                <span class="rounded-lg bg-brand-50 px-2 py-1 font-bold text-brand-700 ring-1 ring-brand-200">
                  {{ row.newVal }}
                </span>
              </div>
            </div>
          </div>
        </div>

        <!-- Bảng thuộc tính bổ sung -->
        <div v-if="selectedMetaEntries.length" class="overflow-hidden rounded-2xl border border-line bg-white">
          <div class="border-b border-line bg-surface-soft px-4 py-3">
            <h3 class="text-xs font-extrabold uppercase tracking-[.06em] text-ink-2">Thông tin đính kèm</h3>
          </div>
          <div class="divide-y divide-line">
            <div v-for="entry in selectedMetaEntries" :key="entry.key" class="grid gap-1 px-4 py-2.5 text-xs sm:grid-cols-[170px_1fr]">
              <div class="font-semibold muted">{{ entry.label }}</div>
              <div class="break-words font-semibold text-ink">{{ entry.value }}</div>
            </div>
          </div>
        </div>

        <!-- Dữ liệu JSON gốc kèm nút sao chép -->
        <div v-if="selectedLog.properties" class="overflow-hidden rounded-2xl border border-line bg-brand-950 text-brand-100">
          <div class="flex items-center justify-between border-b border-white/10 px-4 py-2.5">
            <span class="text-[11px] font-bold uppercase tracking-[.08em] text-brand-200">Dữ liệu JSON</span>
            <button
              type="button"
              class="rounded-lg border border-white/15 bg-white/10 px-2.5 py-1 text-[11px] font-bold text-white transition hover:bg-white/20"
              @click="copyJson"
            >
              {{ copiedJson ? '✓ Đã sao chép' : 'Sao chép JSON' }}
            </button>
          </div>
          <pre class="max-h-72 overflow-auto p-4 font-mono text-[11.5px] leading-relaxed text-brand-100">{{ JSON.stringify(selectedLog.properties, null, 2) }}</pre>
        </div>
      </div>
    </CrudDrawer>

    <!-- Ngăn kéo dọn nhật ký cũ -->
    <CrudDrawer
      v-if="pruneOpen"
      title="Dọn nhật ký cũ"
      subtitle="Xóa vĩnh viễn các dòng nhật ký hoạt động cũ hơn mốc thời gian chọn để tối ưu dung lượng cơ sở dữ liệu."
      @close="pruneOpen = false"
    >
      <form class="space-y-4" @submit.prevent="submitPrune">
        <div class="rounded-2xl border border-warm-200 bg-warm-50 p-4 text-xs leading-5 text-warm-700">
          <strong>Lưu ý:</strong> Thao tác dọn nhật ký sẽ xóa vĩnh viễn các bản ghi cũ hơn mốc chọn và không thể hoàn tác. Chính thao tác dọn dẹp này vẫn sẽ được ghi lại vào nhật ký để đối chiếu.
        </div>

        <div>
          <label class="label">Giữ lại nhật ký trong vòng *</label>
          <select v-model.number="pruneForm.days" class="input" required>
            <option :value="180">180 ngày gần nhất (xóa dữ liệu cũ hơn 6 tháng)</option>
            <option :value="90">90 ngày gần nhất (xóa dữ liệu cũ hơn 3 tháng)</option>
            <option :value="60">60 ngày gần nhất (xóa dữ liệu cũ hơn 2 tháng)</option>
            <option :value="30">30 ngày gần nhất (xóa dữ liệu cũ hơn 1 tháng)</option>
            <option :value="7">7 ngày gần nhất (chỉ giữ lại 1 tuần gần đây)</option>
          </select>
          <p v-if="pruneForm.errors.days" class="error">{{ pruneForm.errors.days }}</p>
        </div>

        <div class="flex items-center justify-end gap-2 pt-2">
          <button type="button" class="btn-soft" @click="pruneOpen = false">Hủy</button>
          <button type="submit" class="btn-danger" :disabled="pruneForm.processing">
            {{ pruneForm.processing ? 'Đang dọn...' : 'Xác nhận dọn nhật ký cũ' }}
          </button>
        </div>
      </form>
    </CrudDrawer>
  </AppLayout>
</template>
