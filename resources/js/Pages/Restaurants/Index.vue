<script setup>
/**
 * Trang quản lý Chi nhánh / Nhà hàng: lọc nhanh theo từ khóa & công ty, xem nhanh hóa đơn từng chi nhánh và CRUD qua ngăn kéo.
 */
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';
import { usePermissions } from '../../lib/permissions';

const props = defineProps({ restaurants: Array, companies: Array });
const page = usePage();
const { can } = usePermissions();
const canManage = computed(() => can('restaurants.manage'));
const open = ref(false);
const editing = ref(null);
const search = ref('');
const companyFilter = ref('');

const form = useForm({ company_id: '', name: '', code: '', address: '', phone: '', is_active: true });

const stats = computed(() => ({
  total: props.restaurants.length,
  active: props.restaurants.filter((r) => r.is_active).length,
  invoices: props.restaurants.reduce((sum, r) => sum + Number(r.invoices_count || 0), 0),
}));

const filteredRestaurants = computed(() => {
  const q = search.value.trim().toLowerCase();
  return props.restaurants.filter((r) => {
    if (companyFilter.value && String(r.company_id) !== String(companyFilter.value)) return false;
    if (q && !`${r.name} ${r.code || ''} ${r.address || ''} ${r.company?.name || ''}`.toLowerCase().includes(q)) return false;
    return true;
  });
});

/** Mở ngăn kéo thêm chi nhánh mới (tự chọn sẵn công ty nếu người dùng chỉ có 1 công ty). */
function create() {
  editing.value = null;
  form.reset();
  form.company_id = props.companies.length === 1 ? props.companies[0].id : '';
  form.is_active = true;
  form.clearErrors();
  open.value = true;
}

/** Nạp dữ liệu chi nhánh và mở ngăn kéo chỉnh sửa. */
function edit(r) {
  editing.value = r.id;
  Object.assign(form, {
    company_id: r.company_id,
    name: r.name,
    code: r.code || '',
    address: r.address,
    phone: r.phone || '',
    is_active: !!r.is_active,
  });
  form.clearErrors();
  open.value = true;
}

/** Lưu chi nhánh mới hoặc cập nhật chi nhánh hiện có. */
function submit() {
  const options = { onSuccess: () => { open.value = false; } };
  editing.value ? form.patch(`/restaurants/${editing.value}`, options) : form.post('/restaurants', options);
}

/** Xác nhận và gửi yêu cầu xóa chi nhánh. */
function remove(r) {
  if (confirm(`Xóa chi nhánh ${r.name}?`)) router.delete(`/restaurants/${r.id}`);
}
</script>

<template>
  <Head title="Chi nhánh" />
  <AppLayout title="Chi nhánh / nhà hàng" subtitle="Mỗi hóa đơn được gắn với một địa điểm hoạt động cụ thể.">
    <template #actions>
      <button v-if="canManage" class="btn-primary" @click="create">＋ Thêm chi nhánh</button>
    </template>

    <div v-if="page.props.errors?.restaurant" class="mb-4 rounded-2xl border border-danger-200 bg-danger-50 p-4 text-sm font-medium text-danger-700">
      {{ page.props.errors.restaurant }}
    </div>

    <div class="mb-5 grid gap-3 sm:grid-cols-3">
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-500 to-brand-700"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Tổng chi nhánh</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-ink">{{ stats.total }}</p>
      </div>
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-teal-500 to-teal-700"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Đang hoạt động</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-brand-700">{{ stats.active }}</p>
      </div>
      <div class="panel relative overflow-hidden p-4">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-brand-800 to-brand-900"></div>
        <p class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Tổng hóa đơn đã lưu</p>
        <p class="mt-2 text-2xl font-extrabold tabular-nums text-ink">{{ stats.invoices }}</p>
      </div>
    </div>

    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Địa điểm trong hệ thống</h2>
          <p class="mt-0.5 text-xs muted">Hiển thị {{ filteredRestaurants.length }} / {{ restaurants.length }} chi nhánh</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <div class="relative w-full sm:w-56">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <input v-model="search" type="search" class="input !py-1.5 pl-8 text-xs" placeholder="Tìm tên, mã, địa chỉ..." />
          </div>
          <select v-if="companies.length > 1" v-model="companyFilter" class="input !w-auto min-w-44 !py-1.5 text-xs">
            <option value="">Tất cả công ty</option>
            <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </div>
      </div>

      <div v-if="filteredRestaurants.length" class="overflow-x-auto">
        <table class="data-table">
          <thead>
            <tr>
              <th>Chi nhánh</th>
              <th>Công ty</th>
              <th>Địa chỉ</th>
              <th>Hóa đơn</th>
              <th>Trạng thái</th>
              <th v-if="canManage" class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in filteredRestaurants" :key="r.id">
              <td>
                <div class="font-bold text-ink">{{ r.name }}</div>
                <div class="mt-0.5 text-xs muted">{{ r.code || '—' }} · {{ r.phone || 'Chưa có SĐT' }}</div>
              </td>
              <td>{{ r.company?.name }}</td>
              <td class="max-w-xs truncate" :title="r.address || ''">{{ r.address }}</td>
              <td>
                <Link v-if="can('invoices.view')" :href="`/invoices?restaurant_id=${r.id}`" class="badge badge-blue hover:brightness-95 tabular-nums">
                  {{ r.invoices_count }} bill →
                </Link>
                <span v-else class="badge badge-slate tabular-nums">{{ r.invoices_count }} bill</span>
              </td>
              <td>
                <span :class="r.is_active ? 'badge-green' : 'badge-slate'" class="badge">
                  {{ r.is_active ? 'Hoạt động' : 'Tạm dừng' }}
                </span>
              </td>
              <td v-if="canManage" class="whitespace-nowrap text-right">
                <div class="inline-flex items-center gap-1.5">
                  <button type="button" class="icon-btn" title="Sửa chi nhánh" aria-label="Sửa chi nhánh" @click="edit(r)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
                  </button>
                  <button type="button" class="icon-btn icon-btn-danger" title="Xóa chi nhánh" aria-label="Xóa chi nhánh" @click="remove(r)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-14 text-center">
        <p class="font-bold text-ink">Chưa có chi nhánh phù hợp</p>
        <p class="mt-1 text-sm muted">{{ search || companyFilter ? 'Thử thay đổi điều kiện lọc.' : 'Thêm chi nhánh đầu tiên để bắt đầu quét bill.' }}</p>
        <button v-if="canManage && !search && !companyFilter" type="button" class="btn-primary mt-4" @click="create">＋ Thêm chi nhánh</button>
      </div>
    </section>

    <CrudDrawer v-if="open" :title="editing ? 'Sửa chi nhánh' : 'Thêm chi nhánh'" subtitle="Địa điểm phát sinh hóa đơn" @close="open = false">
      <form class="space-y-4" @submit.prevent="submit">
        <div>
          <label class="label">Công ty *</label>
          <select v-model="form.company_id" class="input">
            <option value="">Chọn công ty</option>
            <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
          <p v-if="form.errors.company_id" class="error">{{ form.errors.company_id }}</p>
        </div>
        <div><label class="label">Tên chi nhánh *</label><input v-model="form.name" class="input" /><p v-if="form.errors.name" class="error">{{ form.errors.name }}</p></div>
        <div><label class="label">Mã nội bộ</label><input v-model="form.code" class="input" /><p v-if="form.errors.code" class="error">{{ form.errors.code }}</p></div>
        <div><label class="label">Địa chỉ *</label><input v-model="form.address" class="input" /><p v-if="form.errors.address" class="error">{{ form.errors.address }}</p></div>
        <div><label class="label">Điện thoại</label><input v-model="form.phone" class="input" /></div>
        <label class="flex items-center gap-2 text-sm font-semibold"><input v-model="form.is_active" type="checkbox" class="accent-brand-600" /> Đang hoạt động</label>
        <button type="submit" class="btn-primary w-full" :disabled="form.processing">{{ editing ? 'Lưu thay đổi' : 'Tạo chi nhánh' }}</button>
      </form>
    </CrudDrawer>
  </AppLayout>
</template>
