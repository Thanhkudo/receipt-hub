<script setup>
/**
 * Trang quản lý Sản phẩm / Món ăn chuẩn hóa và bảng tên viết tắt trên bill (aliases).
 */
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';
import { date, slug } from '../../lib/format';

const props = defineProps({ products: Object, categories: Array, filters: Object });
const page = usePage();
const open = ref(false);
const editing = ref(null);
const current = ref(null);
const auto = ref(props.filters.auto ?? '');
const category = ref(props.filters.category_id ?? '');
const search = ref('');

const form = useForm({ category_id: '', name: '', slug: '', default_unit: '', default_tax_rate: '' });
const aliasForm = useForm({ raw_name: '', supplier_name: '' });

const visibleProducts = computed(() => {
  const q = search.value.trim().toLowerCase();
  if (!q) return props.products.data;
  return props.products.data.filter((p) => {
    const aliasText = (p.aliases || []).map((a) => a.raw_name).join(' ');
    return `${p.name} ${p.slug} ${p.category?.name || ''} ${aliasText}`.toLowerCase().includes(q);
  });
});

/** Mở ngăn kéo tạo sản phẩm chuẩn mới. */
function create() {
  editing.value = null;
  current.value = null;
  form.reset();
  form.clearErrors();
  open.value = true;
}

/** Mở ngăn kéo chỉnh sửa sản phẩm và quản lý các alias đi kèm. */
function edit(p) {
  editing.value = p.id;
  current.value = p;
  Object.assign(form, {
    category_id: p.category_id,
    name: p.name,
    slug: p.slug,
    default_unit: p.default_unit || '',
    default_tax_rate: p.default_tax_rate ?? '',
  });
  form.clearErrors();
  aliasForm.reset();
  open.value = true;
}

/** Tự động sinh slug từ tên sản phẩm khi tạo mới. */
function setName() {
  if (!editing.value) form.slug = slug(form.name);
}

/** Gửi yêu cầu lưu sản phẩm mới hoặc cập nhật sản phẩm hiện có. */
function submit() {
  const options = { onSuccess: () => { open.value = false; } };
  editing.value ? form.patch(`/products/${editing.value}`, options) : form.post('/products', options);
}

/** Xác nhận và gửi yêu cầu xóa sản phẩm. */
function remove(p) {
  if (confirm(`Xóa sản phẩm ${p.name}?`)) router.delete(`/products/${p.id}`);
}

/** Thêm một tên viết tắt trên bill (`product_alias`) cho sản phẩm đang mở sửa. */
function addAlias() {
  aliasForm.post(`/products/${editing.value}/aliases`, {
    preserveScroll: true,
    onSuccess: () => { aliasForm.reset(); open.value = false; },
  });
}

/** Xác nhận và xóa một alias khỏi sản phẩm. */
function removeAlias(a) {
  if (confirm(`Xóa alias ${a.raw_name}?`)) {
    router.delete(`/aliases/${a.id}`, { preserveScroll: true, onSuccess: () => { open.value = false; } });
  }
}

/** Lọc danh sách sản phẩm theo nhóm hàng và nguồn tạo. */
function filter() {
  router.get(
    '/products',
    Object.fromEntries(Object.entries({ category_id: category.value, auto: auto.value }).filter(([, v]) => v !== '')),
    { replace: true, preserveScroll: true },
  );
}

function setAuto(value) {
  auto.value = value;
  filter();
}
</script>

<template>
  <Head title="Sản phẩm" />
  <AppLayout title="Sản phẩm / món ăn" subtitle="Chuẩn hóa tên hàng và quản lý tên viết tắt (alias) từ các hóa đơn đã quét.">
    <template #actions>
      <button class="btn-primary" @click="create">＋ Thêm sản phẩm</button>
    </template>

    <div v-if="page.props.errors?.product" class="mb-4 rounded-2xl border border-danger-200 bg-danger-50 p-4 text-sm font-medium text-danger-700">
      {{ page.props.errors.product }}
    </div>

    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Danh mục mặt hàng</h2>
          <p class="mt-0.5 text-xs muted">{{ products.total }} sản phẩm trong bộ lọc</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <div class="relative w-full sm:w-52">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <input v-model="search" type="search" class="input !py-1.5 pl-8 text-xs" placeholder="Lọc nhanh trang này..." />
          </div>
          <select v-model="category" class="input !w-auto min-w-40 !py-1.5 text-xs" @change="filter">
            <option value="">Tất cả nhóm</option>
            <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
          <button type="button" class="pill-btn" :class="String(auto) === '' ? 'pill-active' : ''" @click="setAuto('')">Tất cả</button>
          <button type="button" class="pill-btn" :class="String(auto) === '1' ? 'pill-active' : ''" @click="setAuto('1')">AI tạo</button>
          <button type="button" class="pill-btn" :class="String(auto) === '0' ? 'pill-active' : ''" @click="setAuto('0')">Thủ công</button>
        </div>
      </div>

      <!-- Dạng thẻ gọn cho điện thoại -->
      <div v-if="visibleProducts.length" class="divide-y divide-line md:hidden">
        <div v-for="p in visibleProducts" :key="'m-' + p.id" class="px-4 py-3.5">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0 flex-1">
              <div class="font-bold text-ink">{{ p.name }}</div>
              <div class="mt-1 flex flex-wrap items-center gap-1.5">
                <span class="badge badge-slate">{{ p.category?.name || '—' }}</span>
                <span :class="p.is_auto_created ? 'badge-amber' : 'badge-green'" class="badge">
                  {{ p.is_auto_created ? 'AI tạo' : 'Thủ công' }}
                </span>
                <span v-if="p.default_tax_rate" class="badge badge-slate tabular-nums">{{ p.default_tax_rate }}%</span>
              </div>
              <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] muted">
                <span>Trong <strong class="text-brand-700">{{ p.invoice_items_count }}</strong> bill</span>
                <button type="button" class="font-bold text-teal-700 hover:underline" @click="edit(p)">
                  {{ p.aliases?.length || 0 }} alias
                </button>
                <Link
                  v-if="p.source_invoice"
                  :href="`/invoices/${p.source_invoice.id}`"
                  class="font-bold text-brand-600 hover:underline"
                >
                  HĐ #{{ p.source_invoice.receipt_code || p.source_invoice.id }}
                </Link>
              </div>
            </div>
            <div class="flex shrink-0 items-center gap-1.5">
              <button type="button" class="icon-btn" title="Sửa sản phẩm & alias" aria-label="Sửa sản phẩm" @click="edit(p)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
              </button>
              <button type="button" class="icon-btn icon-btn-danger" title="Xóa sản phẩm" aria-label="Xóa sản phẩm" @click="remove(p)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
              </button>
            </div>
          </div>
        </div>
      </div>

      <div v-if="visibleProducts.length" class="hidden overflow-x-auto md:block">
        <table class="data-table">
          <thead>
            <tr>
              <th>Sản phẩm / món ăn</th>
              <th>Nhóm</th>
              <th>Đơn vị</th>
              <th>Thuế mặc định</th>
              <th>Alias</th>
              <th class="text-right">Trong bill</th>
              <th>Nguồn</th>
              <th class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="p in visibleProducts" :key="p.id">
              <td>
                <div class="font-bold text-ink">{{ p.name }}</div>
                <div class="mt-0.5 font-mono text-[11px] muted">{{ p.slug }}</div>
              </td>
              <td><span class="badge badge-slate">{{ p.category?.name || '—' }}</span></td>
              <td>{{ p.default_unit || '—' }}</td>
              <td class="tabular-nums">{{ p.default_tax_rate ? p.default_tax_rate + '%' : '—' }}</td>
              <td>
                <button type="button" class="badge badge-blue hover:brightness-95" title="Bấm để xem/thêm alias" @click="edit(p)">
                  {{ p.aliases?.length || 0 }} tên
                </button>
              </td>
              <td class="text-right font-bold tabular-nums text-brand-700">{{ p.invoice_items_count }}</td>
              <td>
                <div class="flex flex-col items-start gap-1">
                  <span :class="p.is_auto_created ? 'badge-amber' : 'badge-green'" class="badge">
                    {{ p.is_auto_created ? 'AI tạo' : 'Thủ công' }}
                  </span>
                  <Link
                    v-if="p.source_invoice"
                    :href="`/invoices/${p.source_invoice.id}`"
                    class="inline-flex max-w-[160px] items-center gap-1 truncate text-[11px] font-bold text-brand-600 hover:underline"
                    :title="`Tạo từ hóa đơn #${p.source_invoice.receipt_code || p.source_invoice.id}${p.source_invoice.supplier_name ? ' · ' + p.source_invoice.supplier_name : ''}`"
                  >
                    <span class="truncate">HĐ #{{ p.source_invoice.receipt_code || p.source_invoice.id }}</span>
                  </Link>
                </div>
              </td>
              <td class="whitespace-nowrap text-right">
                <div class="inline-flex items-center gap-1.5">
                  <button type="button" class="icon-btn" title="Sửa sản phẩm & alias" aria-label="Sửa sản phẩm" @click="edit(p)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
                  </button>
                  <button type="button" class="icon-btn icon-btn-danger" title="Xóa sản phẩm" aria-label="Xóa sản phẩm" @click="remove(p)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-14 text-center">
        <p class="font-bold text-ink">Chưa có sản phẩm phù hợp</p>
        <p class="mt-1 text-sm muted">Thử thay đổi bộ lọc hoặc thêm sản phẩm mới.</p>
        <button type="button" class="btn-primary mt-4" @click="create">＋ Thêm sản phẩm</button>
      </div>

      <div v-if="products.last_page > 1" class="flex flex-wrap justify-center gap-1.5 border-t border-line bg-surface-soft p-4">
        <template v-for="link in products.links" :key="link.label">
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

    <CrudDrawer v-if="open" :title="editing ? 'Sửa sản phẩm' : 'Thêm sản phẩm'" subtitle="Tên chuẩn hóa và tên in trên bill" @close="open = false">
      <div v-if="editing && current?.source_invoice" class="mb-4 flex items-center justify-between gap-3 rounded-xl border border-brand-200 bg-brand-50 px-3.5 py-2.5 text-xs">
        <div class="min-w-0">
          <div class="font-bold text-brand-700">
            Tạo tự động từ hóa đơn #{{ current.source_invoice.receipt_code || current.source_invoice.id }}
          </div>
          <div class="mt-0.5 truncate text-[11px] muted">
            {{ current.source_invoice.supplier_name || 'Chưa rõ nhà cung cấp' }}
            <template v-if="current.source_invoice.issued_at"> · {{ date(current.source_invoice.issued_at) }}</template>
          </div>
        </div>
        <Link :href="`/invoices/${current.source_invoice.id}`" class="shrink-0 font-bold text-brand-700 hover:underline">
          Mở hóa đơn →
        </Link>
      </div>

      <form class="space-y-4" @submit.prevent="submit">
        <div>
          <label class="label">Nhóm hàng *</label>
          <select v-model="form.category_id" class="input">
            <option value="">Chọn nhóm</option>
            <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
          <p v-if="form.errors.category_id" class="error">{{ form.errors.category_id }}</p>
        </div>
        <div><label class="label">Tên sản phẩm *</label><input v-model="form.name" class="input" @input="setName" /><p v-if="form.errors.name" class="error">{{ form.errors.name }}</p></div>
        <div><label class="label">Slug *</label><input v-model="form.slug" class="input" /><p v-if="form.errors.slug" class="error">{{ form.errors.slug }}</p></div>
        <div class="grid grid-cols-2 gap-3">
          <div><label class="label">Đơn vị</label><input v-model="form.default_unit" class="input" placeholder="pcs, kg…" /></div>
          <div><label class="label">Thuế mặc định %</label><input v-model="form.default_tax_rate" type="number" min="0" max="100" step="0.01" class="input" /></div>
        </div>
        <button type="submit" class="btn-primary w-full" :disabled="form.processing">{{ editing ? 'Lưu thay đổi' : 'Tạo sản phẩm' }}</button>
      </form>

      <div v-if="editing" class="mt-8 border-t border-line pt-6">
        <h3 class="font-bold text-ink">Tên viết tắt trên bill</h3>
        <p class="mt-1 text-xs muted">Alias giúp lần quét sau tự động nhận đúng sản phẩm chuẩn.</p>
        <div class="mt-4 space-y-2">
          <div v-for="a in current?.aliases || []" :key="a.id" class="flex items-center justify-between rounded-xl border border-line bg-surface-soft px-3.5 py-2.5 text-sm">
            <div>
              <strong>{{ a.raw_name }}</strong>
              <span v-if="a.supplier_name" class="ml-2 text-xs muted">· {{ a.supplier_name }}</span>
            </div>
            <button type="button" class="text-xs font-bold text-danger-700 hover:underline" @click="removeAlias(a)">Xóa</button>
          </div>
          <p v-if="!current?.aliases?.length" class="text-xs muted">Chưa có alias.</p>
        </div>
        <form class="mt-4 space-y-3" @submit.prevent="addAlias">
          <input v-model="aliasForm.raw_name" class="input" placeholder="Tên in trên bill" />
          <input v-model="aliasForm.supplier_name" class="input" placeholder="Nhà cung cấp (có thể để trống)" />
          <p v-if="aliasForm.errors.raw_name" class="error">{{ aliasForm.errors.raw_name }}</p>
          <button type="submit" class="btn-soft w-full" :disabled="aliasForm.processing">＋ Thêm alias</button>
        </form>
      </div>
    </CrudDrawer>
  </AppLayout>
</template>
