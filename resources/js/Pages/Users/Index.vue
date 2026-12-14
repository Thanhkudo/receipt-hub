<script setup>
/**
 * Trang Quản lý người dùng (chỉ dành cho tài khoản có toàn quyền hệ thống):
 * tìm kiếm, lọc theo công ty & vai trò, thêm/sửa/khóa/xóa tài khoản nhân viên,
 * đồng thời gán vai trò phân quyền và danh sách chi nhánh được phép truy cập.
 */
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';
import { usePermissions } from '../../lib/permissions';

const props = defineProps({
  users: { type: Array, default: () => [] },
  companies: { type: Array, default: () => [] },
  restaurants: { type: Array, default: () => [] },
  roles: { type: Array, default: () => [] },
});

const page = usePage();
const { can, hasGlobalAccess } = usePermissions();
const canManageUsers = computed(() => can('users.manage'));
const canManageRoles = computed(() => can('roles.manage'));
const search = ref('');
const companyFilter = ref('');
const roleFilter = ref('');

const open = ref(false);
const editing = ref(null);

const form = useForm({
  name: '',
  email: '',
  company_id: '',
  restaurant_id: '',
  role_id: '',
  restaurant_ids: [],
  password: '',
  password_confirmation: '',
  is_active: true,
});

/** Danh sách chi nhánh thuộc công ty đang chọn trong form tạo/sửa tài khoản. */
const formBranches = computed(() =>
  props.restaurants.filter((r) => String(r.company_id) === String(form.company_id)),
);

/** Thông tin vai trò đang chọn trong form để hiển thị mô tả phạm vi dữ liệu. */
const selectedRole = computed(() =>
  props.roles.find((r) => String(r.id) === String(form.role_id)) || null,
);

/** Cần chọn danh sách chi nhánh phân công khi vai trò dùng phạm vi `assigned_branches` hoặc `own_only`. */
const needsBranchAssignment = computed(() =>
  Boolean(selectedRole.value && selectedRole.value.data_scope !== 'all_company'),
);

watch(
  () => form.company_id,
  () => {
    const validIds = new Set(formBranches.value.map((r) => Number(r.id)));
    if (form.restaurant_id && !validIds.has(Number(form.restaurant_id))) {
      form.restaurant_id = '';
    }
    form.restaurant_ids = form.restaurant_ids.filter((id) => validIds.has(Number(id)));
  },
);

watch(
  () => form.restaurant_id,
  (newId) => {
    if (newId) {
      const numericId = Number(newId);
      if (!form.restaurant_ids.includes(numericId)) {
        form.restaurant_ids = [...form.restaurant_ids, numericId];
      }
    }
  },
);

/** Lọc danh sách tài khoản trên client theo từ khóa (tên/email), công ty và vai trò. */
const filteredUsers = computed(() => {
  const q = search.value.trim().toLowerCase();
  return props.users.filter((u) => {
    if (companyFilter.value && String(u.company_id || '') !== String(companyFilter.value)) return false;
    if (roleFilter.value === '__none__' && u.role_id) return false;
    if (roleFilter.value && roleFilter.value !== '__none__' && String(u.role_id || '') !== String(roleFilter.value)) return false;
    if (q && !u.name.toLowerCase().includes(q) && !u.email.toLowerCase().includes(q)) return false;
    return true;
  });
});

/** Tính số lượng tổng tài khoản, đang hoạt động và đã khóa. */
const stats = computed(() => ({
  total: props.users.length,
  active: props.users.filter((u) => u.is_active).length,
  locked: props.users.filter((u) => !u.is_active).length,
}));

/** Tạo 2 ký tự đại diện từ tên người dùng. */
function initials(name) {
  const parts = String(name || 'U').trim().split(/\s+/).filter(Boolean);
  if (parts.length >= 2) return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
  return String(name || 'U').slice(0, 2).toUpperCase();
}

/** Màu badge tương ứng phạm vi dữ liệu của vai trò. */
function scopeBadgeClass(scope) {
  if (scope === 'all_company') return 'badge-green';
  if (scope === 'assigned_branches') return 'badge-blue';
  return 'badge-amber';
}

/** Bật/tắt một chi nhánh trong danh sách phân công của nhân viên. */
function toggleBranch(id) {
  const numericId = Number(id);
  const exists = form.restaurant_ids.includes(numericId);
  if (exists) {
    form.restaurant_ids = form.restaurant_ids.filter((item) => item !== numericId);
    if (Number(form.restaurant_id) === numericId) {
      form.restaurant_id = form.restaurant_ids[0] ?? '';
    }
  } else {
    form.restaurant_ids = [...form.restaurant_ids, numericId];
  }
}

/** Chọn tất cả chi nhánh thuộc công ty hiện tại. */
function selectAllBranches() {
  form.restaurant_ids = formBranches.value.map((r) => Number(r.id));
}

/** Bỏ chọn các chi nhánh phụ (giữ lại chi nhánh mặc định nếu có). */
function clearBranches() {
  form.restaurant_ids = form.restaurant_id ? [Number(form.restaurant_id)] : [];
}

/** Tóm tắt phạm vi chi nhánh hiển thị gọn trên bảng người dùng. */
function branchScopeSummary(u) {
  const role = u.assigned_role;
  if (!role || role.data_scope === 'all_company') {
    return u.restaurant ? `Mặc định: ${u.restaurant.name}` : 'Toàn chi nhánh công ty';
  }
  const names = (u.assigned_restaurants || []).map((r) => r.name);
  if (u.restaurant && !names.includes(u.restaurant.name)) {
    names.unshift(u.restaurant.name);
  }
  if (!names.length) return 'Chưa phân công chi nhánh';
  if (names.length <= 2) return names.join(', ');
  return `${names[0]}, ${names[1]} +${names.length - 2}`;
}

/** Mở ngăn kéo tạo tài khoản nhân viên mới. */
function create() {
  editing.value = null;
  form.reset();
  form.company_id = props.companies[0]?.id ?? '';
  const firstBranches = props.restaurants.filter((r) => String(r.company_id) === String(form.company_id) && r.is_active);
  const defaultBranchId = firstBranches[0]?.id ?? '';
  form.restaurant_id = defaultBranchId;
  form.restaurant_ids = defaultBranchId ? [Number(defaultBranchId)] : [];
  const defaultRole = props.roles.find((r) => r.slug === 'receipt-staff' && r.is_active && r.assignable !== false)
    || props.roles.find((r) => r.is_active && r.assignable !== false);
  form.role_id = defaultRole?.id ?? '';
  form.is_active = true;
  form.clearErrors();
  open.value = true;
}

/** Nạp thông tin tài khoản vào form và mở ngăn kéo chỉnh sửa. */
function edit(u) {
  editing.value = u.id;
  const assignedIds = Array.isArray(u.restaurant_ids) ? u.restaurant_ids.map((id) => Number(id)) : [];
  if (u.restaurant_id && !assignedIds.includes(Number(u.restaurant_id))) {
    assignedIds.push(Number(u.restaurant_id));
  }
  Object.assign(form, {
    name: u.name,
    email: u.email,
    company_id: u.company_id ?? '',
    restaurant_id: u.restaurant_id ?? '',
    role_id: u.role_id ?? '',
    restaurant_ids: assignedIds,
    password: '',
    password_confirmation: '',
    is_active: Boolean(u.is_active),
  });
  form.clearErrors();
  open.value = true;
}

/** Lưu tạo mới hoặc cập nhật thông tin tài khoản người dùng. */
function submit() {
  const options = { onSuccess: () => { open.value = false; } };
  if (editing.value) {
    form.patch(`/users/${editing.value}`, options);
  } else {
    form.post('/users', options);
  }
}

/** Xác nhận và gửi yêu cầu xóa tài khoản người dùng. */
function remove(u) {
  if (confirm(`Xóa tài khoản "${u.name}" (${u.email})?`)) {
    router.delete(`/users/${u.id}`);
  }
}
</script>

<template>
  <Head title="Quản lý người dùng" />
  <AppLayout title="Quản lý người dùng" subtitle="Quản lý tài khoản nhân viên, gán vai trò phân quyền và phạm vi chi nhánh theo từng công ty.">
    <template #actions>
      <Link v-if="canManageRoles" href="/roles" class="btn-soft">Cấu hình vai trò</Link>
      <button v-if="canManageUsers" class="btn-primary" @click="create">＋ Thêm người dùng</button>
    </template>

    <div v-if="page.props.errors?.user" class="mb-4 rounded-2xl border border-danger-200 bg-danger-50 p-4 text-sm font-medium text-danger-700">
      {{ page.props.errors.user }}
    </div>

    <div class="mb-4 grid grid-cols-3 gap-2.5 sm:mb-5 sm:gap-3">
      <div class="panel relative overflow-hidden p-3 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-500 to-brand-700"></div>
        <p class="text-[10px] font-extrabold uppercase tracking-[.06em] muted sm:text-[11px]">Tổng</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums text-ink sm:mt-2 sm:text-2xl">{{ stats.total }}</p>
      </div>
      <div class="panel relative overflow-hidden p-3 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-teal-500 to-teal-700"></div>
        <p class="text-[10px] font-extrabold uppercase tracking-[.06em] muted sm:text-[11px]">Hoạt động</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums text-brand-700 sm:mt-2 sm:text-2xl">{{ stats.active }}</p>
      </div>
      <div class="panel relative overflow-hidden p-3 sm:p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-800 to-brand-900"></div>
        <p class="text-[10px] font-extrabold uppercase tracking-[.06em] muted sm:text-[11px]">Đã khóa</p>
        <p class="mt-1.5 text-xl font-extrabold tabular-nums muted sm:mt-2 sm:text-2xl">{{ stats.locked }}</p>
      </div>
    </div>

    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Danh sách tài khoản</h2>
          <p class="mt-0.5 text-xs muted">Hiển thị {{ filteredUsers.length }} / {{ users.length }} người dùng</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <div class="relative w-full sm:w-52">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <input v-model="search" type="search" class="input !py-1.5 pl-8 text-xs" placeholder="Tìm tên hoặc email…" />
          </div>
          <select v-if="companies.length > 1" v-model="companyFilter" class="input !w-auto min-w-44 !py-1.5 text-xs">
            <option value="">Tất cả công ty</option>
            <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
          <select v-if="roles.length" v-model="roleFilter" class="input !w-auto min-w-40 !py-1.5 text-xs">
            <option value="">Tất cả vai trò</option>
            <option v-for="r in roles" :key="r.id" :value="r.id">{{ r.name }}</option>
            <option value="__none__">Chưa gắn vai trò</option>
          </select>
        </div>
      </div>

      <!-- Dạng thẻ gọn cho điện thoại -->
      <div v-if="filteredUsers.length" class="divide-y divide-line md:hidden">
        <div v-for="u in filteredUsers" :key="'m-' + u.id" class="px-4 py-3.5">
          <div class="flex items-start justify-between gap-3">
            <div class="flex min-w-0 flex-1 items-start gap-2.5">
              <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-100 text-xs font-extrabold text-brand-700">
                {{ initials(u.name) }}
              </div>
              <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-1.5">
                  <span class="truncate font-bold text-ink">{{ u.name }}</span>
                  <span :class="u.is_active ? 'badge-green' : 'badge-slate'" class="badge">
                    {{ u.is_active ? 'Hoạt động' : 'Đã khóa' }}
                  </span>
                </div>
                <div class="mt-0.5 truncate text-xs muted">{{ u.email }}</div>
                <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                  <span v-if="u.assigned_role" :class="u.assigned_role.is_active ? scopeBadgeClass(u.assigned_role.data_scope) : 'badge-red'" class="badge">
                    {{ u.assigned_role.name }}{{ u.assigned_role.is_active ? '' : ' (Tắt)' }}
                  </span>
                  <span v-else class="badge badge-slate">Mặc định công ty</span>
                </div>
                <div class="mt-1 text-xs font-semibold text-ink-2">
                  {{ u.company?.name || 'Chưa gắn công ty' }}
                  <span class="font-normal muted"> · {{ branchScopeSummary(u) }}</span>
                </div>
              </div>
            </div>
            <div v-if="u.can_manage" class="flex shrink-0 items-center gap-1.5">
              <button type="button" class="icon-btn" title="Sửa tài khoản" aria-label="Sửa tài khoản" @click="edit(u)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
              </button>
              <button type="button" class="icon-btn icon-btn-danger" title="Xóa tài khoản" aria-label="Xóa tài khoản" @click="remove(u)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
              </button>
            </div>
          </div>
        </div>
      </div>

      <div v-if="filteredUsers.length" class="hidden overflow-x-auto md:block">
        <table class="data-table">
          <thead>
            <tr>
              <th>Người dùng</th>
              <th>Công ty &amp; chi nhánh</th>
              <th>Vai trò &amp; phạm vi</th>
              <th>Trạng thái</th>
              <th>Tạo / cập nhật</th>
              <th v-if="canManageUsers" class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="u in filteredUsers" :key="u.id">
              <td>
                <div class="flex items-center gap-3">
                  <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-100 text-xs font-extrabold text-brand-700">
                    {{ initials(u.name) }}
                  </div>
                  <div class="min-w-0">
                    <div class="truncate font-bold text-ink">{{ u.name }}</div>
                    <div class="mt-0.5 truncate text-xs muted">{{ u.email }}</div>
                  </div>
                </div>
              </td>
              <td>
                <div v-if="u.company" class="font-semibold text-ink">{{ u.company.name }}</div>
                <span v-else class="badge badge-red">Chưa gắn công ty</span>
                <div class="mt-0.5 text-xs muted">{{ branchScopeSummary(u) }}</div>
              </td>
              <td>
                <template v-if="u.assigned_role">
                  <span :class="u.assigned_role.is_active ? scopeBadgeClass(u.assigned_role.data_scope) : 'badge-red'" class="badge">
                    {{ u.assigned_role.name }}{{ u.assigned_role.is_active ? '' : ' (Tắt)' }}
                  </span>
                  <div class="mt-1 text-[11px] muted">{{ u.assigned_role.data_scope_label }}</div>
                </template>
                <span v-else class="badge badge-slate">Toàn quyền công ty</span>
              </td>
              <td>
                <span :class="u.is_active ? 'badge-green' : 'badge-slate'" class="badge">
                  {{ u.is_active ? 'Hoạt động' : 'Đã khóa' }}
                </span>
              </td>
              <td class="text-xs muted">
                <div>Tạo: {{ u.creator?.name || 'Hệ thống' }}</div>
                <div v-if="u.updater">Sửa: {{ u.updater.name }}</div>
              </td>
              <td v-if="canManageUsers" class="whitespace-nowrap text-right">
                <div v-if="u.can_manage" class="inline-flex items-center gap-1.5">
                  <button type="button" class="icon-btn" title="Sửa tài khoản" aria-label="Sửa tài khoản" @click="edit(u)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
                  </button>
                  <button type="button" class="icon-btn icon-btn-danger" title="Xóa tài khoản" aria-label="Xóa tài khoản" @click="remove(u)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
                  </button>
                </div>
                <span v-else class="badge badge-slate">Chỉ xem</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else class="px-6 py-14 text-center text-sm muted">Chưa có tài khoản người dùng phù hợp.</div>
    </section>

    <CrudDrawer
      v-if="open"
      :title="editing ? 'Cập nhật tài khoản' : 'Thêm người dùng'"
      subtitle="Thông tin tài khoản, vai trò phân quyền và chi nhánh được phép truy cập"
      @close="open = false"
    >
      <form class="space-y-4" @submit.prevent="submit">
        <div>
          <label class="label">Họ và tên *</label>
          <input v-model="form.name" class="input" required />
          <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
        </div>

        <div>
          <label class="label">Email *</label>
          <input v-model="form.email" type="email" class="input" required />
          <p v-if="form.errors.email" class="error">{{ form.errors.email }}</p>
        </div>

        <div>
          <label class="label">Công ty quản lý *</label>
          <select v-model="form.company_id" class="input" required>
            <option value="">Chọn công ty</option>
            <option v-for="c in companies" :key="c.id" :value="c.id">
              {{ c.name }}{{ c.is_active ? '' : ' (Tạm dừng)' }}
            </option>
          </select>
          <p v-if="form.errors.company_id" class="error">{{ form.errors.company_id }}</p>
        </div>

        <div>
          <label class="label">Vai trò phân quyền</label>
          <select v-model="form.role_id" class="input" :required="!hasGlobalAccess">
            <option v-if="hasGlobalAccess" value="">Không gán riêng (mặc định toàn quyền công ty)</option>
            <option v-else value="" disabled>Chọn vai trò trong phạm vi cho phép</option>
            <option v-for="r in roles" :key="r.id" :value="r.id" :disabled="r.assignable === false">
              {{ r.name }} — {{ r.data_scope_label }}{{ r.is_active ? '' : ' (Đang tắt)' }}{{ r.assignable === false ? ' (Vượt phạm vi quyền)' : '' }}
            </option>
          </select>
          <p v-if="selectedRole" class="mt-1.5 rounded-xl border border-line bg-surface-soft px-3 py-2 text-xs leading-5 text-ink-2">
            <strong>{{ selectedRole.data_scope_label }}:</strong> {{ selectedRole.data_scope_description }}
          </p>
          <p v-if="form.errors.role_id" class="error">{{ form.errors.role_id }}</p>
        </div>

        <div>
          <label class="label">Chi nhánh mặc định (tự chọn khi quét bill)</label>
          <select v-model="form.restaurant_id" class="input" :disabled="!form.company_id || !formBranches.length">
            <option value="">
              {{ form.company_id && !formBranches.length ? 'Công ty chưa có chi nhánh' : 'Không cố định (chọn khi quét)' }}
            </option>
            <option v-for="r in formBranches" :key="r.id" :value="r.id">
              {{ r.name }}{{ r.is_active ? '' : ' (Tạm dừng)' }}
            </option>
          </select>
          <p v-if="form.errors.restaurant_id" class="error">{{ form.errors.restaurant_id }}</p>
        </div>

        <!-- Phân công nhiều chi nhánh cho vai trò giới hạn theo chi nhánh hoặc hóa đơn tự tạo -->
        <div v-if="needsBranchAssignment && form.company_id" class="rounded-2xl border border-brand-200 bg-brand-50/45 p-3.5">
          <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <div>
              <label class="label !mb-0 text-brand-900">Chi nhánh được phép truy cập</label>
              <p class="text-[11px] muted">Nhân viên chỉ xem/quét hóa đơn tại các chi nhánh được tích dưới đây.</p>
            </div>
            <div v-if="formBranches.length > 1" class="flex items-center gap-1.5">
              <button type="button" class="rounded-lg border border-line bg-white px-2 py-0.5 text-[11px] font-bold text-ink-2 hover:border-brand-300 hover:text-brand-700" @click="selectAllBranches">
                Tất cả
              </button>
              <button type="button" class="rounded-lg border border-line bg-white px-2 py-0.5 text-[11px] font-bold text-ink-2 hover:border-brand-300 hover:text-brand-700" @click="clearBranches">
                Thu gọn
              </button>
            </div>
          </div>

          <div v-if="formBranches.length" class="grid gap-1.5 sm:grid-cols-2">
            <label
              v-for="r in formBranches"
              :key="r.id"
              class="flex cursor-pointer items-center gap-2 rounded-xl border px-3 py-2 text-xs font-semibold transition"
              :class="form.restaurant_ids.includes(Number(r.id))
                ? 'border-brand-400 bg-white text-ink shadow-2xs'
                : 'border-line bg-white/70 text-ink-2 hover:bg-white'"
            >
              <input
                type="checkbox"
                class="h-4 w-4 shrink-0 rounded accent-brand-600"
                :checked="form.restaurant_ids.includes(Number(r.id))"
                @change="toggleBranch(r.id)"
              />
              <span class="truncate">{{ r.name }}</span>
              <span v-if="Number(form.restaurant_id) === Number(r.id)" class="ml-auto shrink-0 rounded bg-brand-100 px-1.5 py-0.5 text-[10px] font-bold text-brand-700">Mặc định</span>
            </label>
          </div>
          <p v-else class="text-xs muted">Công ty này chưa có chi nhánh nào để phân công.</p>
          <p v-if="form.errors.restaurant_ids || form.errors['restaurant_ids.0']" class="error">
            {{ form.errors.restaurant_ids || form.errors['restaurant_ids.0'] }}
          </p>
        </div>

        <div>
          <label class="label">
            Mật khẩu {{ editing ? '(để trống nếu giữ nguyên)' : '*' }}
          </label>
          <input v-model="form.password" type="password" class="input" :required="!editing" autocomplete="new-password" />
          <p v-if="form.errors.password" class="error">{{ form.errors.password }}</p>
        </div>

        <div>
          <label class="label">Xác nhận mật khẩu {{ editing ? '' : '*' }}</label>
          <input v-model="form.password_confirmation" type="password" class="input" :required="!editing || Boolean(form.password)" autocomplete="new-password" />
        </div>

        <label class="flex items-center gap-2 text-sm font-semibold">
          <input v-model="form.is_active" type="checkbox" class="accent-brand-600" />
          <span>Tài khoản đang hoạt động</span>
        </label>
        <p v-if="form.errors.is_active" class="error">{{ form.errors.is_active }}</p>

        <button type="submit" class="btn-primary w-full" :disabled="form.processing">
          {{ editing ? 'Lưu thay đổi' : 'Tạo tài khoản' }}
        </button>
      </form>
    </CrudDrawer>
  </AppLayout>
</template>
