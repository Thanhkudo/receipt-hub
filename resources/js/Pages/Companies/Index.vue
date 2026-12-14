<script setup>
/**
 * Trang quản lý Công ty: tài khoản quản trị toàn hệ thống quản lý mọi công ty;
 * tài khoản nhân viên chỉ xem và cập nhật thông tin công ty của chính mình.
 */
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';
import { usePermissions } from '../../lib/permissions';

const props = defineProps({ companies: Array });
const page = usePage();
const { can, hasGlobalAccess } = usePermissions();
const open = ref(false);
const editing = ref(null);
const search = ref('');
const statusFilter = ref('');

const canManageCompanies = hasGlobalAccess;
const canUpdateCompany = computed(() => can('companies.update'));
const form = useForm({ name: '', code: '', tax_code: '', address: '', phone: '', is_active: true });

const stats = computed(() => ({
  total: props.companies.length,
  active: props.companies.filter((c) => c.is_active).length,
  branches: props.companies.reduce((sum, c) => sum + Number(c.restaurants_count || 0), 0),
}));

const filteredCompanies = computed(() => {
  const q = search.value.trim().toLowerCase();
  return props.companies.filter((c) => {
    if (statusFilter.value === '1' && !c.is_active) return false;
    if (statusFilter.value === '0' && c.is_active) return false;
    if (q && !`${c.name} ${c.code || ''} ${c.tax_code || ''} ${c.address || ''}`.toLowerCase().includes(q)) return false;
    return true;
  });
});

/** Mở ngăn kéo tạo mới công ty. */
function create() {
  editing.value = null;
  form.reset();
  form.clearErrors();
  form.is_active = true;
  open.value = true;
}

/** Nạp dữ liệu công ty và mở ngăn kéo chỉnh sửa. */
function edit(c) {
  editing.value = c.id;
  Object.assign(form, {
    name: c.name,
    code: c.code || '',
    tax_code: c.tax_code || '',
    address: c.address || '',
    phone: c.phone || '',
    is_active: !!c.is_active,
  });
  form.clearErrors();
  open.value = true;
}

/** Gửi yêu cầu tạo mới hoặc cập nhật thông tin công ty. */
function submit() {
  const options = { onSuccess: () => { open.value = false; } };
  editing.value ? form.patch(`/companies/${editing.value}`, options) : form.post('/companies', options);
}

/** Xác nhận và gửi yêu cầu xóa công ty. */
function remove(c) {
  if (confirm(`Xóa công ty ${c.name}?`)) router.delete(`/companies/${c.id}`);
}
</script>

<template>
  <Head title="Công ty" />
  <AppLayout title="Công ty" :subtitle="canManageCompanies ? 'Quản lý các công ty sở hữu chuỗi nhà hàng.' : 'Thông tin công ty mà tài khoản của bạn đang quản lý.'">
    <template #actions>
      <button v-if="canManageCompanies" class="btn-primary" @click="create">＋ Thêm công ty</button>
    </template>

    <div v-if="page.props.errors?.company" class="mb-4 rounded-2xl border border-danger-200 bg-danger-50 p-4 text-sm font-medium text-danger-700">
      {{ page.props.errors.company }}
    </div>

    <div class="mb-5 grid gap-3 sm:grid-cols-3">
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-500 to-brand-700"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Tổng công ty</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-ink">{{ stats.total }}</p>
      </div>
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-teal-500 to-teal-700"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Đang hoạt động</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-brand-700">{{ stats.active }}</p>
      </div>
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-800 to-brand-900"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Tổng chi nhánh</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-ink">{{ stats.branches }}</p>
      </div>
    </div>

    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Danh sách công ty</h2>
          <p class="mt-0.5 text-xs muted">Hiển thị {{ filteredCompanies.length }} / {{ companies.length }} công ty</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <div class="relative w-full sm:w-56">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <input v-model="search" type="search" class="input !py-1.5 pl-8 text-xs" placeholder="Tìm tên, mã, MST..." />
          </div>
          <button type="button" class="pill-btn" :class="statusFilter === '' ? 'pill-active' : ''" @click="statusFilter = ''">Tất cả</button>
          <button type="button" class="pill-btn" :class="statusFilter === '1' ? 'pill-active' : ''" @click="statusFilter = statusFilter === '1' ? '' : '1'">Hoạt động</button>
          <button type="button" class="pill-btn" :class="statusFilter === '0' ? 'pill-active' : ''" @click="statusFilter = statusFilter === '0' ? '' : '0'">Tạm dừng</button>
        </div>
      </div>

      <div v-if="filteredCompanies.length" class="overflow-x-auto">
        <table class="data-table">
          <thead>
            <tr>
              <th>Công ty</th>
              <th>Mã / mã số thuế</th>
              <th>Địa chỉ</th>
              <th>Chi nhánh</th>
              <th>Trạng thái</th>
              <th v-if="canUpdateCompany || canManageCompanies" class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in filteredCompanies" :key="c.id">
              <td>
                <div class="font-bold text-ink">{{ c.name }}</div>
                <div class="mt-0.5 text-xs muted">{{ c.phone || 'Chưa có số điện thoại' }}</div>
              </td>
              <td>
                <div class="font-mono text-xs font-semibold">{{ c.code || '—' }}</div>
                <div v-if="c.tax_code" class="mt-0.5 font-mono text-[11px] muted">{{ c.tax_code }}</div>
              </td>
              <td class="max-w-xs truncate" :title="c.address || ''">{{ c.address || '—' }}</td>
              <td>
                <Link v-if="can('restaurants.view')" href="/restaurants" class="badge badge-blue hover:brightness-95">
                  {{ c.restaurants_count }} chi nhánh →
                </Link>
                <span v-else class="badge badge-slate">{{ c.restaurants_count }} chi nhánh</span>
              </td>
              <td>
                <span :class="c.is_active ? 'badge-green' : 'badge-slate'" class="badge">
                  {{ c.is_active ? 'Hoạt động' : 'Tạm dừng' }}
                </span>
              </td>
              <td v-if="canUpdateCompany || canManageCompanies" class="whitespace-nowrap text-right">
                <div class="inline-flex items-center gap-1.5">
                  <button v-if="canUpdateCompany" type="button" class="icon-btn" title="Sửa công ty" aria-label="Sửa công ty" @click="edit(c)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
                  </button>
                  <button v-if="canManageCompanies" type="button" class="icon-btn icon-btn-danger" title="Xóa công ty" aria-label="Xóa công ty" @click="remove(c)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-14 text-center">
        <p class="font-bold text-ink">Không tìm thấy công ty nào</p>
        <p class="mt-1 text-sm muted">{{ search || statusFilter ? 'Thử bỏ bớt điều kiện lọc.' : 'Bắt đầu bằng cách thêm công ty đầu tiên.' }}</p>
        <button v-if="canManageCompanies && !search && !statusFilter" type="button" class="btn-primary mt-4" @click="create">＋ Thêm công ty</button>
      </div>
    </section>

    <CrudDrawer v-if="open" :title="editing ? 'Sửa công ty' : 'Thêm công ty'" subtitle="Thông tin pháp lý và liên hệ" @close="open = false">
      <form class="space-y-4" @submit.prevent="submit">
        <div><label class="label">Tên công ty *</label><input v-model="form.name" class="input" /><p v-if="form.errors.name" class="error">{{ form.errors.name }}</p></div>
        <div><label class="label">Mã nội bộ</label><input v-model="form.code" class="input" /><p v-if="form.errors.code" class="error">{{ form.errors.code }}</p></div>
        <div><label class="label">Mã số thuế</label><input v-model="form.tax_code" class="input" /></div>
        <div><label class="label">Địa chỉ</label><input v-model="form.address" class="input" /></div>
        <div><label class="label">Điện thoại</label><input v-model="form.phone" class="input" /></div>
        <label class="flex items-center gap-2 text-sm font-semibold"><input v-model="form.is_active" type="checkbox" class="accent-brand-600" /> Đang hoạt động</label>
        <button type="submit" class="btn-primary w-full" :disabled="form.processing">{{ editing ? 'Lưu thay đổi' : 'Tạo công ty' }}</button>
      </form>
    </CrudDrawer>
  </AppLayout>
</template>
