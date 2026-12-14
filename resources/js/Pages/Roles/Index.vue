<script setup>
/**
 * Trang Quản lý Vai trò & Phân quyền (`/roles`):
 * cấu hình ma trận 14 quyền nghiệp vụ, chọn phạm vi dữ liệu 3 tầng, nhân bản nhanh, bật/tắt và xóa vai trò tùy chỉnh.
 */
import { computed, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';

const props = defineProps({
  roles: { type: Array, default: () => [] },
  permissionGroups: { type: Array, default: () => [] },
  allPermissionCodes: { type: Array, default: () => [] },
  grantablePermissions: { type: Array, default: () => [] },
  dataScopes: { type: Array, default: () => [] },
  presetRoles: { type: Array, default: () => [] },
});

const page = usePage();
const search = ref('');
const scopeFilter = ref('');

const open = ref(false);
const editing = ref(null);
const editingIsSystem = ref(false);
const editingOriginalSlug = ref('');
const slugOption = ref('__auto__');

const form = useForm({
  name: '',
  slug: '__auto__',
  description: '',
  data_scope: 'assigned_branches',
  permissions: [],
  is_active: true,
});

/** Quy tắc quyền ngụ ý giữa quyền thao tác mạnh và quyền xem tương ứng. */
const IMPLIED_PARENT = {
  'invoices.update': 'invoices.view',
  'invoices.delete': 'invoices.view',
  'companies.update': 'companies.view',
  'restaurants.manage': 'restaurants.view',
  'suppliers.manage': 'suppliers.view',
  'users.manage': 'users.view',
  'activity_logs.prune': 'activity_logs.view',
};

const totalPermissions = computed(() => props.allPermissionCodes.length || 21);
const grantableSet = computed(() => new Set(
  props.grantablePermissions.length ? props.grantablePermissions : props.allPermissionCodes,
));
const canGrant = (code) => grantableSet.value.has(code);

const scopeMetaMap = computed(() => {
  const map = {};
  for (const s of props.dataScopes) {
    map[s.value] = s;
  }
  return map;
});

/** Nhãn hiển thị ngắn cho phạm vi dữ liệu. */
function scopeLabel(scope) {
  return scopeMetaMap.value[scope]?.label || scope;
}

/** Màu badge tương ứng với 3 tầng phạm vi dữ liệu. */
function scopeBadgeClass(scope) {
  if (scope === 'all_company') return 'badge-green';
  if (scope === 'assigned_branches') return 'badge-blue';
  return 'badge-amber';
}

/** Chuyển chuỗi tiếng Việt có dấu sang slug chuẩn URL để xem trước mã tự sinh. */
function toSlug(value) {
  return String(value || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/đ/gi, 'd')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 72);
}

/** Tập mã định danh đã được các vai trò khác sử dụng (trừ vai trò đang sửa). */
const usedSlugs = computed(() => new Set(
  props.roles
    .filter((r) => r.id !== editing.value)
    .map((r) => r.slug),
));

/** Kiểm tra slug hiện tại của vai trò đang sửa có nằm trong danh sách mẫu gợi ý hay không. */
const hasCurrentCustomSlugOption = computed(() =>
  Boolean(editing.value && !editingIsSystem.value && editingOriginalSlug.value && !props.presetRoles.some((p) => p.slug === editingOriginalSlug.value)),
);

/** Xem trước mã định danh thực tế sẽ lưu vào hệ thống (chỉ đọc, không cần nhập tay). */
const previewSlug = computed(() => {
  if (editingIsSystem.value) return form.slug;
  if (slugOption.value === '__auto__') {
    const base = toSlug(form.name) || 'vai-tro';
    if (!usedSlugs.value.has(base)) return base;
    let suffix = 2;
    while (usedSlugs.value.has(`${base}-${suffix}`)) suffix += 1;
    return `${base}-${suffix}`;
  }
  return slugOption.value;
});

/** Áp dụng mã định danh từ danh sách chọn sẵn; khi tạo mới tự điền gợi ý tên/mô tả/phạm vi/quyền tương ứng. */
function handleSlugOptionChange() {
  form.slug = slugOption.value;
  if (editing.value || slugOption.value === '__auto__') return;

  const preset = props.presetRoles.find((p) => p.slug === slugOption.value);
  if (!preset) return;

  form.name = preset.name;
  form.description = preset.description;
  form.data_scope = preset.data_scope;
  form.permissions = preset.permissions.filter((code) => canGrant(code));
}

/** Lọc danh sách vai trò theo từ khóa và phạm vi dữ liệu. */
const filteredRoles = computed(() => {
  const q = search.value.trim().toLowerCase();
  return props.roles.filter((r) => {
    if (scopeFilter.value && r.data_scope !== scopeFilter.value) return false;
    if (q) {
      const hay = `${r.name} ${r.slug} ${r.description || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });
});

/** Số liệu thống kê tổng quan cho 3 thẻ KPI phía trên. */
const stats = computed(() => ({
  total: props.roles.length,
  active: props.roles.filter((r) => r.is_active).length,
  assignedUsers: props.roles.reduce((sum, r) => sum + Number(r.users_count || 0), 0),
}));

/** Đếm số quyền đã chọn của một vai trò. */
function permissionCount(role) {
  return Array.isArray(role.permissions) ? role.permissions.length : 0;
}

/** Mở ngăn kéo tạo vai trò mới. */
function create() {
  editing.value = null;
  editingIsSystem.value = false;
  editingOriginalSlug.value = '';
  slugOption.value = '__auto__';
  form.reset();
  form.slug = '__auto__';
  form.data_scope = 'assigned_branches';
  form.permissions = ['dashboard.view', 'receipts.scan', 'invoices.view'];
  form.is_active = true;
  form.clearErrors();
  open.value = true;
}

/** Mở ngăn kéo chỉnh sửa vai trò hiện có. */
function edit(role) {
  if (role.can_manage === false) return;
  editing.value = role.id;
  editingIsSystem.value = Boolean(role.is_system);
  editingOriginalSlug.value = role.slug;
  slugOption.value = role.slug;
  Object.assign(form, {
    name: role.name,
    slug: role.slug,
    description: role.description || '',
    data_scope: role.data_scope || 'all_company',
    permissions: Array.isArray(role.permissions) ? [...role.permissions] : [],
    is_active: Boolean(role.is_active),
  });
  form.clearErrors();
  open.value = true;
}

/** Kiểm tra một mã quyền có đang được chọn trong form hay không. */
function hasPerm(code) {
  return form.permissions.includes(code);
}

/** Bật/tắt một mã quyền kèm tự động đồng bộ quyền ngụ ý (manage -> view). */
function togglePermission(code) {
  if (!canGrant(code)) return;
  const set = new Set(form.permissions);
  if (set.has(code)) {
    set.delete(code);
    // Nếu bỏ quyền xem cơ bản, tự bỏ các quyền sửa/xóa/quản lý phụ thuộc
    for (const [strong, base] of Object.entries(IMPLIED_PARENT)) {
      if (base === code) {
        set.delete(strong);
      }
    }
  } else {
    set.add(code);
    if (IMPLIED_PARENT[code] && canGrant(IMPLIED_PARENT[code])) {
      set.add(IMPLIED_PARENT[code]);
    }
  }
  form.permissions = [...set];
}

/** Kiểm tra tất cả quyền được phép cấp trong một nhóm đã được chọn hay chưa. */
function isGroupAllSelected(group) {
  const allowed = group.items.filter((item) => canGrant(item.code));
  return allowed.length > 0 && allowed.every((item) => form.permissions.includes(item.code));
}

/** Đếm số quyền đang chọn trong một nhóm. */
function groupSelectedCount(group) {
  return group.items.filter((item) => form.permissions.includes(item.code)).length;
}

/** Chọn hoặc bỏ chọn toàn bộ quyền được phép cấp của một nhóm. */
function toggleGroup(group) {
  const allowed = group.items.filter((item) => canGrant(item.code));
  if (!allowed.length) return;
  const set = new Set(form.permissions);
  if (isGroupAllSelected(group)) {
    for (const item of allowed) {
      set.delete(item.code);
    }
  } else {
    for (const item of allowed) {
      set.add(item.code);
    }
  }
  form.permissions = [...set];
}

/** Chọn toàn bộ quyền mà tài khoản hiện tại được phép cấp. */
function selectAllPermissions() {
  form.permissions = props.allPermissionCodes.filter((code) => canGrant(code));
}

/** Bỏ chọn toàn bộ quyền trong form. */
function clearAllPermissions() {
  form.permissions = [];
}

/** Lưu vai trò mới hoặc cập nhật vai trò đang mở. */
function submit() {
  const options = { onSuccess: () => { open.value = false; } };
  if (editing.value) {
    form.patch(`/roles/${editing.value}`, options);
  } else {
    form.post('/roles', options);
  }
}

/** Nhân bản nhanh một vai trò có sẵn. */
function duplicateRole(role) {
  router.post(`/roles/${role.id}/duplicate`, {}, { preserveScroll: true });
}

/** Bật hoặc tạm dừng nhanh hiệu lực vai trò. */
function toggleRole(role) {
  const actionLabel = role.is_active ? 'tạm dừng' : 'kích hoạt lại';
  if (role.is_active && role.users_count > 0) {
    if (!confirm(`Tạm dừng vai trò "${role.name}"? ${role.users_count} tài khoản đang gắn vai trò này sẽ tạm mất quyền truy cập ngay lập tức.`)) {
      return;
    }
  }
  router.patch(`/roles/${role.id}/toggle`, {}, { preserveScroll: true, onError: () => alert(`Không thể ${actionLabel} vai trò.`) });
}

/** Xác nhận và xóa vai trò tùy chỉnh chưa có người dùng. */
function removeRole(role) {
  if (role.is_system || role.users_count > 0) return;
  if (confirm(`Xóa vai trò "${role.name}"? Thao tác này không thể hoàn tác.`)) {
    router.delete(`/roles/${role.id}`, { preserveScroll: true });
  }
}
</script>

<template>
  <Head title="Vai trò & Phân quyền" />
  <AppLayout title="Vai trò & Phân quyền" subtitle="Cấu hình ma trận quyền chức năng và phạm vi dữ liệu 3 tầng cho nhân viên theo từng vị trí.">
    <template #actions>
      <button class="btn-primary" @click="create">＋ Tạo vai trò</button>
    </template>

    <div v-if="page.props.errors?.role" class="mb-4 rounded-2xl border border-danger-200 bg-danger-50 p-4 text-sm font-medium text-danger-700">
      {{ page.props.errors.role }}
    </div>

    <!-- 3 thẻ KPI tổng quan -->
    <div class="mb-4 grid grid-cols-3 gap-2.5 sm:mb-5 sm:gap-3">
      <div class="panel relative overflow-hidden p-3 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-500 to-brand-700"></div>
        <p class="text-[10px] font-extrabold uppercase tracking-[.06em] muted sm:text-[11px]">Tổng vai trò</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums text-ink sm:mt-2 sm:text-2xl">{{ stats.total }}</p>
      </div>
      <div class="panel relative overflow-hidden p-3 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-teal-500 to-teal-700"></div>
        <p class="text-[10px] font-extrabold uppercase tracking-[.06em] muted sm:text-[11px]">Đang bật</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums text-brand-700 sm:mt-2 sm:text-2xl">{{ stats.active }}</p>
      </div>
      <div class="panel relative overflow-hidden p-3 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-800 to-brand-900"></div>
        <p class="text-[10px] font-extrabold uppercase tracking-[.06em] muted sm:text-[11px]">Tài khoản đã gán</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums text-ink sm:mt-2 sm:text-2xl">{{ stats.assignedUsers }}</p>
      </div>
    </div>

    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Danh sách vai trò</h2>
          <p class="mt-0.5 text-xs muted">Hiển thị {{ filteredRoles.length }} / {{ roles.length }} vai trò · Thay đổi có hiệu lực ngay lập tức</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <div class="relative w-full sm:w-56">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <input v-model="search" type="search" class="input !py-1.5 pl-8 text-xs" placeholder="Tìm tên, mã vai trò…" />
          </div>
          <select v-model="scopeFilter" class="input !w-auto min-w-44 !py-1.5 text-xs">
            <option value="">Tất cả phạm vi dữ liệu</option>
            <option v-for="s in dataScopes" :key="s.value" :value="s.value">{{ s.label }}</option>
          </select>
        </div>
      </div>

      <!-- Giao diện thẻ gọn trên mobile -->
      <div v-if="filteredRoles.length" class="divide-y divide-line md:hidden">
        <div v-for="role in filteredRoles" :key="'m-' + role.id" class="px-4 py-3.5">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0 flex-1">
              <div class="flex flex-wrap items-center gap-1.5">
                <span class="font-bold text-ink">{{ role.name }}</span>
                <span v-if="role.is_system" class="badge badge-slate">Mặc định</span>
                <span :class="role.is_active ? 'badge-green' : 'badge-slate'" class="badge">
                  {{ role.is_active ? 'Đang bật' : 'Tạm dừng' }}
                </span>
              </div>
              <p v-if="role.description" class="mt-1 text-xs leading-relaxed muted">{{ role.description }}</p>
              <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
                <span :class="scopeBadgeClass(role.data_scope)" class="badge">{{ scopeLabel(role.data_scope) }}</span>
                <span class="badge badge-slate tabular-nums">{{ permissionCount(role) }}/{{ totalPermissions }} quyền</span>
                <span class="text-[11px] font-semibold muted tabular-nums">{{ role.users_count }} tài khoản</span>
              </div>
            </div>
            <div v-if="role.can_manage !== false" class="flex shrink-0 items-center gap-1">
              <button type="button" class="icon-btn" title="Chỉnh sửa vai trò" aria-label="Chỉnh sửa vai trò" @click="edit(role)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
              </button>
              <button type="button" class="icon-btn" title="Nhân bản vai trò" aria-label="Nhân bản vai trò" @click="duplicateRole(role)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" /><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" /></svg>
              </button>
              <button
                v-if="!role.is_system && role.users_count === 0"
                type="button"
                class="icon-btn icon-btn-danger"
                title="Xóa vai trò"
                aria-label="Xóa vai trò"
                @click="removeRole(role)"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
              </button>
            </div>
            <span v-else class="badge badge-slate shrink-0">Chỉ xem</span>
          </div>
        </div>
      </div>

      <!-- Giao diện bảng trên desktop -->
      <div v-if="filteredRoles.length" class="hidden overflow-x-auto md:block">
        <table class="data-table">
          <thead>
            <tr>
              <th>Vai trò</th>
              <th>Phạm vi dữ liệu</th>
              <th>Quyền chức năng</th>
              <th class="text-center">Tài khoản</th>
              <th>Trạng thái</th>
              <th class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="role in filteredRoles" :key="role.id">
              <td class="max-w-xs">
                <div class="flex flex-wrap items-center gap-1.5">
                  <span class="font-bold text-ink">{{ role.name }}</span>
                  <span v-if="role.is_system" class="badge badge-slate">Mặc định</span>
                </div>
                <div class="mt-0.5 font-mono text-[11px] text-subtle">{{ role.slug }}</div>
                <p v-if="role.description" class="mt-1 line-clamp-2 text-xs leading-5 muted">{{ role.description }}</p>
              </td>
              <td>
                <span :class="scopeBadgeClass(role.data_scope)" class="badge">{{ scopeLabel(role.data_scope) }}</span>
              </td>
              <td>
                <div class="flex items-center gap-2.5">
                  <div class="h-1.5 w-20 overflow-hidden rounded-full bg-line">
                    <div
                      class="h-full rounded-full bg-brand-600 transition-all"
                      :style="{ width: Math.round((permissionCount(role) / totalPermissions) * 100) + '%' }"
                    ></div>
                  </div>
                  <span class="text-xs font-bold tabular-nums text-ink-2">{{ permissionCount(role) }} / {{ totalPermissions }}</span>
                </div>
              </td>
              <td class="text-center">
                <span class="inline-flex min-w-7 items-center justify-center rounded-lg bg-surface-soft px-2 py-0.5 text-xs font-bold tabular-nums text-ink">
                  {{ role.users_count }}
                </span>
              </td>
              <td>
                <button
                  v-if="role.can_manage !== false"
                  type="button"
                  :class="role.is_active ? 'badge-green hover:bg-brand-100' : 'badge-slate hover:bg-line'"
                  class="badge cursor-pointer transition"
                  :title="role.is_active ? 'Nhấn để tạm dừng vai trò' : 'Nhấn để bật lại vai trò'"
                  @click="toggleRole(role)"
                >
                  {{ role.is_active ? 'Đang bật' : 'Tạm dừng' }}
                </button>
                <span v-else :class="role.is_active ? 'badge-green' : 'badge-slate'" class="badge">
                  {{ role.is_active ? 'Đang bật' : 'Tạm dừng' }}
                </span>
              </td>
              <td class="whitespace-nowrap text-right">
                <div v-if="role.can_manage !== false" class="inline-flex items-center gap-1.5">
                  <button type="button" class="icon-btn" title="Chỉnh sửa ma trận quyền" aria-label="Chỉnh sửa vai trò" @click="edit(role)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
                  </button>
                  <button type="button" class="icon-btn" title="Nhân bản nhanh vai trò này" aria-label="Nhân bản vai trò" @click="duplicateRole(role)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" /><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" /></svg>
                  </button>
                  <button
                    type="button"
                    class="icon-btn icon-btn-danger disabled:cursor-not-allowed disabled:opacity-35"
                    :disabled="role.is_system || role.users_count > 0"
                    :title="role.is_system ? 'Vai trò mặc định không thể xóa' : (role.users_count > 0 ? 'Đang có tài khoản sử dụng vai trò này' : 'Xóa vai trò')"
                    aria-label="Xóa vai trò"
                    @click="removeRole(role)"
                  >
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
                  </button>
                </div>
                <span v-else class="badge badge-slate" title="Vai trò chứa quyền vượt phạm vi tài khoản hiện tại">Vượt quyền</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else class="px-6 py-14 text-center text-sm muted">Chưa có vai trò nào khớp điều kiện lọc.</div>
    </section>

    <!-- Ngăn kéo tạo / chỉnh sửa vai trò -->
    <CrudDrawer
      v-if="open"
      size="lg"
      :title="editing ? 'Cập nhật vai trò phân quyền' : 'Tạo vai trò phân quyền mới'"
      subtitle="Thiết lập phạm vi dữ liệu và tích chọn quyền truy cập cho từng phân hệ."
      @close="open = false"
    >
      <form class="space-y-5" @submit.prevent="submit">
        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="label">Mã định danh vai trò *</label>
            <div v-if="editingIsSystem" class="flex h-[42px] items-center justify-between rounded-[11px] border border-line bg-surface-soft px-3.5 text-xs">
              <span class="font-mono font-bold text-ink-2">{{ form.slug }}</span>
              <span class="badge badge-slate">Cố định</span>
            </div>
            <select
              v-else
              v-model="slugOption"
              class="input text-xs"
              @change="handleSlugOptionChange"
            >
              <option value="__auto__">Tự động tạo từ tên vai trò</option>
              <option v-if="hasCurrentCustomSlugOption" :value="editingOriginalSlug">
                Giữ nguyên mã hiện tại ({{ editingOriginalSlug }})
              </option>
              <optgroup label="Chọn mẫu vai trò chuẩn (tự điền quyền gợi ý)">
                <option
                  v-for="preset in presetRoles"
                  :key="preset.slug"
                  :value="preset.slug"
                  :disabled="usedSlugs.has(preset.slug)"
                >
                  {{ preset.name }} — {{ preset.slug }}{{ usedSlugs.has(preset.slug) ? ' (Đã có)' : '' }}
                </option>
              </optgroup>
            </select>
            <p v-if="editingIsSystem" class="mt-1 text-[11px] muted">Mã vai trò mặc định được khóa để giữ ổn định quy tắc tự gán quyền.</p>
            <p v-else class="mt-1 flex items-center gap-1.5 text-[11px] muted">
              <span>Mã lưu hệ thống:</span>
              <code class="rounded bg-brand-50 px-1.5 py-0.5 font-mono font-bold text-brand-700">{{ previewSlug }}</code>
            </p>
            <p v-if="form.errors.slug" class="error">{{ form.errors.slug }}</p>
          </div>

          <div>
            <label class="label">Tên vai trò *</label>
            <input v-model="form.name" class="input" placeholder="VD: Quản lý ca tối" required />
            <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
          </div>
        </div>

        <div>
          <label class="label">Mô tả ngắn</label>
          <input v-model="form.description" class="input" placeholder="VD: Thu ngân ca tối chỉ quét và xem hóa đơn do chính mình tạo." />
          <p v-if="form.errors.description" class="error">{{ form.errors.description }}</p>
        </div>

        <!-- Phạm vi dữ liệu 3 tầng -->
        <div>
          <div class="mb-2 flex items-center justify-between">
            <label class="label !mb-0">Phạm vi dữ liệu áp dụng *</label>
            <span class="text-[11px] font-semibold muted">Lọc tự động theo công ty trực thuộc</span>
          </div>
          <div class="grid gap-2.5 sm:grid-cols-3">
            <label
              v-for="scope in dataScopes"
              :key="scope.value"
              class="cursor-pointer rounded-2xl border p-3 transition"
              :class="form.data_scope === scope.value
                ? 'border-brand-500 bg-brand-50/70 ring-2 ring-brand-500/15'
                : 'border-line bg-white hover:border-line-strong hover:bg-surface-soft'"
            >
              <div class="flex items-start gap-2">
                <input
                  v-model="form.data_scope"
                  type="radio"
                  :value="scope.value"
                  class="mt-0.5 accent-brand-600"
                />
                <div class="min-w-0">
                  <div class="text-xs font-extrabold text-ink">{{ scope.label }}</div>
                  <p class="mt-1 text-[11px] leading-4 muted">{{ scope.description }}</p>
                </div>
              </div>
            </label>
          </div>
          <p v-if="form.errors.data_scope" class="error">{{ form.errors.data_scope }}</p>
        </div>

        <!-- Ma trận quyền theo 4 nhóm -->
        <div>
          <div class="mb-2.5 flex flex-wrap items-center justify-between gap-2">
            <div>
              <label class="label !mb-0">Ma trận quyền chức năng</label>
              <p class="text-[11px] muted">
                Đã chọn <strong class="text-brand-700">{{ form.permissions.length }}</strong> / {{ totalPermissions }} quyền
              </p>
            </div>
            <div class="flex items-center gap-1.5">
              <button type="button" class="btn-soft !px-2.5 !py-1 !text-xs" @click="selectAllPermissions">Chọn tất cả</button>
              <button type="button" class="btn-soft !px-2.5 !py-1 !text-xs" @click="clearAllPermissions">Bỏ chọn hết</button>
            </div>
          </div>

          <div class="space-y-3">
            <div
              v-for="group in permissionGroups"
              :key="group.key"
              class="overflow-hidden rounded-2xl border"
              :class="group.is_admin ? 'border-warm-200 bg-warm-50/45' : 'border-line bg-surface-soft/50'"
            >
              <div class="flex items-center justify-between gap-3 border-b bg-white px-4 py-2.5" :class="group.is_admin ? 'border-warm-200' : 'border-line'">
                <div class="min-w-0">
                  <div class="flex flex-wrap items-center gap-2">
                    <h3 class="text-xs font-extrabold text-ink">{{ group.label }}</h3>
                    <span v-if="group.is_admin" class="badge badge-amber !py-0 !text-[10px]">Phân hệ Quản trị</span>
                    <span class="rounded-md bg-brand-50 px-1.5 py-0.5 text-[10px] font-bold tabular-nums text-brand-700">
                      {{ groupSelectedCount(group) }}/{{ group.items.length }}
                    </span>
                  </div>
                  <p class="mt-0.5 text-[11px] muted">{{ group.description }}</p>
                </div>
                <button
                  v-if="group.items.some((item) => canGrant(item.code))"
                  type="button"
                  class="shrink-0 rounded-lg border border-line bg-white px-2.5 py-1 text-[11px] font-bold text-ink-2 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-700"
                  @click="toggleGroup(group)"
                >
                  {{ isGroupAllSelected(group) ? 'Bỏ nhóm' : 'Chọn nhóm' }}
                </button>
              </div>
              <div class="grid gap-2 p-3 sm:grid-cols-2">
                <label
                  v-for="item in group.items"
                  :key="item.code"
                  class="flex items-start gap-2.5 rounded-xl border px-3 py-2 text-xs transition"
                  :class="!canGrant(item.code)
                    ? 'cursor-not-allowed border-transparent bg-surface-soft/70 text-subtle opacity-60'
                    : (hasPerm(item.code)
                      ? 'cursor-pointer border-brand-300 bg-white font-semibold text-ink shadow-2xs'
                      : 'cursor-pointer border-transparent bg-white/60 text-ink-2 hover:border-line hover:bg-white')"
                  :title="canGrant(item.code) ? '' : 'Tài khoản của bạn chưa có quyền này nên không thể cấp cho vai trò khác'"
                >
                  <input
                    type="checkbox"
                    class="mt-0.5 h-4 w-4 shrink-0 rounded accent-brand-600"
                    :checked="hasPerm(item.code)"
                    :disabled="!canGrant(item.code)"
                    @change="togglePermission(item.code)"
                  />
                  <span class="leading-snug">{{ item.label }}</span>
                </label>
              </div>
            </div>
          </div>
          <p v-if="form.errors.permissions" class="error">{{ form.errors.permissions }}</p>
        </div>

        <label class="flex items-center gap-2 rounded-xl border border-line bg-surface-soft px-3.5 py-2.5 text-sm font-semibold">
          <input v-model="form.is_active" type="checkbox" class="h-4 w-4 accent-brand-600" />
          <span>Kích hoạt vai trò ngay sau khi lưu</span>
        </label>

        <div class="flex items-center justify-end gap-2 border-t border-line pt-4">
          <button type="button" class="btn-soft" @click="open = false">Hủy</button>
          <button type="submit" class="btn-primary min-w-40" :disabled="form.processing">
            {{ editing ? 'Lưu vai trò' : 'Tạo vai trò' }}
          </button>
        </div>
      </form>
    </CrudDrawer>
  </AppLayout>
</template>
