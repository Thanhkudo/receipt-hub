<script setup>
/**
 * Trang quản lý Nhà cung cấp bán hàng/nguyên liệu (tự động nhận diện từ hóa đơn Mua vào hoặc tạo thủ công).
 */
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';
import { slug } from '../../lib/format';
import { usePermissions } from '../../lib/permissions';

const props = defineProps({ suppliers: Object, filters: Object });
const page = usePage();
const { can } = usePermissions();
const canManage = computed(() => can('suppliers.manage'));
const open = ref(false);
const editing = ref(null);
const auto = ref(props.filters?.auto ?? '');
const q = ref(props.filters?.q ?? '');

const form = useForm({
  name: '',
  slug: '',
  tax_id: '',
  address: '',
  phone: '',
  notes: '',
  is_active: true,
});

/** Mở ngăn kéo tạo mới nhà cung cấp. */
function create() {
  editing.value = null;
  form.reset();
  form.clearErrors();
  form.is_active = true;
  open.value = true;
}

/** Nạp thông tin nhà cung cấp vào form và mở ngăn kéo chỉnh sửa. */
function edit(s) {
  editing.value = s.id;
  Object.assign(form, {
    name: s.name,
    slug: s.slug,
    tax_id: s.tax_id || '',
    address: s.address || '',
    phone: s.phone || '',
    notes: s.notes || '',
    is_active: !!s.is_active,
  });
  form.clearErrors();
  open.value = true;
}

/** Tự sinh slug theo tên nhà cung cấp khi tạo mới. */
function setName() {
  if (!editing.value) form.slug = slug(form.name);
}

/** Lưu thông tin tạo mới hoặc cập nhật nhà cung cấp. */
function submit() {
  const options = { onSuccess: () => { open.value = false; } };
  editing.value ? form.patch(`/suppliers/${editing.value}`, options) : form.post('/suppliers', options);
}

/** Xác nhận và gửi yêu cầu xóa nhà cung cấp. */
function remove(s) {
  if (confirm(`Xóa nhà cung cấp ${s.name}?`)) router.delete(`/suppliers/${s.id}`);
}

/** Tìm kiếm và lọc danh sách nhà cung cấp theo từ khóa hoặc nguồn tạo. */
function filter() {
  router.get(
    '/suppliers',
    Object.fromEntries(Object.entries({ q: q.value.trim(), auto: auto.value }).filter(([, v]) => v !== '')),
    { replace: true, preserveScroll: true },
  );
}

function setAuto(value) {
  auto.value = value;
  filter();
}
</script>

<template>
  <Head title="Nhà cung cấp" />
  <AppLayout title="Nhà cung cấp" subtitle="Các bên bán nguyên liệu/hàng hóa cho chuỗi nhà hàng (tự động nhận diện từ hóa đơn Mua vào).">
    <template #actions>
      <button v-if="canManage" class="btn-primary" @click="create">＋ Thêm nhà cung cấp</button>
    </template>

    <div v-if="page.props.errors?.supplier" class="mb-4 rounded-2xl border border-danger-200 bg-danger-50 p-4 text-sm font-medium text-danger-700">
      {{ page.props.errors.supplier }}
    </div>

    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Danh sách nhà cung cấp</h2>
          <p class="mt-0.5 text-xs muted">{{ suppliers.total }} nhà cung cấp trong bộ lọc</p>
        </div>
        <form class="flex flex-wrap items-center gap-2" @submit.prevent="filter">
          <div class="relative w-full sm:w-60">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <input v-model="q" class="input !py-1.5 pl-8 pr-8 text-xs" placeholder="Tìm tên, MST, địa chỉ…" />
            <button
              v-if="q"
              type="button"
              class="absolute right-2 top-1/2 -translate-y-1/2 rounded p-0.5 text-subtle hover:text-ink"
              aria-label="Xóa từ khóa"
              @click="q = ''; filter()"
            >
              ×
            </button>
          </div>
          <button type="submit" class="btn-soft !py-1.5 text-xs">Tìm</button>
          <button type="button" class="pill-btn" :class="String(auto) === '' ? 'pill-active' : ''" @click="setAuto('')">Tất cả</button>
          <button type="button" class="pill-btn" :class="String(auto) === '1' ? 'pill-active' : ''" @click="setAuto('1')">AI tạo</button>
          <button type="button" class="pill-btn" :class="String(auto) === '0' ? 'pill-active' : ''" @click="setAuto('0')">Thủ công</button>
        </form>
      </div>

      <div v-if="suppliers.data.length" class="overflow-x-auto">
        <table class="data-table">
          <thead>
            <tr>
              <th>Nhà cung cấp</th>
              <th>Mã số thuế</th>
              <th>Địa chỉ</th>
              <th class="text-right">Hóa đơn</th>
              <th>Nguồn</th>
              <th>Trạng thái</th>
              <th v-if="canManage" class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="s in suppliers.data" :key="s.id">
              <td>
                <div class="font-bold text-ink">{{ s.name }}</div>
                <div class="mt-0.5 text-xs muted">{{ s.phone || s.slug }}</div>
              </td>
              <td class="font-mono text-xs">{{ s.tax_id || '—' }}</td>
              <td class="max-w-xs truncate" :title="s.address || ''">{{ s.address || '—' }}</td>
              <td class="text-right font-bold tabular-nums">
                <Link v-if="can('invoices.view')" :href="`/invoices?supplier_id=${s.id}`" class="badge badge-blue hover:brightness-95">
                  {{ s.invoices_count }} bill →
                </Link>
                <span v-else class="badge badge-slate">{{ s.invoices_count }} bill</span>
              </td>
              <td>
                <span :class="s.is_auto_created ? 'badge-amber' : 'badge-green'" class="badge">
                  {{ s.is_auto_created ? 'AI tạo' : 'Thủ công' }}
                </span>
              </td>
              <td>
                <span :class="s.is_active ? 'badge-green' : 'badge-slate'" class="badge">
                  {{ s.is_active ? 'Hoạt động' : 'Tạm dừng' }}
                </span>
              </td>
              <td v-if="canManage" class="whitespace-nowrap text-right">
                <div class="inline-flex items-center gap-1.5">
                  <button type="button" class="icon-btn" title="Sửa nhà cung cấp" aria-label="Sửa nhà cung cấp" @click="edit(s)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
                  </button>
                  <button type="button" class="icon-btn icon-btn-danger" title="Xóa nhà cung cấp" aria-label="Xóa nhà cung cấp" @click="remove(s)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-14 text-center">
        <p class="font-bold text-ink">Chưa có nhà cung cấp nào</p>
        <p class="mt-1 text-sm muted">Quét hóa đơn mới sẽ tự động tạo nhà cung cấp tại đây hoặc bạn có thể thêm thủ công.</p>
        <button v-if="canManage" type="button" class="btn-primary mt-4" @click="create">＋ Thêm nhà cung cấp</button>
      </div>

      <div v-if="suppliers.last_page > 1" class="flex flex-wrap justify-center gap-1.5 border-t border-line bg-surface-soft p-4">
        <template v-for="link in suppliers.links" :key="link.label">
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

    <CrudDrawer v-if="open" :title="editing ? 'Sửa nhà cung cấp' : 'Thêm nhà cung cấp'" subtitle="Thông tin định danh & liên hệ nhà cung cấp" @close="open = false">
      <form class="space-y-4" @submit.prevent="submit">
        <div><label class="label">Tên nhà cung cấp *</label><input v-model="form.name" class="input" @input="setName" /><p v-if="form.errors.name" class="error">{{ form.errors.name }}</p></div>
        <div><label class="label">Slug *</label><input v-model="form.slug" class="input" /><p v-if="form.errors.slug" class="error">{{ form.errors.slug }}</p></div>
        <div><label class="label">Mã số thuế (USt-ID / Steuernummer / MST)</label><input v-model="form.tax_id" class="input" placeholder="VD: DE266067317" /><p v-if="form.errors.tax_id" class="error">{{ form.errors.tax_id }}</p></div>
        <div><label class="label">Địa chỉ</label><input v-model="form.address" class="input" /></div>
        <div><label class="label">Điện thoại</label><input v-model="form.phone" class="input" /></div>
        <div><label class="label">Ghi chú</label><textarea v-model="form.notes" rows="3" class="input"></textarea></div>
        <label class="flex items-center gap-2 text-sm font-semibold"><input v-model="form.is_active" type="checkbox" class="accent-brand-600" /> Đang hoạt động</label>
        <button type="submit" class="btn-primary w-full" :disabled="form.processing">{{ editing ? 'Lưu thay đổi' : 'Tạo nhà cung cấp' }}</button>
      </form>
    </CrudDrawer>
  </AppLayout>
</template>
