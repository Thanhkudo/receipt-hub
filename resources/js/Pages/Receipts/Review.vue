<script setup>
/**
 * Trang Đối soát hóa đơn sau khi AI trích xuất: so sánh song song ảnh gốc/text gốc với biểu mẫu chỉnh sửa,
 * tự tính đối soát tiền/thuế/tiền mặt theo thời gian thực, khớp NCC/sản phẩm/nhóm hàng và xác nhận lưu DB.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import { money } from '../../lib/format';

// === 1. Khởi tạo dữ liệu form đối soát từ kết quả quét AI ===
const props = defineProps({
  scanId: String,
  scan: Object,
  restaurant: Object,
  type: String,
  pendingScans: { type: Array, default: () => [] },
  categories: Array,
  products: Array,
  suppliers: { type: Array, default: () => [] },
});
const r = props.scan.receipt;
const matchedSupplier = props.type === 'buy' ? (props.scan.supplier || null) : null;
const hasValue = (v) => v !== '' && v !== null && v !== undefined;
const initialCashGiven = r.paymentDetails?.cash_given ?? '';
const initialChangeAmount = r.paymentDetails?.change_amount ?? '';
const initialLineSum = r.items.reduce((total, item) => total + Number(item.lineTotal || 0), 0);
const hasCompleteInitialLines = r.totalAmount != null && r.items.length > 0 && r.items.every((item) => hasValue(item.lineTotal));
const initialDiscountPosition = Number(r.discountAmount || 0) > 0
  && !(hasCompleteInitialLines && Math.abs(initialLineSum - Number(r.discountAmount) - Number(r.totalAmount)) <= 0.02)
  && (Number(r.paymentDetails?.discount_ticket_amount || 0) > 0
    || (hasCompleteInitialLines && Math.abs(initialLineSum - Number(r.totalAmount)) <= 0.02))
  ? 'after_total' : 'before_total';
let nextUid = 1;

const form = useForm({
  scan_id: props.scanId,
  supplier_id: matchedSupplier?.supplierId || '',
  supplier_name: matchedSupplier?.name || r.supplierName || '',
  supplier_address: matchedSupplier?.address || r.supplierAddress || '',
  supplier_tax_id: matchedSupplier?.taxId || r.supplierTaxId || '',
  receipt_code: r.receiptCode || '',
  pos_terminal: r.tseInfo?.pos_terminal || '',
  cashier_code: r.tseInfo?.cashier_code || '',
  bon_number: r.tseInfo?.bon_number || '',
  issued_at: r.issuedAt ? r.issuedAt.replace(' ', 'T').slice(0, 16) : '',
  currency: r.currency || 'EUR',
  is_taxable: !!r.isTaxable,
  subtotal_net: r.subtotalNet ?? '',
  tax_total: r.taxTotal ?? '',
  discount_amount: r.discountAmount ?? '',
  discount_position: r.paymentDetails?.discount_position || initialDiscountPosition,
  total_amount: r.totalAmount ?? '',
  payment_method: hasValue(initialCashGiven) && hasValue(initialChangeAmount) ? 'cash' : (r.paymentDetails?.method || ''),
  cash_given: initialCashGiven,
  change_amount: initialChangeAmount,
  allow_duplicate: false,
  items: r.items.map((item, index) => {
    const resolvedName = props.scan.items[index]?.productName || item.normalizedName || item.rawName;
    const productId = props.scan.items[index]?.productId || '';
    return {
      _uid: nextUid++,
      _sync_name: !productId && resolvedName === item.rawName,
      raw_name: item.rawName,
      normalized_name: resolvedName,
      category_name: props.scan.items[index]?.categoryName || item.categoryName || '',
      category_id: props.scan.items[index]?.categoryId || '',
      product_id: productId,
      quantity: Math.max(1, Math.round(Number(item.quantity || 1))),
      unit: item.unit || '',
      unit_price: item.unitPrice ?? '',
      tax_code: item.taxCode || '',
      tax_rate: item.taxRate ?? '',
      line_total: item.lineTotal ?? '',
      is_new_product: props.scan.items[index]?.isNewProduct || false,
      is_new_category: props.scan.items[index]?.isNewCategory || false,
    };
  }),
});

// === 2. Trạng thái xem ảnh gốc & tính toán đối soát tiền, thuế, tiền mặt theo thời gian thực ===
const view = ref('image');
const showEvidence = ref(true);
const zoom = ref(1);
const rotation = ref(0);
const expandedUids = ref(new Set());

const isCashByPayment = computed(() => hasValue(form.cash_given) && hasValue(form.change_amount));
watch(isCashByPayment, (isCash) => {
  if (isCash) form.payment_method = 'cash';
}, { immediate: true });

const sum = computed(() => Math.round(form.items.reduce((n, i) => n + Number(i.line_total || 0), 0) * 100) / 100);
const discountNum = computed(() => Number(form.discount_amount || 0));
const totalNum = computed(() => Number(form.total_amount || 0));
const isPostTotalVoucher = computed(() => form.discount_position === 'after_total' && discountNum.value > 0);
const payableTotal = computed(() => Math.round((totalNum.value - (isPostTotalVoucher.value ? discountNum.value : 0)) * 100) / 100);
const cashPaid = computed(() => isCashByPayment.value ? Math.round((Number(form.cash_given) - Math.abs(Number(form.change_amount))) * 100) / 100 : null);
const difference = computed(() => Math.round((sum.value - (isPostTotalVoucher.value ? 0 : discountNum.value) - totalNum.value) * 100) / 100);
const mismatch = computed(() => Math.abs(difference.value) > 0.02);
const taxMismatch = computed(() => {
  if (!hasValue(form.subtotal_net) || !hasValue(form.tax_total) || !hasValue(form.total_amount)) return false;
  const netPlusTax = Math.round((Number(form.subtotal_net) + Number(form.tax_total)) * 100) / 100;
  return Math.abs(netPlusTax - totalNum.value) > 0.02
    && !(discountNum.value > 0 && Math.abs(netPlusTax - discountNum.value - totalNum.value) <= 0.02);
});
const cashMismatch = computed(() => {
  if (cashPaid.value === null || !hasValue(form.total_amount)) return false;
  return Math.abs(cashPaid.value - payableTotal.value) > 0.02;
});
const liveWarnings = computed(() => {
  const list = [];
  if (payableTotal.value < 0) list.push('Giảm giá sau tổng bill lớn hơn tổng trên bill.');
  if (mismatch.value) list.push(`Tổng dòng hàng lệch ${money(difference.value, form.currency)} so với tổng bill.`);
  if (taxMismatch.value) list.push(`Tiền trước thuế + thuế (${money(Number(form.subtotal_net) + Number(form.tax_total), form.currency)}) không khớp tổng bill (${money(totalNum.value, form.currency)}).`);
  if (cashMismatch.value) list.push(`Tiền khách đưa trừ tiền thừa (${money(cashPaid.value, form.currency)}) không khớp số tiền thực thanh toán.`);
  return list;
});
const allExpanded = computed(() => form.items.length > 0 && form.items.every((i) => expandedUids.value.has(i._uid)));
const errorList = computed(() => [...new Set(Object.values(form.errors).filter(Boolean))]);

// === 3. Thao tác dòng mặt hàng & chọn nhanh nhà cung cấp / sản phẩm / nhóm hàng ===

/** Kiểm tra một dòng hàng có đang được mở rộng chi tiết chỉnh sửa hay không. */
function isExpanded(uid) { return expandedUids.value.has(uid); }
/** Bật/tắt mở rộng chi tiết của một dòng hàng theo `_uid`. */
function toggleRow(uid) {
  const next = new Set(expandedUids.value);
  if (next.has(uid)) next.delete(uid);
  else next.add(uid);
  expandedUids.value = next;
}
/** Mở rộng hoặc thu gọn đồng loạt toàn bộ các dòng mặt hàng. */
function toggleAll() {
  expandedUids.value = allExpanded.value ? new Set() : new Set(form.items.map((i) => i._uid));
}
/** Kiểm tra dòng hàng thứ `index` có đang chứa lỗi validate nào không. */
function itemHasError(index) {
  return Object.keys(form.errors).some((k) => k.startsWith(`items.${index}.`));
}
/** Đồng bộ tên sản phẩm theo tên in trên bill khi người dùng sửa dòng mới chưa chọn sản phẩm có sẵn. */
function onRawNameInput(item) {
  if (item._sync_name && !item.product_id) {
    item.normalized_name = item.raw_name;
  }
}
/** Ghi nhận khi người dùng chủ động đặt tên sản phẩm khác với tên in trên bill. */
function onNormalizedNameInput(item) {
  item._sync_name = item.normalized_name === item.raw_name;
}
/** Tự điền tên chuẩn và nhóm hàng khi người dùng chọn một sản phẩm có sẵn cho dòng hàng. */
function chooseProduct(item) {
  const p = props.products.find((p) => String(p.id) === String(item.product_id));
  if (p) {
    item.normalized_name = p.name;
    item._sync_name = false;
    item.category_id = p.category_id;
    const c = props.categories.find((c) => c.id === p.category_id);
    item.category_name = c?.name || '';
    item.is_new_product = false;
    item.is_new_category = false;
  } else {
    item.normalized_name = item.raw_name;
    item._sync_name = true;
    item.is_new_product = true;
  }
}
/** Đồng bộ tên nhóm hàng khi người dùng chọn nhóm có sẵn. */
function chooseCategory(item) {
  const c = props.categories.find((c) => String(c.id) === String(item.category_id));
  if (c) {
    item.category_name = c.name;
    item.is_new_category = false;
  }
}
/** Tự điền tên, địa chỉ và mã số thuế khi chọn một nhà cung cấp có sẵn (cho bill Mua vào). */
function chooseSupplier() {
  const s = props.suppliers.find((s) => String(s.id) === String(form.supplier_id));
  if (s) {
    form.supplier_name = s.name;
    if (s.address) form.supplier_address = s.address;
    if (s.tax_id) form.supplier_tax_id = s.tax_id;
  }
}
/** Thêm một dòng mặt hàng trống mới vào cuối danh sách và tự mở rộng để nhập liệu. */
function addItem() {
  const uid = nextUid++;
  form.items.push({
    _uid: uid, _sync_name: true, raw_name: '', normalized_name: '', category_name: '', category_id: '', product_id: '',
    quantity: 1, unit: 'pcs', unit_price: '', tax_code: '', tax_rate: '', line_total: '',
    is_new_product: true, is_new_category: true,
  });
  const next = new Set(expandedUids.value);
  next.add(uid);
  expandedUids.value = next;
}
/** Xóa dòng mặt hàng tại vị trí `index` khỏi hóa đơn đang đối soát. */
function removeItem(index) {
  const removed = form.items[index];
  form.items.splice(index, 1);
  if (removed) {
    const next = new Set(expandedUids.value);
    next.delete(removed._uid);
    expandedUids.value = next;
  }
}
// === 4. Xác nhận lưu hóa đơn & hủy phiên quét ===

/** Gửi toàn bộ dữ liệu đối soát lên `/receipts/confirm` để lưu hóa đơn chính thức; tự mở rộng các dòng có lỗi nếu validate thất bại. */
function save() {
  form
    // 1. Chuẩn hóa phương thức thanh toán tiền mặt và loại bỏ khóa tạm `_uid` trước khi gửi
    .transform((data) => ({
      ...data,
      payment_method: isCashByPayment.value ? 'cash' : data.payment_method,
      items: data.items.map(({ _uid, ...rest }) => rest),
    }))
    // 2. Gửi dữ liệu đối soát lên máy chủ để tạo hóa đơn chính thức
    .post('/receipts/confirm', {
      preserveScroll: true,
      onError: (errors) => {
        // 3. Nếu phiên quét hết hạn (`scan_id`) thì tải lại trang đối soát; ngược lại tự mở các dòng hàng báo lỗi
        if (errors.scan_id) {
          router.get('/receipts/review', {}, { preserveState: false, replace: true });
          return;
        }
        const next = new Set(expandedUids.value);
        Object.keys(errors).forEach((key) => {
          const match = key.match(/^items\.(\d+)\./);
          if (match) {
            const item = form.items[Number(match[1])];
            if (item) next.add(item._uid);
          }
        });
        expandedUids.value = next;
      },
    });
}
/** Đặt lại tỷ lệ phóng to 100% và góc xoay ảnh về 0 độ. */
function resetImageView() {
  zoom.value = 1;
  rotation.value = 0;
}

/** Tự tính lại thành tiền của một dòng hàng từ Số lượng × Đơn giá. */
function recalcLineTotal(item) {
  if (!hasValue(item.quantity) || !hasValue(item.unit_price)) return;
  item.line_total = Math.round(Number(item.quantity) * Number(item.unit_price) * 100) / 100;
}

/** Khớp nhanh ô Tổng trên bill theo tổng thành tiền các dòng hàng (trừ giảm giá trước tổng nếu có). */
function syncTotalFromItems() {
  const expected = Math.round((sum.value - (isPostTotalVoucher.value ? 0 : discountNum.value)) * 100) / 100;
  if (expected >= 0) form.total_amount = expected;
}

/** Cho phép bấm Ctrl+Enter để xác nhận & lưu hóa đơn nhanh. */
function onKeydown(event) {
  if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
    const blocked = form.processing || !form.items.length || (Boolean(props.scan.duplicates?.length) && !form.allow_duplicate);
    if (!blocked) {
      event.preventDefault();
      save();
    }
  }
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));

/** Xác nhận hủy bản quét đang chờ đối soát và xóa ảnh tạm trên máy chủ. */
function discard() {
  if (!confirm('Bỏ bản quét đang đối soát?')) return;
  router.delete('/receipts/pending', {
    data: { scan_id: props.scanId },
    onError: (errors) => {
      if (errors.scan_id) router.get('/receipts/review', {}, { preserveState: false, replace: true });
    },
  });
}
</script>
<template>
  <Head title="Đối soát bill" />
  <AppLayout title="Đối soát hóa đơn" :subtitle="`${restaurant.company?.name} · ${restaurant.name} · ${type === 'buy' ? 'Mua vào' : 'Bán ra'}`">
    <template #actions>
      <div class="flex items-center gap-2">
        <Link href="/receipts/scan" class="btn-soft">＋ Quét thêm bill</Link>
        <button type="button" class="btn-soft" @click="discard">Bỏ bản quét</button>
      </div>
    </template>
    <div v-if="pendingScans.length > 1" class="mb-4 flex flex-wrap items-center gap-2 rounded-2xl border border-brand-200 bg-brand-50 px-3.5 py-2.5 text-xs">
      <span class="font-bold text-brand-700">Đang chờ đối soát ({{ pendingScans.length }}):</span>
      <Link
        v-for="(item, idx) in pendingScans"
        :key="item.scan_id"
        :href="`/receipts/review?scan=${encodeURIComponent(item.scan_id)}`"
        :preserve-state="false"
        class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-1.5 font-semibold transition"
        :class="item.scan_id === scanId
          ? 'border-brand-600 bg-brand-600 text-white shadow-xs'
          : 'border-line bg-white text-ink-2 hover:border-brand-200 hover:text-brand-600'"
      >
        <span class="max-w-[160px] truncate">{{ item.supplier_name || item.receipt_code || `Bill #${idx + 1}` }}</span>
        <span v-if="item.total_amount !== null && item.total_amount !== ''" class="tabular-nums opacity-85">· {{ money(item.total_amount, item.currency) }}</span>
      </Link>
    </div>
    <div class="mb-4 flex items-center justify-between gap-2 rounded-2xl border border-line bg-white px-3.5 py-2.5 sm:hidden">
      <div class="flex items-center gap-2">
        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-600 text-xs font-extrabold text-white">3</span>
        <span class="text-xs font-extrabold text-brand-700">Bước 3/3 · Đối soát &amp; Lưu bill</span>
      </div>
      <span class="badge badge-slate tabular-nums">{{ form.items.length }} dòng</span>
    </div>
    <div class="mb-5 hidden grid-cols-3 gap-3 rounded-2xl border border-line bg-white p-2.5 sm:grid">
      <div class="flex items-center gap-2.5 rounded-xl px-3 py-2">
        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-100 text-xs font-extrabold text-brand-700">✓</span>
        <div class="min-w-0"><div class="truncate text-sm font-bold text-ink-2">Chụp / Tải ảnh bill</div></div>
      </div>
      <div class="flex items-center gap-2.5 rounded-xl px-3 py-2">
        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-100 text-xs font-extrabold text-brand-700">✓</span>
        <div class="min-w-0"><div class="truncate text-sm font-bold text-ink-2">AI phân tích</div></div>
      </div>
      <div class="flex items-center gap-2.5 rounded-xl bg-brand-50 px-3 py-2">
        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-600 text-xs font-extrabold text-white">3</span>
        <div class="min-w-0"><div class="truncate text-sm font-extrabold text-brand-700">Đối soát &amp; Lưu</div></div>
      </div>
    </div>
    <div v-if="scan.duplicates?.length" class="mb-4 rounded-xl border border-warm-200 bg-warm-50 p-4 text-sm text-warm-700"><strong>⚠ Có thể là bill trùng.</strong> Đã tìm thấy <Link v-for="d in scan.duplicates" :key="d.id" :href="d.url" class="ml-1 font-bold underline">bill #{{ d.id }}</Link>. Hãy kiểm tra trước khi lưu.</div>
    <div v-if="liveWarnings.length" class="mb-4 rounded-xl border border-warm-200 bg-warm-50 p-4 text-sm text-warm-700"><strong>⚠ Cảnh báo đối soát tiền.</strong> {{ liveWarnings.join(' ') }}</div>
    <div v-if="errorList.length" role="alert" class="mb-4 flex items-start gap-3 rounded-2xl border border-danger-200 bg-danger-50 p-4 text-sm text-danger-700">
      <svg class="mt-0.5 h-5 w-5 shrink-0 text-danger-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" /></svg>
      <div class="min-w-0 flex-1">
        <p class="font-bold">Chưa thể lưu hóa đơn ({{ errorList.length }} lỗi cần kiểm tra)</p>
        <ul class="mt-1 list-disc space-y-0.5 pl-4">
          <li v-for="(msg, idx) in errorList" :key="idx">{{ msg }}</li>
        </ul>
      </div>
    </div>
    <div v-if="!form.items.length" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-warm-200 bg-warm-50 p-4 text-sm text-warm-700">
      <div>
        <strong>AI chưa đọc được dòng mặt hàng nào từ ảnh này.</strong> Ảnh có thể bị mờ, thiếu sáng hoặc không phải hóa đơn — bạn có thể quay lại chụp ảnh rõ hơn hoặc bấm <strong>＋ Thêm dòng</strong> để nhập thủ công.
      </div>
      <Link href="/receipts/scan" class="btn-soft !py-1.5 text-xs">← Quét lại ảnh khác</Link>
    </div>
    <div class="grid gap-5 2xl:grid-cols-[minmax(350px,.85fr)_minmax(0,1.15fr)]">
      <div class="panel h-fit overflow-hidden 2xl:sticky 2xl:top-[80px]">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3.5 sm:px-5 sm:py-4">
          <div class="min-w-0">
            <h2 class="section-title">Bằng chứng gốc</h2>
            <p class="text-xs muted">Ảnh và nội dung AI đọc được</p>
          </div>
          <div class="flex items-center gap-2">
            <div v-if="showEvidence" class="rounded-xl bg-surface-soft p-1 text-xs font-bold">
              <button type="button" :class="view === 'image' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted'" class="rounded-lg px-2.5 py-1 transition sm:px-3 sm:py-1.5" @click="view = 'image'">Ảnh gốc</button>
              <button type="button" :class="view === 'text' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted'" class="rounded-lg px-2.5 py-1 transition sm:px-3 sm:py-1.5" @click="view = 'text'">Text gốc</button>
            </div>
            <button
              type="button"
              class="btn-soft !min-h-0 !px-2.5 !py-1.5 text-xs 2xl:hidden"
              @click="showEvidence = !showEvidence"
            >
              {{ showEvidence ? 'Thu gọn' : 'Mở ảnh bill' }}
            </button>
          </div>
        </div>
        <template v-if="showEvidence">
          <div v-if="view === 'image'">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-surface-soft px-4 py-2">
              <span class="text-[11px] font-semibold muted">Thu phóng &amp; xoay ảnh</span>
              <div class="flex items-center gap-1.5">
                <button type="button" class="btn-soft !min-h-0 !px-2.5 !py-1 text-xs" @click="zoom = Math.max(.5, zoom - .25)">−</button>
                <button type="button" class="min-w-[46px] rounded-lg px-1.5 py-1 text-center font-mono text-xs font-bold text-ink-2 hover:bg-brand-100" title="Đặt lại 100%" @click="resetImageView">{{ Math.round(zoom * 100) }}%</button>
                <button type="button" class="btn-soft !min-h-0 !px-2.5 !py-1 text-xs" @click="zoom = Math.min(3, zoom + .25)">＋</button>
                <button type="button" class="btn-soft !min-h-0 !px-2.5 !py-1 text-xs" @click="rotation = (rotation + 90) % 360">↻ Xoay</button>
              </div>
            </div>
            <div class="flex h-[300px] items-start justify-center overflow-auto bg-brand-950 p-3 sm:h-[460px] sm:p-5 2xl:h-[650px]">
              <img
                :src="`/receipts/pending-image?scan=${encodeURIComponent(scanId)}`"
                alt="Ảnh hóa đơn gốc"
                decoding="async"
                class="origin-center rounded-xl bg-white shadow-2xl transition-transform"
                :class="zoom === 1 ? 'max-h-full max-w-full object-contain sm:w-[420px] sm:max-h-none' : 'max-w-none'"
                :style="zoom === 1 ? { transform: `rotate(${rotation}deg)` } : { width: `${Math.round(360 * zoom)}px`, transform: `rotate(${rotation}deg)` }"
              />
            </div>
          </div>
          <div v-else class="h-[300px] overflow-auto bg-surface-soft p-4 sm:h-[460px] sm:p-5 2xl:h-[650px]"><pre class="whitespace-pre-wrap break-words font-mono text-xs leading-6 text-ink-2 sm:text-sm">{{ r.rawText || 'AI không đọc được text từ ảnh này.' }}</pre></div>
        </template>
      </div>
      <form class="space-y-5" @submit.prevent="save">
        <section class="panel p-5 lg:p-6"><div class="mb-5 flex flex-wrap items-center justify-between gap-2"><div><h2 class="section-title">Thông tin hóa đơn</h2><p class="text-xs muted">Chỉnh sửa các trường AI đọc chưa chính xác</p></div><div class="flex items-center gap-1.5"><span v-if="type === 'buy' && !form.supplier_id && (form.supplier_name || form.supplier_tax_id)" class="badge badge-amber">Nhà cung cấp mới</span><span v-else-if="type === 'buy' && form.supplier_id" class="badge badge-blue">Đã khớp NCC</span><span :class="form.is_taxable ? 'badge-green' : 'badge-slate'" class="badge">{{ form.is_taxable ? 'Có thuế' : 'Không thuế' }}</span></div></div><div class="grid gap-4 sm:grid-cols-2">
          <div v-if="type === 'buy'" class="sm:col-span-2">
            <label class="label">Chọn nhà cung cấp có sẵn</label>
            <select v-model="form.supplier_id" class="input" @change="chooseSupplier">
              <option value="">Tự tạo / khớp theo tên &amp; mã số thuế</option>
              <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}<template v-if="s.tax_id"> — {{ s.tax_id }}</template></option>
            </select>
          </div>
          <div><label class="label">{{ type === 'buy' ? 'Nhà cung cấp' : 'Tên trên bill / khách hàng' }}</label><input v-model="form.supplier_name" class="input" /><p v-if="form.errors.supplier_name" class="error">{{ form.errors.supplier_name }}</p></div>
          <div><label class="label">Mã bill</label><input v-model="form.receipt_code" class="input" /><p v-if="form.errors.receipt_code" class="error">{{ form.errors.receipt_code }}</p></div>
          <div class="sm:col-span-2"><label class="label">{{ type === 'buy' ? 'Địa chỉ nhà cung cấp' : 'Địa chỉ in trên bill' }}</label><input v-model="form.supplier_address" class="input" /><p v-if="form.errors.supplier_address" class="error">{{ form.errors.supplier_address }}</p></div>
          <div><label class="label">Mã số thuế</label><input v-model="form.supplier_tax_id" class="input" /><p v-if="form.errors.supplier_tax_id" class="error">{{ form.errors.supplier_tax_id }}</p></div>
          <div><label class="label">Ngày giờ bill</label><input v-model="form.issued_at" type="datetime-local" class="input" /><p v-if="form.errors.issued_at" class="error">{{ form.errors.issued_at }}</p></div>
          <div>
            <label class="label">Phương thức thanh toán <span v-if="isCashByPayment" class="ml-1 font-normal text-forest">(Tự động: Tiền mặt)</span></label>
            <select v-model="form.payment_method" :disabled="isCashByPayment" class="input">
              <option value="">Chưa rõ</option>
              <option value="cash">Tiền mặt</option>
              <option value="card">Thẻ</option>
              <option value="transfer">Chuyển khoản</option>
            </select>
          </div>
          <div><label class="label">Thuế</label><div class="flex h-[43px] items-center gap-3 rounded-xl border border-line-strong px-3"><input id="taxable" v-model="form.is_taxable" type="checkbox" class="h-4 w-4 accent-brand-600" /><label for="taxable" class="text-sm font-semibold">Bill có thuế</label></div></div>
          <div class="grid gap-3 border-t border-line pt-4 sm:col-span-2 sm:grid-cols-3">
            <div><label class="label">Máy bán hàng — Pos</label><input v-model="form.pos_terminal" class="input" placeholder="VD: 001" /><p v-if="form.errors.pos_terminal" class="error">{{ form.errors.pos_terminal }}</p></div>
            <div><label class="label">Mã nhân viên — Bed</label><input v-model="form.cashier_code" class="input" placeholder="VD: 036" /><p v-if="form.errors.cashier_code" class="error">{{ form.errors.cashier_code }}</p></div>
            <div><label class="label">Số biên lai — Bon</label><input v-model="form.bon_number" class="input" placeholder="VD: 8060" /><p v-if="form.errors.bon_number" class="error">{{ form.errors.bon_number }}</p></div>
          </div>
        </div></section>
        <section class="panel overflow-hidden">
          <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-4 lg:px-6">
            <div>
              <h2 class="section-title">Mặt hàng / món ăn <span class="muted">({{ form.items.length }})</span></h2>
              <p class="text-xs muted">Bấm vào từng dòng để mở chi tiết chỉnh sửa</p>
            </div>
            <div class="flex items-center gap-2">
              <button v-if="form.items.length" type="button" class="btn-soft !px-3 !py-1.5 text-xs" @click="toggleAll">{{ allExpanded ? 'Thu gọn tất cả' : 'Mở tất cả' }}</button>
              <button type="button" class="btn-soft !px-3 !py-1.5 text-xs" @click="addItem">＋ Thêm dòng</button>
            </div>
          </div>
          <div class="divide-y divide-line">
            <div v-for="(item, index) in form.items" :key="item._uid">
              <div
                class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3 transition-colors hover:bg-surface-soft lg:px-5"
                :class="{ 'bg-brand-50/70': isExpanded(item._uid), 'bg-danger-50': itemHasError(index) }"
                @click="toggleRow(item._uid)"
              >
                <div class="flex min-w-0 flex-1 items-center gap-2.5">
                  <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-md text-xs font-bold text-muted">{{ isExpanded(item._uid) ? '▾' : '▸' }}</span>
                  <span class="flex h-5 min-w-5 shrink-0 items-center justify-center rounded-md bg-brand-100 px-1 text-[11px] font-extrabold text-brand-700">{{ index + 1 }}</span>
                  <span class="truncate text-sm font-semibold text-ink" :title="item.raw_name">{{ item.normalized_name || item.raw_name || 'Mặt hàng mới' }}</span>
                  <span v-if="itemHasError(index)" class="badge badge-red">Lỗi</span>
                  <span v-else-if="item.is_new_product || item.is_new_category" class="badge badge-amber">Mới</span>
                </div>
                <div class="flex shrink-0 items-center gap-3 text-xs sm:text-sm">
                  <span class="hidden tabular-nums muted sm:inline">{{ item.quantity }} × {{ money(item.unit_price, form.currency) }}</span>
                  <span class="tabular-nums muted sm:hidden">×{{ item.quantity }}</span>
                  <span v-if="item.tax_rate !== '' && item.tax_rate !== null" class="hidden rounded bg-surface-soft px-1.5 py-0.5 text-[11px] font-semibold muted md:inline">{{ item.tax_rate }}%</span>
                  <strong class="min-w-[68px] text-right tabular-nums text-brand-700">{{ money(item.line_total, form.currency) }}</strong>
                  <button type="button" class="rounded px-1.5 py-0.5 text-xs font-bold text-danger-700 hover:bg-danger-50" title="Xóa dòng" @click.stop="removeItem(index)">✕</button>
                </div>
              </div>
              <div v-if="isExpanded(item._uid)" class="border-t border-line bg-surface-soft px-4 py-4 lg:px-5">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                  <div class="flex flex-wrap items-center gap-1.5">
                    <span v-if="item.is_new_product" class="badge badge-amber">Sản phẩm mới</span>
                    <span v-if="item.is_new_category" class="badge badge-blue">Nhóm mới</span>
                    <span v-if="item.category_name" class="text-xs muted">Nhóm: <strong class="text-ink">{{ item.category_name }}</strong></span>
                  </div>
                  <div class="flex items-center gap-2">
                    <button v-if="hasValue(item.quantity) && hasValue(item.unit_price)" type="button" class="rounded-lg bg-brand-100 px-2.5 py-1 text-xs font-bold text-brand-700 hover:bg-brand-200/70" @click="recalcLineTotal(item)">Tính SL × Đơn giá</button>
                    <button type="button" class="text-xs font-bold text-danger-700 hover:underline" @click="removeItem(index)">Xóa dòng này</button>
                  </div>
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                  <div><label class="label">Tên in trên bill</label><input v-model="item.raw_name" class="input" @input="onRawNameInput(item)" /><p v-if="form.errors[`items.${index}.raw_name`]" class="error">{{ form.errors[`items.${index}.raw_name`] }}</p></div>
                  <div><label class="label">Tên sản phẩm lưu danh mục</label><input v-model="item.normalized_name" class="input" placeholder="Mặc định giữ nguyên như tên trên bill" @input="onNormalizedNameInput(item)" /><p v-if="form.errors[`items.${index}.normalized_name`]" class="error">{{ form.errors[`items.${index}.normalized_name`] }}</p></div>
                  <div><label class="label">Chọn sản phẩm có sẵn</label><select v-model="item.product_id" class="input" @change="chooseProduct(item)"><option value="">Tạo / khớp theo tên</option><option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }}</option></select></div>
                  <div><label class="label">Chọn nhóm có sẵn</label><select v-model="item.category_id" class="input" @change="chooseCategory(item)"><option value="">Nhóm AI đề xuất</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></select></div>
                  <div class="sm:col-span-2"><label class="label">Tên nhóm nếu tạo mới</label><input v-model="item.category_name" class="input" /></div>
                </div>
                <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-5">
                  <div><label class="label">Số lượng</label><input v-model="item.quantity" type="number" min="1" step="1" class="input" /><p v-if="form.errors[`items.${index}.quantity`]" class="error">{{ form.errors[`items.${index}.quantity`] }}</p></div>
                  <div><label class="label">Đơn vị</label><input v-model="item.unit" class="input" /></div>
                  <div><label class="label">Đơn giá</label><input v-model="item.unit_price" type="number" step="0.01" class="input" /><p v-if="form.errors[`items.${index}.unit_price`]" class="error">{{ form.errors[`items.${index}.unit_price`] }}</p></div>
                  <div><label class="label">Thuế %</label><input v-model="item.tax_rate" type="number" min="0" max="100" step="0.01" class="input" /><p v-if="form.errors[`items.${index}.tax_rate`]" class="error">{{ form.errors[`items.${index}.tax_rate`] }}</p></div>
                  <div><label class="label">Thành tiền</label><input v-model="item.line_total" type="number" step="0.01" class="input" /><p v-if="form.errors[`items.${index}.line_total`]" class="error">{{ form.errors[`items.${index}.line_total`] }}</p></div>
                </div>
              </div>
            </div>
            <div v-if="!form.items.length" class="px-5 py-8 text-center text-sm muted">Chưa có dòng hàng nào. Bấm <strong>＋ Thêm dòng</strong> để nhập thủ công.</div>
          </div>
        </section>
        <section class="panel p-5 lg:p-6">
          <h2 class="section-title">Tổng kết thanh toán</h2>
          <div class="mt-4 grid gap-3 sm:grid-cols-2">
            <div><label class="label">Tiền trước thuế</label><input v-model="form.subtotal_net" type="number" step="0.01" class="input" /><p v-if="form.errors.subtotal_net" class="error">{{ form.errors.subtotal_net }}</p></div>
            <div><label class="label">Tiền thuế</label><input v-model="form.tax_total" type="number" step="0.01" class="input" /><p v-if="form.errors.tax_total" class="error">{{ form.errors.tax_total }}</p></div>
            <div><label class="label">Giảm giá</label><input v-model="form.discount_amount" type="number" min="0" step="0.01" class="input" /><p v-if="form.errors.discount_amount" class="error">{{ form.errors.discount_amount }}</p></div>
            <div>
              <div class="mb-1 flex items-center justify-between gap-2">
                <label class="label !mb-0">Tổng trên bill</label>
                <button v-if="mismatch && form.items.length" type="button" class="text-[11px] font-bold text-forest hover:underline" @click="syncTotalFromItems">Khớp theo dòng hàng</button>
              </div>
              <input v-model="form.total_amount" type="number" min="0" step="0.01" class="input border-forest font-extrabold" />
              <p v-if="form.errors.total_amount" class="error">{{ form.errors.total_amount }}</p>
            </div>
            <div class="sm:col-span-2"><label class="label">Giảm giá nằm ở đâu trên bill?</label><select v-model="form.discount_position" class="input"><option value="before_total">Trước dòng tổng (đã tính trong tổng trên bill)</option><option value="after_total">Sau dòng tổng (voucher trừ thêm)</option></select><p class="mt-1 text-xs muted">Chọn “Sau dòng tổng” cho Discount-Ticket nằm dưới SUMME.</p><p v-if="form.errors.discount_position" class="error">{{ form.errors.discount_position }}</p></div>
          </div>
          <div class="mt-4 grid gap-3 border-t border-line pt-4 sm:grid-cols-2">
            <div>
              <label class="label">Tiền thanh toán (khách đưa)</label>
              <input v-model="form.cash_given" type="number" min="0" step="0.01" class="input" placeholder="VD: 40.00" />
              <p v-if="form.errors.cash_given" class="error">{{ form.errors.cash_given }}</p>
            </div>
            <div>
              <label class="label">Tiền thừa (trả lại)</label>
              <input v-model="form.change_amount" type="number" step="0.01" class="input" placeholder="VD: -6.88" />
              <p v-if="form.errors.change_amount" class="error">{{ form.errors.change_amount }}</p>
            </div>
          </div>
          <p v-if="isCashByPayment" class="mt-2.5 text-xs font-semibold text-brand-700">✓ Có tiền thanh toán và tiền thừa — bill tự động phân loại là Tiền mặt.</p>
          <div class="mt-4 space-y-1.5 rounded-xl border border-brand-200 bg-brand-50 px-4 py-3 text-sm">
            <div class="flex justify-between">
              <span class="text-ink-2">Tổng dòng hàng</span>
              <span class="font-semibold text-ink">{{ money(sum, form.currency) }}</span>
            </div>
            <div v-if="isPostTotalVoucher" class="flex justify-between">
              <span class="text-ink-2">Voucher / Discount-Ticket (trừ sau SUMME)</span>
              <span class="font-semibold text-ink">− {{ money(discountNum, form.currency) }}</span>
            </div>
            <div class="flex justify-between border-t border-brand-200 pt-1.5">
              <span class="font-semibold text-ink-2">Tiền thực trả</span>
              <strong :class="payableTotal < 0 ? 'text-danger-700' : 'text-brand-700'">{{ money(payableTotal, form.currency) }}</strong>
            </div>
            <div v-if="cashPaid !== null" class="flex justify-between text-xs text-ink-2">
              <span>Thực trả tiền mặt (khách đưa − tiền thừa)</span>
              <strong :class="cashMismatch ? 'text-danger-700' : 'text-brand-700'">{{ money(cashPaid, form.currency) }}</strong>
            </div>
          </div>
        </section>
        <div v-if="scan.duplicates?.length" class="rounded-xl border border-warm-200 bg-warm-50 p-4"><label class="flex items-start gap-3 text-sm"><input v-model="form.allow_duplicate" type="checkbox" class="mt-1 accent-brand-600" /><span>Tôi đã kiểm tra bill cũ và vẫn muốn lưu bản này.</span></label></div>
        <div class="panel sticky bottom-[74px] z-20 flex flex-col gap-3 border-brand-200 bg-white/96 p-3.5 shadow-xl backdrop-blur-md sm:flex-row sm:flex-wrap sm:items-center sm:justify-between sm:p-4 sm:px-5 lg:bottom-3">
          <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-xs sm:justify-start">
            <div><span class="muted">Dòng hàng: </span><strong class="tabular-nums text-ink">{{ money(sum, form.currency) }}</strong></div>
            <div><span class="muted">Tổng bill: </span><strong class="tabular-nums text-brand-700">{{ money(totalNum, form.currency) }}</strong></div>
            <span v-if="!liveWarnings.length && form.items.length" class="badge badge-green">✓ Khớp số liệu</span>
            <span v-else-if="liveWarnings.length" class="badge badge-amber">⚠ Chênh lệch</span>
          </div>
          <button class="btn-primary w-full sm:w-auto sm:min-w-[210px]" type="submit" :disabled="form.processing || !form.items.length || (!!scan.duplicates?.length && !form.allow_duplicate)">
            <span>{{ form.processing ? 'Đang lưu…' : 'Xác nhận & lưu bill →' }}</span>
            <span v-if="!form.processing" class="hidden rounded bg-white/18 px-1.5 py-0.5 font-mono text-[10px] font-bold text-white/90 sm:inline">Ctrl+↵</span>
          </button>
        </div>
      </form>
    </div>
  </AppLayout>
</template>
