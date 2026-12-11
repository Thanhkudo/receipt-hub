<script setup>
/**
 * Trang Quản lý API & Key mô hình AI (chỉ dành cho tài khoản quản trị toàn hệ thống):
 * toàn bộ API Key & Model được lưu mã hóa AES-256 trong cơ sở dữ liệu;
 * hỗ trợ chọn 1 API đang sử dụng, công tắc dự phòng tự động và kiểm tra kết nối trực tiếp.
 */
import { computed, reactive, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';
import { date, number } from '../../lib/format';

const props = defineProps({
  credentials: { type: Array, default: () => [] },
  providers: { type: Array, default: () => [] },
  fallbackEnabled: { type: Boolean, default: false },
});

const page = usePage();
const providerFilter = ref('');
const open = ref(false);
const editing = ref(null);
const editingRecord = ref(null);
const showSecret = ref(false);
const togglingFallback = ref(false);

/** Trạng thái kiểm tra kết nối theo từng ID bản ghi. */
const testingIds = reactive({});
const testResults = reactive({});

const form = useForm({
  provider: 'gemini',
  name: '',
  model: '',
  api_key: '',
  client_id: '',
  username: '',
  endpoint: '',
  auto_delete: true,
  region: 'de',
  priority: 10,
  is_active: true,
  is_default: false,
  notes: '',
});

/** Cấu hình hiện đang được chọn làm API chính trong DB (nếu có). */
const activeDefault = computed(() => props.credentials.find((c) => c.is_default && c.is_active) || null);

/** Các chỉ số tổng quan nhanh ở đầu trang. */
const stats = computed(() => ({
  total: props.credentials.length,
  active: props.credentials.filter((c) => c.is_active).length,
  totalScans: props.credentials.reduce((sum, c) => sum + Number(c.usage_count || 0), 0),
  issues: props.credentials.filter((c) => c.is_in_cooldown || Boolean(c.last_error_message)).length,
}));

/** Danh sách cấu hình hiển thị sau khi lọc theo hãng. */
const filteredCredentials = computed(() => {
  if (!providerFilter.value) return props.credentials;
  return props.credentials.filter((c) => c.provider === providerFilter.value);
});

/** Thông tin metadata của hãng đang chọn trong form Thêm/Sửa. */
const currentProviderMeta = computed(
  () => props.providers.find((p) => p.key === form.provider) || props.providers[0] || { key: 'gemini', label: 'Google Gemini Vision', suggested_models: [], default_model: '' },
);

/** Đọc CSRF token từ cookie XSRF-TOKEN của Laravel để gọi endpoint kiểm tra kết nối. */
function xsrfToken() {
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  return match ? decodeURIComponent(match[1]) : '';
}

/** Mở ngăn kéo thêm cấu hình API AI mới. */
function create(defaultProvider = 'gemini') {
  editing.value = null;
  editingRecord.value = null;
  showSecret.value = false;
  form.reset();
  form.clearErrors();

  const meta = props.providers.find((p) => p.key === defaultProvider) || props.providers[0];
  form.provider = meta?.key || 'gemini';
  form.model = meta?.default_model || '';
  form.auto_delete = true;
  form.region = 'de';
  form.priority = props.credentials.length === 0 ? 1 : (props.credentials.length + 1) * 10;
  form.is_active = true;
  form.is_default = props.credentials.length === 0;
  open.value = true;
}

/** Mở ngăn kéo chỉnh sửa cấu hình API AI hiện có (để trống ô Key nếu muốn giữ khóa cũ). */
function edit(item) {
  editing.value = item.id;
  editingRecord.value = item;
  showSecret.value = false;
  form.clearErrors();
  Object.assign(form, {
    provider: item.provider,
    name: item.name,
    model: item.model || '',
    api_key: '',
    client_id: '',
    username: '',
    endpoint: item.endpoint || '',
    auto_delete: item.auto_delete !== false,
    region: item.region || 'de',
    priority: item.priority ?? 10,
    is_active: Boolean(item.is_active),
    is_default: Boolean(item.is_default),
    notes: item.notes || '',
  });
  open.value = true;
}

/** Đổi hãng AI trong form và tự điền model mặc định phù hợp. */
function selectProvider(key) {
  form.provider = key;
  const meta = props.providers.find((p) => p.key === key);
  if (!editing.value || editingRecord.value?.provider !== key) {
    form.model = meta?.default_model || '';
  }
  form.clearErrors('provider', 'api_key', 'client_id', 'username', 'model');
}

/** Lưu tạo mới hoặc cập nhật cấu hình API AI. */
function submit() {
  const options = {
    preserveScroll: true,
    onSuccess: () => {
      open.value = false;
      form.api_key = '';
      form.client_id = '';
      form.username = '';
    },
  };
  if (editing.value) {
    form.patch(`/ai-keys/${editing.value}`, options);
  } else {
    form.post('/ai-keys', options);
  }
}

/** Bấm 1 chạm để chọn một cấu hình làm API đang sử dụng duy nhất. */
function activate(item) {
  router.patch(`/ai-keys/${item.id}/activate`, {}, { preserveScroll: true });
}

/** Bật hoặc tạm tắt nhanh một cấu hình API AI. */
function toggleActive(item) {
  router.patch(`/ai-keys/${item.id}/toggle`, {}, { preserveScroll: true });
}

/** Xác nhận và xóa một cấu hình API AI. */
function remove(item) {
  if (confirm(`Xóa cấu hình API "${item.name}"? Thao tác này không thể hoàn tác.`)) {
    router.delete(`/ai-keys/${item.id}`, { preserveScroll: true });
  }
}

/** Bật/tắt chế độ tự động chuyển key dự phòng khi hết lượt / quá tải. */
function toggleFallbackMode() {
  togglingFallback.value = true;
  router.patch(
    '/ai-keys/settings',
    { fallback_enabled: !props.fallbackEnabled },
    {
      preserveScroll: true,
      onFinish: () => { togglingFallback.value = false; },
    },
  );
}

/** Kiểm tra kết nối trực tiếp tới máy chủ hãng AI cho 1 cấu hình key. */
async function testConnection(item) {
  testingIds[item.id] = true;
  delete testResults[item.id];
  try {
    const response = await fetch(`/ai-keys/${item.id}/test`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'X-XSRF-TOKEN': xsrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
      },
    });
    const data = await response.json();
    testResults[item.id] = {
      ok: Boolean(data.ok),
      message: data.message || (data.ok ? 'Kết nối thành công.' : 'Kết nối thất bại.'),
      latency_ms: data.latency_ms ?? null,
    };
    router.reload({ only: ['credentials'] });
  } catch {
    testResults[item.id] = {
      ok: false,
      message: 'Không gọi được kiểm tra kết nối. Vui lòng thử lại.',
      latency_ms: null,
    };
  } finally {
    testingIds[item.id] = false;
  }
}

/** Nhãn màu ngữ nghĩa theo hãng AI. */
function providerBadgeClass(provider) {
  if (provider === 'gemini') return 'badge-green';
  if (provider === 'openai') return 'badge-blue';
  if (provider === 'veryfi') return 'badge-amber';
  return 'badge-slate';
}
</script>

<template>
  <Head title="Quản lý API AI" />
  <AppLayout
    title="Quản lý API & Key AI"
    subtitle="Chọn mô hình AI đang sử dụng, quản lý khóa API được mã hóa an toàn và kiểm tra kết nối trực tiếp."
  >
    <template #actions>
      <button type="button" class="btn-primary" @click="create()">＋ Thêm API Key</button>
    </template>

    <div v-if="page.props.errors?.ai_key" class="mb-4 rounded-2xl border border-danger-200 bg-danger-50 p-4 text-sm font-medium text-danger-700">
      {{ page.props.errors.ai_key }}
    </div>

    <!-- Banner API đang hoạt động & Công tắc chế độ dự phòng -->
    <div class="mb-5 grid gap-4 lg:grid-cols-12">
      <section class="panel relative overflow-hidden p-4 sm:p-5 lg:col-span-7">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-500 to-teal-500"></div>
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <span class="text-[11px] font-extrabold uppercase tracking-[.09em] text-brand-700">API đang sử dụng hiện tại</span>
              <span v-if="activeDefault" class="badge badge-green">● Đang hoạt động</span>
              <span v-else class="badge badge-amber">Chưa chọn API</span>
            </div>

            <template v-if="activeDefault">
              <div class="mt-2 flex flex-wrap items-center gap-2">
                <h2 class="text-lg font-extrabold tracking-tight text-ink sm:text-xl">{{ activeDefault.name }}</h2>
                <span class="badge" :class="providerBadgeClass(activeDefault.provider)">{{ activeDefault.provider_label }}</span>
              </div>
              <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs muted">
                <span>Model: <strong class="font-mono text-ink-2">{{ activeDefault.model || 'Mặc định hãng' }}</strong></span>
                <span v-if="activeDefault.key_hint">Key: <code class="rounded bg-surface-soft px-1.5 py-0.5 font-mono text-[11px] text-ink-2 ring-1 ring-line">{{ activeDefault.key_hint }}</code></span>
                <span>Đã quét: <strong class="tabular-nums text-brand-700">{{ number(activeDefault.usage_count) }}</strong> lượt</span>
              </div>
            </template>

            <template v-else>
              <h2 class="mt-2 text-base font-extrabold text-ink sm:text-lg">Chưa kích hoạt API AI nào</h2>
              <p class="mt-1 text-xs leading-5 muted">
                Hãy bấm <strong>Chọn dùng</strong> trên một cấu hình trong danh sách bên dưới hoặc bấm <strong>＋ Thêm API Key</strong> để kích hoạt tính năng quét hóa đơn.
              </p>
            </template>
          </div>

          <button
            v-if="activeDefault"
            type="button"
            class="btn-soft !min-h-0 shrink-0 !px-3 !py-1.5 text-xs"
            :disabled="Boolean(testingIds[activeDefault.id])"
            @click="testConnection(activeDefault)"
          >
            {{ testingIds[activeDefault.id] ? 'Đang kiểm tra…' : 'Kiểm tra kết nối' }}
          </button>
        </div>

        <div
          v-if="activeDefault && testResults[activeDefault.id]"
          class="mt-3 rounded-xl border px-3.5 py-2.5 text-xs font-semibold"
          :class="testResults[activeDefault.id].ok
            ? 'border-brand-200 bg-brand-50 text-brand-700'
            : 'border-danger-200 bg-danger-50 text-danger-700'"
        >
          {{ testResults[activeDefault.id].ok ? '✓ ' : '✕ ' }}{{ testResults[activeDefault.id].message }}
          <span v-if="testResults[activeDefault.id].latency_ms != null" class="ml-1 font-mono opacity-80">({{ testResults[activeDefault.id].latency_ms }} ms)</span>
        </div>
      </section>

      <!-- Thẻ công tắc chế độ vận hành (1 API cố định vs Dự phòng tự động) -->
      <section class="panel flex flex-col justify-between p-4 sm:p-5 lg:col-span-5">
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <h3 class="text-sm font-extrabold text-ink">Tự chuyển API dự phòng</h3>
              <span :class="fallbackEnabled ? 'badge-blue' : 'badge-slate'" class="badge">
                {{ fallbackEnabled ? 'Đang bật' : 'Đang tắt' }}
              </span>
            </div>
            <p class="mt-1.5 text-xs leading-5 muted">
              <template v-if="!fallbackEnabled">
                <strong>Chế độ cố định (khuyên dùng):</strong> Chỉ dùng duy nhất 1 API đang chọn ở bên trái — không tự chuyển sang hãng/key khác để kiểm soát chi phí.
              </template>
              <template v-else>
                <strong>Chế độ dự phòng đang bật:</strong> Vẫn gọi API đang chọn trước; nếu hết lượt (`429/402`) hoặc quá tải (`503`) sẽ tự chuyển sang key đang bật tiếp theo theo thứ tự ưu tiên.
              </template>
            </p>
          </div>

          <button
            type="button"
            role="switch"
            :aria-checked="fallbackEnabled"
            :disabled="togglingFallback"
            class="relative mt-0.5 inline-flex h-7 w-12 shrink-0 items-center rounded-full transition-colors focus:outline-none"
            :class="fallbackEnabled ? 'bg-brand-600' : 'bg-line-strong'"
            @click="toggleFallbackMode"
          >
            <span
              class="inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform"
              :class="fallbackEnabled ? 'translate-x-6' : 'translate-x-1'"
            ></span>
          </button>
        </div>

        <div class="mt-3 flex items-center gap-2 border-t border-line pt-3 text-[11px] muted">
          <svg class="h-3.5 w-3.5 shrink-0 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2" /><path d="M7 11V7a5 5 0 0 1 10 0v4" /></svg>
          <span>Mọi API Key đều mã hóa AES-256 trong DB và không bao giờ hiển thị lại nguyên văn.</span>
        </div>
      </section>
    </div>

    <!-- 4 chỉ số tóm tắt -->
    <div class="mb-4 grid grid-cols-2 gap-2.5 sm:mb-5 sm:gap-3 xl:grid-cols-4">
      <div class="panel relative overflow-hidden p-3.5 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-500 to-brand-700"></div>
        <p class="text-[10.5px] font-extrabold uppercase tracking-[.07em] muted">Tổng cấu hình</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums text-ink sm:text-2xl">{{ stats.total }}</p>
      </div>
      <div class="panel relative overflow-hidden p-3.5 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-teal-500 to-teal-700"></div>
        <p class="text-[10.5px] font-extrabold uppercase tracking-[.07em] muted">Đang bật</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums text-brand-700 sm:text-2xl">{{ stats.active }}</p>
      </div>
      <div class="panel relative overflow-hidden p-3.5 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-600 to-teal-500"></div>
        <p class="text-[10.5px] font-extrabold uppercase tracking-[.07em] muted">Lượt quét thành công</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums text-ink sm:text-2xl">{{ number(stats.totalScans) }}</p>
      </div>
      <div class="panel relative overflow-hidden p-3.5 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-warm-500 to-danger-500"></div>
        <p class="text-[10.5px] font-extrabold uppercase tracking-[.07em] muted">Key có cảnh báo / lỗi</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums sm:text-2xl" :class="stats.issues > 0 ? 'text-warm-700' : 'text-ink'">{{ stats.issues }}</p>
      </div>
    </div>

    <!-- Danh sách cấu hình API Key -->
    <section class="panel overflow-hidden">
      <div class="flex flex-col gap-3 border-b border-line px-4 py-4 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between sm:px-6">
        <div>
          <h2 class="section-title">Danh sách cấu hình API Key</h2>
          <p class="mt-0.5 text-xs muted">Bấm <strong>Chọn dùng</strong> để chuyển ngay sang API mong muốn · Bấm <strong>Kiểm tra</strong> để test key</p>
        </div>
        <div class="no-scrollbar -mx-1 flex flex-nowrap items-center gap-1.5 overflow-x-auto px-1 pb-0.5 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0">
          <button type="button" class="pill-btn shrink-0" :class="providerFilter === '' ? 'pill-active' : ''" @click="providerFilter = ''">
            Tất cả ({{ credentials.length }})
          </button>
          <button
            v-for="p in providers"
            :key="p.key"
            type="button"
            class="pill-btn shrink-0"
            :class="providerFilter === p.key ? 'pill-active' : ''"
            @click="providerFilter = providerFilter === p.key ? '' : p.key"
          >
            {{ p.short }}
          </button>
        </div>
      </div>

      <!-- Mobile Card View (< md) -->
      <div v-if="filteredCredentials.length" class="divide-y divide-line md:hidden">
        <div
          v-for="item in filteredCredentials"
          :key="'m-' + item.id"
          class="space-y-3 px-4 py-4"
          :class="item.is_default ? 'bg-brand-50/45' : ''"
        >
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0 flex-1">
              <div class="flex flex-wrap items-center gap-1.5">
                <span class="font-extrabold text-ink">{{ item.name }}</span>
                <span class="badge" :class="providerBadgeClass(item.provider)">{{ item.provider_short }}</span>
                <span v-if="item.is_default" class="badge badge-green">● Đang dùng</span>
                <span v-else-if="item.is_in_cooldown" class="badge badge-amber">Tạm nghỉ</span>
                <span v-else-if="item.is_active" class="badge badge-blue">Sẵn sàng</span>
                <span v-else class="badge badge-slate">Đã tắt</span>
              </div>
              <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 font-mono text-[11px] muted">
                <span>{{ item.model || 'Mặc định' }}</span>
                <span v-if="item.key_hint">· {{ item.key_hint }}</span>
                <span>· Ưu tiên #{{ item.priority }}</span>
              </div>
              <div class="mt-1 text-[11px] muted">
                Quét: <strong class="text-brand-700">{{ number(item.usage_count) }}</strong>
                · Lỗi: <strong :class="item.failure_count > 0 ? 'text-danger-700' : 'text-ink-2'">{{ number(item.failure_count) }}</strong>
                <template v-if="item.last_used_at"> · {{ date(item.last_used_at) }}</template>
              </div>
              <p v-if="item.last_error_message" class="mt-1.5 rounded-lg bg-danger-50 px-2.5 py-1.5 text-[11px] font-medium text-danger-700">
                Lỗi gần nhất: {{ item.last_error_message }}
              </p>
            </div>
          </div>

          <div
            v-if="testResults[item.id]"
            class="rounded-xl border px-3 py-2 text-xs font-semibold"
            :class="testResults[item.id].ok ? 'border-brand-200 bg-brand-50 text-brand-700' : 'border-danger-200 bg-danger-50 text-danger-700'"
          >
            {{ testResults[item.id].ok ? '✓ ' : '✕ ' }}{{ testResults[item.id].message }}
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <button
              v-if="!item.is_default"
              type="button"
              class="btn-primary !min-h-0 flex-1 !py-2 text-xs"
              @click="activate(item)"
            >
              Chọn dùng
            </button>
            <button
              type="button"
              class="btn-soft !min-h-0 flex-1 !py-2 text-xs"
              :disabled="Boolean(testingIds[item.id])"
              @click="testConnection(item)"
            >
              {{ testingIds[item.id] ? 'Đang test…' : 'Kiểm tra' }}
            </button>
            <button type="button" class="icon-btn" title="Sửa" aria-label="Sửa cấu hình" @click="edit(item)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
            </button>
            <button type="button" class="icon-btn icon-btn-danger" title="Xóa" aria-label="Xóa cấu hình" @click="remove(item)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
            </button>
          </div>
        </div>
      </div>

      <!-- Desktop Table View (md+) -->
      <div v-if="filteredCredentials.length" class="hidden overflow-x-auto md:block">
        <table class="data-table">
          <thead>
            <tr>
              <th>Cấu hình &amp; Hãng</th>
              <th>Model &amp; Khóa (đã che)</th>
              <th>Trạng thái</th>
              <th>Thống kê &amp; Sức khỏe</th>
              <th class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="item in filteredCredentials"
              :key="item.id"
              :class="item.is_default ? 'bg-brand-50/45' : ''"
            >
              <td>
                <div class="flex items-center gap-2">
                  <span class="font-bold text-ink">{{ item.name }}</span>
                  <span class="badge" :class="providerBadgeClass(item.provider)">{{ item.provider_short }}</span>
                </div>
                <div class="mt-0.5 flex flex-wrap items-center gap-2 text-[11px] muted">
                  <span>Ưu tiên #{{ item.priority }}</span>
                  <span v-if="item.notes" class="max-w-xs truncate">· {{ item.notes }}</span>
                </div>
              </td>

              <td>
                <div class="font-mono text-xs font-bold text-ink">{{ item.model || 'Mặc định hãng' }}</div>
                <div class="mt-0.5 flex flex-wrap items-center gap-1.5">
                  <code v-if="item.key_hint" class="rounded bg-surface-soft px-1.5 py-0.5 font-mono text-[11px] text-ink-2 ring-1 ring-line">{{ item.key_hint }}</code>
                  <span v-if="item.provider === 'tabscanner' && item.region" class="badge badge-slate !py-0">Vùng: {{ item.region }}</span>
                </div>
              </td>

              <td class="whitespace-nowrap">
                <div class="flex flex-col items-start gap-1">
                  <span v-if="item.is_default" class="badge badge-green">● Đang sử dụng</span>
                  <button
                    v-else
                    type="button"
                    class="badge transition hover:brightness-95"
                    :class="item.is_in_cooldown ? 'badge-amber' : (item.is_active ? 'badge-blue' : 'badge-slate')"
                    title="Bấm để bật/tắt cấu hình này"
                    @click="toggleActive(item)"
                  >
                    {{ item.is_in_cooldown ? 'Tạm nghỉ (cooldown)' : (item.is_active ? 'Sẵn sàng' : 'Đã tắt') }}
                  </button>
                </div>
              </td>

              <td>
                <div class="text-xs tabular-nums">
                  <span class="font-bold text-brand-700">{{ number(item.usage_count) }}</span> thành công
                  · <span class="font-bold" :class="item.failure_count > 0 ? 'text-danger-700' : 'muted'">{{ number(item.failure_count) }}</span> lỗi
                </div>
                <div v-if="item.last_used_at" class="mt-0.5 text-[11px] muted">Quét gần nhất: {{ date(item.last_used_at) }}</div>
                <div v-if="testResults[item.id]" class="mt-1 max-w-sm text-[11px] font-semibold" :class="testResults[item.id].ok ? 'text-brand-700' : 'text-danger-700'">
                  {{ testResults[item.id].ok ? '✓ ' : '✕ ' }}{{ testResults[item.id].message }}
                  <span v-if="testResults[item.id].latency_ms != null" class="font-mono opacity-75">({{ testResults[item.id].latency_ms }}ms)</span>
                </div>
                <div v-else-if="item.last_error_message" class="mt-1 max-w-sm truncate text-[11px] font-medium text-danger-700" :title="item.last_error_message">
                  ⚠ {{ item.last_error_message }}
                </div>
              </td>

              <td class="whitespace-nowrap text-right">
                <div class="inline-flex items-center gap-1.5">
                  <button
                    v-if="!item.is_default"
                    type="button"
                    class="rounded-xl bg-brand-600 px-3 py-1.5 text-xs font-bold text-white shadow-xs transition hover:bg-brand-700"
                    @click="activate(item)"
                  >
                    Chọn dùng
                  </button>
                  <button
                    type="button"
                    class="rounded-xl border border-line bg-white px-2.5 py-1.5 text-xs font-bold text-ink-2 transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-700"
                    :disabled="Boolean(testingIds[item.id])"
                    @click="testConnection(item)"
                  >
                    {{ testingIds[item.id] ? 'Đang test…' : 'Kiểm tra' }}
                  </button>
                  <button type="button" class="icon-btn" title="Sửa cấu hình" aria-label="Sửa cấu hình" @click="edit(item)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
                  </button>
                  <button type="button" class="icon-btn icon-btn-danger" title="Xóa cấu hình" aria-label="Xóa cấu hình" @click="remove(item)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-14 text-center">
        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-brand-50 text-brand-600">
          <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4" /></svg>
        </div>
        <p class="mt-3 font-bold text-ink">Chưa có cấu hình API AI nào trong cơ sở dữ liệu</p>
        <p class="mt-1 text-sm muted">Bấm <strong>＋ Thêm API Key</strong> để thêm khóa của Gemini, OpenAI, Veryfi, Mindee hoặc Tabscanner.</p>
        <div class="mt-5 flex flex-wrap justify-center gap-2">
          <button type="button" class="btn-primary" @click="create()">＋ Thêm API Key</button>
        </div>
      </div>
    </section>

    <!-- Ngăn kéo Thêm / Sửa cấu hình API AI -->
    <CrudDrawer
      v-if="open"
      size="lg"
      :title="editing ? 'Cập nhật cấu hình API AI' : 'Thêm cấu hình API AI mới'"
      subtitle="Toàn bộ khóa bí mật được mã hóa AES-256 trước khi lưu vào cơ sở dữ liệu."
      @close="open = false"
    >
      <form class="space-y-4" @submit.prevent="submit">
        <!-- Chọn nhà cung cấp -->
        <div>
          <label class="label">Nhà cung cấp AI / OCR *</label>
          <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
            <button
              v-for="p in providers"
              :key="p.key"
              type="button"
              class="rounded-xl border px-3 py-2 text-xs font-extrabold transition"
              :class="form.provider === p.key
                ? 'border-brand-600 bg-brand-50 text-brand-700 ring-2 ring-brand-600/15'
                : 'border-line bg-white text-ink-2 hover:border-brand-200'"
              @click="selectProvider(p.key)"
            >
              {{ p.short }}
            </button>
          </div>
          <p class="mt-1.5 text-xs muted">{{ currentProviderMeta.description }}</p>
          <p v-if="form.errors.provider" class="error">{{ form.errors.provider }}</p>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
          <div>
            <label class="label">Tên gợi nhớ *</label>
            <input v-model="form.name" class="input" required placeholder="VD: Gemini Chính - Dự án A" />
            <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
          </div>
          <div>
            <label class="label">{{ form.provider === 'mindee' ? 'Model ID (trống = V1)' : 'Tên mô hình (Model)' }}</label>
            <input
              v-model="form.model"
              class="input font-mono text-xs"
              :placeholder="form.provider === 'mindee' ? 'Để trống cho V1 hoặc dán UUID V2' : (currentProviderMeta.default_model || 'Mặc định hãng')"
            />
            <p v-if="form.errors.model" class="error">{{ form.errors.model }}</p>
          </div>
        </div>

        <!-- Gợi ý chọn nhanh Model -->
        <div v-if="currentProviderMeta.suggested_models?.length" class="flex flex-wrap items-center gap-1.5">
          <span class="text-[11px] font-semibold muted">Gợi ý model:</span>
          <button
            v-for="m in currentProviderMeta.suggested_models"
            :key="m"
            type="button"
            class="rounded-lg border px-2 py-0.5 font-mono text-[11px] font-bold transition"
            :class="form.model === m ? 'border-brand-600 bg-brand-600 text-white' : 'border-line bg-surface-soft text-ink-2 hover:border-brand-200'"
            @click="form.model = m"
          >
            {{ m }}
          </button>
        </div>

        <!-- API Key -->
        <div>
          <div class="mb-1 flex items-center justify-between gap-2">
            <label class="label !mb-0">
              API Key {{ editing && editingRecord?.provider === form.provider ? '(để trống để giữ khóa cũ)' : '*' }}
            </label>
            <button type="button" class="text-[11px] font-bold text-brand-600 hover:underline" @click="showSecret = !showSecret">
              {{ showSecret ? 'Ẩn ký tự' : 'Hiện ký tự' }}
            </button>
          </div>
          <input
            v-model="form.api_key"
            :type="showSecret ? 'text' : 'password'"
            class="input font-mono text-xs"
            autocomplete="new-password"
            :required="!editing || editingRecord?.provider !== form.provider"
            :placeholder="editing && editingRecord?.key_hint ? `Đang lưu: ${editingRecord.key_hint}` : 'Dán API Key của hãng tại đây'"
          />
          <p v-if="form.errors.api_key" class="error">{{ form.errors.api_key }}</p>
        </div>

        <!-- Các trường riêng cho Veryfi -->
        <div v-if="form.provider === 'veryfi'" class="space-y-3 rounded-2xl border border-line bg-surface-soft p-4">
          <div class="text-xs font-extrabold uppercase tracking-[.06em] text-ink-2">Thông số bổ sung của Veryfi</div>
          <div class="grid gap-3 sm:grid-cols-2">
            <div>
              <label class="label">Client ID {{ editing && editingRecord?.has_client_id && editingRecord?.provider === 'veryfi' ? '(trống = giữ cũ)' : '*' }}</label>
              <input v-model="form.client_id" :type="showSecret ? 'text' : 'password'" class="input font-mono text-xs" :required="!editing || editingRecord?.provider !== 'veryfi'" placeholder="CLIENT-ID của Veryfi" />
              <p v-if="form.errors.client_id" class="error">{{ form.errors.client_id }}</p>
            </div>
            <div>
              <label class="label">Username {{ editing && editingRecord?.has_username && editingRecord?.provider === 'veryfi' ? '(trống = giữ cũ)' : '*' }}</label>
              <input v-model="form.username" class="input font-mono text-xs" :required="!editing || editingRecord?.provider !== 'veryfi'" placeholder="Username tài khoản Veryfi" />
              <p v-if="form.errors.username" class="error">{{ form.errors.username }}</p>
            </div>
          </div>
          <div>
            <label class="label">Endpoint URL (tùy chọn)</label>
            <input v-model="form.endpoint" type="url" class="input font-mono text-xs" placeholder="https://api.veryfi.com/api/v8/partner/documents/" />
            <p v-if="form.errors.endpoint" class="error">{{ form.errors.endpoint }}</p>
          </div>
          <label class="flex items-center gap-2 text-xs font-semibold text-ink-2">
            <input v-model="form.auto_delete" type="checkbox" class="accent-brand-600" />
            <span>Tự động xóa bản sao hóa đơn trên máy chủ Veryfi sau khi bóc tách (bảo mật)</span>
          </label>
        </div>

        <!-- Trường riêng cho Tabscanner -->
        <div v-if="form.provider === 'tabscanner'" class="rounded-2xl border border-line bg-surface-soft p-4">
          <label class="label">Mã vùng (Region)</label>
          <input v-model="form.region" class="input font-mono text-xs" placeholder="VD: de, us, vn" />
          <p class="mt-1 text-[11px] muted">Giúp Tabscanner tối ưu định dạng ngày và tiền tệ (hóa đơn Đức dùng <code>de</code>).</p>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
          <div>
            <label class="label">Thứ tự ưu tiên (khi bật dự phòng)</label>
            <input v-model.number="form.priority" type="number" min="1" max="999" class="input" required />
            <p class="mt-1 text-[11px] muted">Số nhỏ hơn được ưu tiên gọi trước (VD: 1, 10, 20).</p>
          </div>
          <div class="flex flex-col justify-center gap-2.5 pt-2">
            <label class="flex items-center gap-2 text-sm font-semibold text-ink">
              <input v-model="form.is_default" type="checkbox" class="accent-brand-600" />
              <span>Chọn làm API đang sử dụng ngay</span>
            </label>
            <label class="flex items-center gap-2 text-sm font-semibold text-ink-2">
              <input v-model="form.is_active" type="checkbox" class="accent-brand-600" />
              <span>Kích hoạt (đang bật)</span>
            </label>
          </div>
        </div>

        <div>
          <label class="label">Ghi chú quản trị</label>
          <textarea v-model="form.notes" rows="2" class="input" placeholder="VD: Gói miễn phí 100 bill/tháng, gia hạn ngày 1..."></textarea>
          <p v-if="form.errors.notes" class="error">{{ form.errors.notes }}</p>
        </div>

        <button type="submit" class="btn-primary w-full" :disabled="form.processing">
          {{ editing ? 'Lưu thay đổi' : 'Thêm cấu hình API AI' }}
        </button>
      </form>
    </CrudDrawer>
  </AppLayout>
</template>
