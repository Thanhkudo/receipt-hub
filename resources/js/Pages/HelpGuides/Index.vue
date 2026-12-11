<script setup>
/**
 * Trang cấu hình tài liệu Hướng dẫn sử dụng theo từng màn hình (chỉ dành cho tài khoản toàn quyền).
 * Hiển thị tên màn hình tiếng Việt thay cho URL thô, kết hợp trình soạn thảo trực quan dạng khối
 * và khung Xem trước song song giống hệt sidebar người dùng.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';
import HelpGuideBlockEditor from '../../Components/HelpGuideBlockEditor.vue';
import HelpGuideContent from '../../Components/HelpGuideContent.vue';
import { date } from '../../lib/format';

const props = defineProps({
  guides: { type: Array, default: () => [] },
  suggestedUrls: { type: Array, default: () => [] },
  missingDefaultCount: { type: Number, default: 0 },
  prefillUrl: { type: String, default: '' },
  editId: { type: Number, default: null },
});

const search = ref('');
const statusFilter = ref('');
const open = ref(false);
const editing = ref(null);
const mobileTab = ref('edit'); // 'edit' | 'preview' trên màn hình nhỏ
const previewGuide = ref(null);
const selectedPreset = ref('');
const seedingMissing = ref(false);

const form = useForm({
  url_pattern: '',
  title: '',
  summary: '',
  content: '',
  is_active: true,
  sort_order: 0,
});

const stats = computed(() => ({
  total: props.guides.length,
  active: props.guides.filter((g) => g.is_active).length,
  hidden: props.guides.filter((g) => !g.is_active).length,
}));

const configuredPatterns = computed(() => new Set(props.guides.map((g) => g.url_pattern)));

/** Lọc danh sách hướng dẫn theo tên màn hình, tiêu đề, mô tả hoặc nội dung. */
const filteredGuides = computed(() => {
  const q = search.value.trim().toLowerCase();
  return props.guides.filter((g) => {
    if (statusFilter.value === '1' && !g.is_active) return false;
    if (statusFilter.value === '0' && g.is_active) return false;
    if (q && !`${g.page_label || ''} ${g.title} ${g.summary || ''} ${g.content}`.toLowerCase().includes(q)) return false;
    return true;
  });
});

/** Tên màn hình đang chọn hiển thị trực tiếp ở khung Xem trước. */
const activePageLabel = computed(() => {
  const matched = props.suggestedUrls.find((u) => u.pattern === form.url_pattern);
  return matched ? matched.label : 'Màn hình tùy chỉnh';
});

/** Kiểm tra mẫu đường dẫn có thể mở trực tiếp thành liên kết trang hay không. */
const isDirectLink = (pattern) => !pattern.includes('*') && !pattern.includes('{');

/** Mở cửa sổ tạo mới hướng dẫn sử dụng (tự chọn sẵn màn hình nếu đi từ sidebar). */
function create(initialUrl = '') {
  editing.value = null;
  mobileTab.value = 'edit';
  form.reset();
  form.clearErrors();
  form.is_active = true;
  form.sort_order = 0;

  if (initialUrl) {
    form.url_pattern = initialUrl;
    const matched = props.suggestedUrls.find((u) => u.pattern === initialUrl);
    selectedPreset.value = matched ? matched.pattern : '__custom__';
    if (matched) {
      form.title = `Hướng dẫn ${matched.label}`;
    }
  } else {
    const firstUnconfigured = props.suggestedUrls.find((u) => !configuredPatterns.value.has(u.pattern));
    if (firstUnconfigured) {
      selectedPreset.value = firstUnconfigured.pattern;
      form.url_pattern = firstUnconfigured.pattern;
      form.title = `Hướng dẫn ${firstUnconfigured.label}`;
    } else {
      selectedPreset.value = '__custom__';
      form.url_pattern = '';
    }
  }

  open.value = true;
}

/** Nạp dữ liệu hướng dẫn hiện có vào trình soạn thảo trực quan. */
function edit(guide) {
  editing.value = guide.id;
  mobileTab.value = 'edit';
  Object.assign(form, {
    url_pattern: guide.url_pattern,
    title: guide.title,
    summary: guide.summary || '',
    content: guide.content,
    is_active: Boolean(guide.is_active),
    sort_order: guide.sort_order ?? 0,
  });
  const matched = props.suggestedUrls.find((u) => u.pattern === guide.url_pattern);
  selectedPreset.value = matched ? matched.pattern : '__custom__';
  form.clearErrors();
  open.value = true;
}

/** Cập nhật URL áp dụng khi chọn tên màn hình trong danh sách gợi ý. */
function onSelectScreen() {
  if (selectedPreset.value === '__custom__') {
    if (props.suggestedUrls.some((u) => u.pattern === form.url_pattern)) {
      form.url_pattern = '';
    }
    return;
  }
  form.url_pattern = selectedPreset.value;
  const matched = props.suggestedUrls.find((u) => u.pattern === selectedPreset.value);
  if (matched && (!editing.value || !form.title.trim())) {
    form.title = `Hướng dẫn ${matched.label}`;
  }
}

/** Lưu tạo mới hoặc cập nhật hướng dẫn sử dụng. */
function submit() {
  const options = { onSuccess: () => { open.value = false; } };
  if (editing.value) {
    form.patch(`/help-guides/${editing.value}`, options);
  } else {
    form.post('/help-guides', options);
  }
}

/** Bật hoặc tạm ẩn nhanh một hướng dẫn ngay trên bảng danh sách. */
function toggleActive(guide) {
  router.patch(`/help-guides/${guide.id}/toggle`, {}, { preserveScroll: true });
}

/** Tự động bổ sung hướng dẫn mẫu cho tất cả các trang còn thiếu mà không ghi đè bài đã chỉnh sửa. */
function seedMissing() {
  if (seedingMissing.value) return;
  seedingMissing.value = true;
  router.post('/help-guides/seed-missing', {}, {
    preserveScroll: true,
    onFinish: () => { seedingMissing.value = false; },
  });
}

/** Xác nhận và xóa một cấu hình hướng dẫn. */
function remove(guide) {
  if (confirm(`Xóa hướng dẫn của màn hình "${guide.page_label || guide.title}"?`)) {
    router.delete(`/help-guides/${guide.id}`, { preserveScroll: true });
  }
}

function handleEscape(event) {
  if (event.key === 'Escape' && open.value) {
    open.value = false;
  }
}

onMounted(() => {
  window.addEventListener('keydown', handleEscape);

  if (props.editId) {
    const target = props.guides.find((g) => g.id === props.editId);
    if (target) {
      edit(target);
      return;
    }
  }
  if (props.prefillUrl) {
    const existing = props.guides.find((g) => g.url_pattern === props.prefillUrl);
    if (existing) {
      edit(existing);
    } else {
      create(props.prefillUrl);
    }
  }
});

onBeforeUnmount(() => window.removeEventListener('keydown', handleEscape));
</script>

<template>
  <Head title="Cấu hình hướng dẫn sử dụng" />
  <AppLayout title="Hướng dẫn sử dụng" subtitle="Soạn thảo và quản lý tài liệu hướng dẫn hiển thị trên thanh bên phải cho từng màn hình trong hệ thống.">
    <template #actions>
      <button
        v-if="missingDefaultCount > 0"
        type="button"
        class="btn-soft border-brand-200 bg-brand-50 text-brand-700 hover:bg-brand-100"
        :disabled="seedingMissing"
        @click="seedMissing"
      >
        {{ seedingMissing ? 'Đang bổ sung…' : `✦ Bổ sung ${missingDefaultCount} trang còn thiếu` }}
      </button>
      <button type="button" class="btn-primary" @click="create()">＋ Thêm hướng dẫn</button>
    </template>

    <!-- 3 thẻ thống kê tóm tắt -->
    <div class="mb-5 grid gap-3 sm:grid-cols-3">
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-500 to-brand-700"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Tổng màn hình đã cấu hình</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-ink">{{ stats.total }}</p>
      </div>
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-teal-500 to-teal-700"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Đang hiển thị</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-brand-700">{{ stats.active }}</p>
      </div>
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-800 to-brand-900"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Đang tạm ẩn</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums muted">{{ stats.hidden }}</p>
      </div>
    </div>

    <!-- Bảng danh sách hướng dẫn theo tên màn hình -->
    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Danh sách hướng dẫn theo màn hình</h2>
          <p class="mt-0.5 text-xs muted">
            Hiển thị {{ filteredGuides.length }} / {{ guides.length }} màn hình · bấm vào trạng thái để bật/tắt nhanh
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <div class="relative w-full sm:w-64">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <input v-model="search" type="search" class="input !py-1.5 pl-8 text-xs" placeholder="Tìm tên màn hình, tiêu đề..." />
          </div>
          <button type="button" class="pill-btn" :class="statusFilter === '' ? 'pill-active' : ''" @click="statusFilter = ''">Tất cả</button>
          <button type="button" class="pill-btn" :class="statusFilter === '1' ? 'pill-active' : ''" @click="statusFilter = statusFilter === '1' ? '' : '1'">Đang bật</button>
          <button type="button" class="pill-btn" :class="statusFilter === '0' ? 'pill-active' : ''" @click="statusFilter = statusFilter === '0' ? '' : '0'">Tạm ẩn</button>
        </div>
      </div>

      <div v-if="filteredGuides.length" class="overflow-x-auto">
        <table class="data-table">
          <thead>
            <tr>
              <th>Màn hình áp dụng</th>
              <th>Tiêu đề &amp; tóm tắt</th>
              <th>Trạng thái</th>
              <th>Cập nhật</th>
              <th class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="g in filteredGuides" :key="g.id">
              <td class="whitespace-nowrap">
                <div class="font-bold text-ink">{{ g.page_label || 'Màn hình tùy chỉnh' }}</div>
                <Link v-if="isDirectLink(g.url_pattern)" :href="g.url_pattern" class="mt-1 inline-block text-[11px] font-semibold text-brand-600 hover:underline">
                  Mở màn hình này →
                </Link>
                <span v-else class="mt-1 inline-block text-[11px] muted">Áp dụng cho mọi trang chi tiết</span>
              </td>
              <td class="max-w-md">
                <div class="font-semibold text-ink-2">{{ g.title }}</div>
                <div v-if="g.summary" class="mt-0.5 line-clamp-2 text-xs muted">{{ g.summary }}</div>
              </td>
              <td>
                <button
                  type="button"
                  class="badge cursor-pointer transition hover:brightness-95"
                  :class="g.is_active ? 'badge-green' : 'badge-slate'"
                  title="Bấm để bật hoặc tạm ẩn nhanh"
                  @click="toggleActive(g)"
                >
                  {{ g.is_active ? '● Đang bật' : 'Tạm ẩn' }}
                </button>
              </td>
              <td class="whitespace-nowrap text-xs muted">
                <div>{{ g.updated_at ? date(g.updated_at) : '—' }}</div>
                <div v-if="g.updater?.name || g.creator?.name" class="mt-0.5 text-[11px]">
                  {{ g.updater?.name || g.creator?.name }}
                </div>
              </td>
              <td class="whitespace-nowrap text-right">
                <div class="inline-flex items-center gap-1.5">
                  <button type="button" class="icon-btn" title="Xem trước nội dung" aria-label="Xem trước" @click="previewGuide = g">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" /><circle cx="12" cy="12" r="3" /></svg>
                  </button>
                  <button type="button" class="icon-btn" title="Sửa hướng dẫn" aria-label="Sửa hướng dẫn" @click="edit(g)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
                  </button>
                  <button type="button" class="icon-btn icon-btn-danger" title="Xóa hướng dẫn" aria-label="Xóa hướng dẫn" @click="remove(g)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-14 text-center">
        <p class="font-bold text-ink">Chưa có hướng dẫn phù hợp</p>
        <p class="mt-1 text-sm muted">{{ search || statusFilter ? 'Thử thay đổi từ khóa hoặc bộ lọc trạng thái.' : 'Tạo hướng dẫn đầu tiên để người dùng xem nhanh ở thanh header.' }}</p>
        <button v-if="!search && !statusFilter" type="button" class="btn-primary mt-4" @click="create()">＋ Thêm hướng dẫn</button>
      </div>
    </section>

    <!-- Cửa sổ soạn thảo trực quan rộng có Xem trước song song -->
    <div v-if="open" class="fixed inset-0 z-50 flex items-center justify-center bg-brand-950/55 p-2 backdrop-blur-[2px] sm:p-5" @click.self="open = false">
      <div class="animate-fade-up flex max-h-[94vh] w-full max-w-6xl flex-col overflow-hidden rounded-3xl border border-line bg-white shadow-2xl">
        <!-- Header modal soạn thảo -->
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line bg-gradient-to-r from-surface-soft to-white px-5 py-4 sm:px-6">
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <h2 class="text-lg font-extrabold tracking-tight text-ink">
                {{ editing ? 'Chỉnh sửa hướng dẫn sử dụng' : 'Thêm hướng dẫn sử dụng mới' }}
              </h2>
              <span class="badge badge-green hidden sm:inline-flex">{{ activePageLabel }}</span>
            </div>
            <p class="mt-0.5 text-xs muted">Soạn nội dung theo từng khối trực quan bên trái và xem trước ngay bên phải.</p>
          </div>

          <div class="flex items-center gap-2">
            <!-- Tab chuyển Soạn thảo / Xem trước cho màn hình nhỏ hơn lg -->
            <div class="inline-flex rounded-xl border border-line bg-surface-soft p-0.5 text-xs font-bold lg:hidden">
              <button type="button" class="rounded-lg px-3 py-1" :class="mobileTab === 'edit' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted'" @click="mobileTab = 'edit'">Soạn thảo</button>
              <button type="button" class="rounded-lg px-3 py-1" :class="mobileTab === 'preview' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted'" @click="mobileTab = 'preview'">Xem trước</button>
            </div>
            <span class="kbd-chip hidden sm:inline-flex">ESC</span>
            <button
              type="button"
              class="flex h-8 w-8 items-center justify-center rounded-xl border border-line bg-white text-muted transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-600"
              aria-label="Đóng"
              @click="open = false"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
            </button>
          </div>
        </div>

        <!-- Thân modal chia 2 cột: Trình soạn thảo khối + Xem trước trực tiếp -->
        <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="submit">
          <div class="grid min-h-0 flex-1 lg:grid-cols-12">
            <!-- Cột trái: Biểu mẫu & Trình soạn thảo trực quan -->
            <div
              class="space-y-4 overflow-y-auto p-5 sm:p-6 lg:col-span-7 lg:border-r lg:border-line"
              :class="mobileTab === 'preview' ? 'hidden lg:block' : 'block'"
            >
              <!-- Chọn màn hình theo tên tiếng Việt -->
              <div class="grid gap-3 sm:grid-cols-2">
                <div class="sm:col-span-2">
                  <label class="label">Màn hình áp dụng *</label>
                  <select v-model="selectedPreset" class="input" @change="onSelectScreen">
                    <option v-for="item in suggestedUrls" :key="item.pattern" :value="item.pattern">
                      {{ item.label }}{{ configuredPatterns.has(item.pattern) && (!editing || form.url_pattern !== item.pattern) ? ' (Đã có hướng dẫn)' : '' }}
                    </option>
                    <option value="__custom__">Khác — tự nhập đường dẫn tùy chỉnh...</option>
                  </select>
                  <p v-if="form.errors.url_pattern && selectedPreset !== '__custom__'" class="error">{{ form.errors.url_pattern }}</p>
                </div>

                <!-- Chỉ hiện ô nhập đường dẫn khi người dùng chọn "Khác" -->
                <div v-if="selectedPreset === '__custom__'" class="sm:col-span-2">
                  <label class="label">Đường dẫn tùy chỉnh *</label>
                  <input
                    v-model="form.url_pattern"
                    class="input font-mono text-sm"
                    placeholder="VD: /invoices/* hoặc /trang-tuy-chinh"
                    required
                  />
                  <p class="mt-1 text-[11px] muted">Hỗ trợ nhập đường dẫn chính xác hoặc dùng dấu <code>*</code> cho nhóm trang con.</p>
                  <p v-if="form.errors.url_pattern" class="error">{{ form.errors.url_pattern }}</p>
                </div>

                <div>
                  <label class="label">Tiêu đề hướng dẫn *</label>
                  <input v-model="form.title" class="input" placeholder="VD: Hướng dẫn Quét hóa đơn mới" required />
                  <p v-if="form.errors.title" class="error">{{ form.errors.title }}</p>
                </div>

                <div class="grid grid-cols-[1fr_92px] gap-2">
                  <div>
                    <label class="label">Trạng thái</label>
                    <button
                      type="button"
                      class="flex h-[42px] w-full items-center justify-center gap-1.5 rounded-xl border text-xs font-bold transition"
                      :class="form.is_active ? 'border-brand-600 bg-brand-50 text-brand-700' : 'border-line bg-surface-soft text-muted'"
                      @click="form.is_active = !form.is_active"
                    >
                      <span>{{ form.is_active ? '● Đang bật' : 'Đang tạm ẩn' }}</span>
                    </button>
                  </div>
                  <div>
                    <label class="label">Ưu tiên</label>
                    <input v-model.number="form.sort_order" type="number" min="0" max="9999" class="input tabular-nums" />
                  </div>
                </div>

                <div class="sm:col-span-2">
                  <label class="label">Mô tả tóm tắt ngắn</label>
                  <input v-model="form.summary" class="input" placeholder="1–2 câu ngắn giới thiệu nhanh chức năng của màn hình..." />
                  <p v-if="form.errors.summary" class="error">{{ form.errors.summary }}</p>
                </div>
              </div>

              <!-- Trình soạn thảo trực quan theo khối -->
              <HelpGuideBlockEditor v-model="form.content" />
              <p v-if="form.errors.content" class="error">{{ form.errors.content }}</p>
            </div>

            <!-- Cột phải: Khung Xem trước trực tiếp giống sidebar người dùng -->
            <div
              class="flex min-h-0 flex-col bg-surface-soft lg:col-span-5"
              :class="mobileTab === 'edit' ? 'hidden lg:flex' : 'flex'"
            >
              <div class="border-b border-line bg-white/85 px-5 py-3.5">
                <div class="flex items-center gap-2">
                  <span class="text-[10px] font-extrabold uppercase tracking-[.14em] text-brand-600">Xem trước trực tiếp</span>
                  <span class="rounded-md bg-brand-100/80 px-2 py-0.5 text-[10px] font-bold text-brand-700">{{ activePageLabel }}</span>
                </div>
                <h3 class="mt-1 text-base font-extrabold text-ink">{{ form.title || 'Tiêu đề hướng dẫn...' }}</h3>
              </div>

              <div class="flex-1 overflow-y-auto p-5">
                <div v-if="form.summary" class="mb-4 rounded-xl border border-brand-200/80 bg-brand-50/70 px-3.5 py-3 text-xs leading-5 font-medium text-brand-700">
                  {{ form.summary }}
                </div>
                <HelpGuideContent v-if="form.content.trim()" :content="form.content" />
                <div v-else class="rounded-2xl border border-dashed border-line-strong bg-white px-5 py-12 text-center text-xs muted">
                  Nội dung bạn soạn bên trái sẽ hiển thị trực tiếp tại đây.
                </div>
              </div>
            </div>
          </div>

          <!-- Footer lưu thay đổi -->
          <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line bg-white px-5 py-3.5 sm:px-6">
            <span class="text-xs muted">
              Sau khi lưu, nội dung sẽ cập nhật ngay trên nút <strong>Hướng dẫn</strong> ở header.
            </span>
            <div class="flex items-center gap-2">
              <button type="button" class="btn-soft" @click="open = false">Hủy</button>
              <button type="submit" class="btn-primary min-w-[160px]" :disabled="form.processing">
                {{ form.processing ? 'Đang lưu...' : (editing ? 'Lưu thay đổi' : 'Tạo hướng dẫn') }}
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>

    <!-- Ngăn kéo xem trước nhanh từ danh sách -->
    <CrudDrawer
      v-if="previewGuide"
      :title="previewGuide.title"
      :subtitle="`Xem trước hiển thị cho màn hình: ${previewGuide.page_label || 'Trang hiện tại'}`"
      @close="previewGuide = null"
    >
      <div v-if="previewGuide.summary" class="mb-4 rounded-xl border border-brand-200/80 bg-brand-50/70 px-3.5 py-3 text-xs leading-5 font-medium text-brand-700">
        {{ previewGuide.summary }}
      </div>
      <HelpGuideContent :content="previewGuide.content" />
      <div class="mt-6 border-t border-line pt-4">
        <button type="button" class="btn-primary w-full" @click="const g = previewGuide; previewGuide = null; edit(g)">
          Chỉnh sửa hướng dẫn này
        </button>
      </div>
    </CrudDrawer>
  </AppLayout>
</template>
