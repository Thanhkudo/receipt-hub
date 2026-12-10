<script setup>
/**
 * Trang quản lý Nhóm hàng / Nhóm món ăn: lọc nhanh theo nguồn tạo (AI tự tạo / thủ công),
 * tìm kiếm tức thì theo tên/slug và CRUD qua ngăn kéo.
 */
import { computed, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import CrudDrawer from '../../Components/CrudDrawer.vue';
import { slug } from '../../lib/format';

const props = defineProps({ categories: Array, filters: Object });
const page = usePage();
const open = ref(false);
const editing = ref(null);
const auto = ref(props.filters.auto ?? '');
const search = ref('');
const form = useForm({ name: '', slug: '', scope: 'both', description: '' });

const filteredCategories = computed(() => {
  const q = search.value.trim().toLowerCase();
  if (!q) return props.categories;
  return props.categories.filter((c) => `${c.name} ${c.slug} ${c.description || ''}`.toLowerCase().includes(q));
});

/** Mở form tạo mới nhóm hàng. */
function create() {
  editing.value = null;
  form.reset();
  form.clearErrors();
  open.value = true;
}

/** Nạp dữ liệu nhóm hàng cần sửa và mở ngăn kéo chỉnh sửa. */
function edit(c) {
  editing.value = c.id;
  Object.assign(form, { name: c.name, slug: c.slug, scope: c.scope, description: c.description || '' });
  form.clearErrors();
  open.value = true;
}

/** Tự động sinh slug từ tên nhóm khi đang tạo mới. */
function setName() {
  if (!editing.value) form.slug = slug(form.name);
}

/** Gửi yêu cầu tạo mới hoặc cập nhật nhóm hàng. */
function submit() {
  const options = { onSuccess: () => { open.value = false; } };
  editing.value ? form.patch(`/categories/${editing.value}`, options) : form.post('/categories', options);
}

/** Xác nhận và gửi yêu cầu xóa nhóm hàng. */
function remove(c) {
  if (confirm(`Xóa danh mục ${c.name}?`)) router.delete(`/categories/${c.id}`);
}

/** Lọc danh sách nhóm hàng theo nguồn tạo (`auto`). */
function setAuto(value) {
  auto.value = value;
  router.get('/categories', value === '' ? {} : { auto: value }, { replace: true, preserveScroll: true });
}
</script>

<template>
  <Head title="Nhóm hàng" />
  <AppLayout title="Nhóm hàng / món ăn" subtitle="Tổ chức sản phẩm để báo cáo theo từng loại chi phí và doanh thu.">
    <template #actions>
      <button class="btn-primary" @click="create">＋ Thêm nhóm</button>
    </template>

    <div v-if="page.props.errors?.category" class="mb-4 rounded-2xl border border-danger-200 bg-danger-50 p-4 text-sm font-medium text-danger-700">
      {{ page.props.errors.category }}
    </div>

    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 lg:px-6">
        <div>
          <h2 class="section-title">Danh mục sản phẩm</h2>
          <p class="mt-0.5 text-xs muted">Hiển thị {{ filteredCategories.length }} / {{ categories.length }} nhóm</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <div class="relative w-full sm:w-56">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <input v-model="search" type="search" class="input !py-1.5 pl-8 text-xs" placeholder="Tìm nhanh tên nhóm..." />
          </div>
          <button type="button" class="pill-btn" :class="String(auto) === '' ? 'pill-active' : ''" @click="setAuto('')">Tất cả</button>
          <button type="button" class="pill-btn" :class="String(auto) === '1' ? 'pill-active' : ''" @click="setAuto('1')">AI tự tạo</button>
          <button type="button" class="pill-btn" :class="String(auto) === '0' ? 'pill-active' : ''" @click="setAuto('0')">Thủ công</button>
        </div>
      </div>

      <div v-if="filteredCategories.length" class="overflow-x-auto">
        <table class="data-table">
          <thead>
            <tr>
              <th>Danh mục</th>
              <th>Phạm vi</th>
              <th class="text-right">Sản phẩm</th>
              <th>Nguồn</th>
              <th class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in filteredCategories" :key="c.id">
              <td>
                <div class="font-bold text-ink">{{ c.name }}</div>
                <div class="mt-0.5 font-mono text-[11px] muted">{{ c.slug }}</div>
              </td>
              <td>
                <span class="badge badge-slate">{{ { buy: 'Mua vào', sell: 'Bán ra', both: 'Mua & bán' }[c.scope] }}</span>
              </td>
              <td class="text-right font-bold tabular-nums text-brand-700">{{ c.products_count }}</td>
              <td>
                <span :class="c.is_auto_created ? 'badge-amber' : 'badge-green'" class="badge">
                  {{ c.is_auto_created ? 'AI tạo' : 'Thủ công' }}
                </span>
              </td>
              <td class="whitespace-nowrap text-right">
                <div class="inline-flex items-center gap-1.5">
                  <button type="button" class="icon-btn" title="Sửa nhóm" aria-label="Sửa nhóm" @click="edit(c)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
                  </button>
                  <button type="button" class="icon-btn icon-btn-danger" title="Xóa nhóm" aria-label="Xóa nhóm" @click="remove(c)">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6" /><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" /><path d="M10 11v6" /><path d="M14 11v6" /></svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="px-6 py-14 text-center">
        <p class="font-bold text-ink">Chưa có danh mục phù hợp</p>
        <p class="mt-1 text-sm muted">{{ search ? 'Thử nhập từ khóa khác.' : 'Thêm nhóm hàng hoặc quét bill để AI tự phân nhóm.' }}</p>
        <button v-if="!search" type="button" class="btn-primary mt-4" @click="create">＋ Thêm nhóm</button>
      </div>
    </section>

    <CrudDrawer v-if="open" :title="editing ? 'Sửa nhóm hàng' : 'Thêm nhóm hàng'" subtitle="Tên nhóm được dùng trong báo cáo" @close="open = false">
      <form class="space-y-4" @submit.prevent="submit">
        <div><label class="label">Tên nhóm *</label><input v-model="form.name" class="input" @input="setName" /><p v-if="form.errors.name" class="error">{{ form.errors.name }}</p></div>
        <div><label class="label">Slug *</label><input v-model="form.slug" class="input" /><p v-if="form.errors.slug" class="error">{{ form.errors.slug }}</p></div>
        <div>
          <label class="label">Phạm vi</label>
          <select v-model="form.scope" class="input">
            <option value="both">Mua &amp; bán</option>
            <option value="buy">Mua vào</option>
            <option value="sell">Bán ra</option>
          </select>
        </div>
        <div><label class="label">Mô tả</label><textarea v-model="form.description" rows="3" class="input"></textarea></div>
        <button type="submit" class="btn-primary w-full" :disabled="form.processing">{{ editing ? 'Lưu thay đổi' : 'Tạo danh mục' }}</button>
      </form>
    </CrudDrawer>
  </AppLayout>
</template>
