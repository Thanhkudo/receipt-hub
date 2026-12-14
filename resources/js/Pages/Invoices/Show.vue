<script setup>
/**
 * Trang Chi tiết hóa đơn: xem ảnh gốc (phóng to/thu nhỏ/xoay ảnh) / text gốc / JSON,
 * thông tin Pos/Bed/Bon, người tạo/cập nhật, bảng mặt hàng, chuyển trạng thái nhanh 1 chạm và xóa mềm hóa đơn.
 */
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import { money, date, number } from '../../lib/format';
import { usePermissions } from '../../lib/permissions';

const props = defineProps({ invoice: Object });
const { can } = usePermissions();
const tab = ref('image');
const showEvidence = ref(true);
const copied = ref(false);
const zoom = ref(1);
const rotation = ref(0);

const paymentLabels = { cash: 'Tiền mặt', card: 'Thẻ', transfer: 'Chuyển khoản' };
const paymentDetails = props.invoice.json_params?.payment_details || {};
const tseInfo = props.invoice.json_params?.tse_info || {};
const hasPosMeta = Boolean(tseInfo.pos_terminal || tseInfo.cashier_code || tseInfo.bon_number);
const hasCashDetails = (paymentDetails.cash_given !== null && paymentDetails.cash_given !== undefined && paymentDetails.cash_given !== '')
  || (paymentDetails.change_amount !== null && paymentDetails.change_amount !== undefined && paymentDetails.change_amount !== '');

const form = useForm({ status: props.invoice.status, notes: props.invoice.notes || '' });

/** Đưa khung xem ảnh về tỷ lệ 100% và góc xoay 0 độ. */
function resetView() {
  zoom.value = 1;
  rotation.value = 0;
}

/** Sao chép văn bản gốc hoặc JSON vào clipboard và hiện phản hồi ngắn. */
function copy(value) {
  navigator.clipboard.writeText(value || '').then(() => {
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 1800);
  });
}

/** Xác nhận và chuyển hóa đơn vào thùng rác (xóa mềm). */
function remove() {
  if (confirm('Chuyển hóa đơn này vào thùng rác? Báo cáo sẽ không tính bill này.')) {
    router.delete(`/invoices/${props.invoice.id}`);
  }
}
</script>

<template>
  <Head :title="`Bill ${invoice.receipt_code || '#' + invoice.id}`" />
  <AppLayout :title="`Bill ${invoice.receipt_code || '#' + invoice.id}`" :subtitle="`${invoice.restaurant?.company?.name} · ${invoice.restaurant?.name} · ${date(invoice.issued_at)}`">
    <template #actions>
      <Link href="/invoices" class="btn-soft">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6" /></svg>
        Danh sách
      </Link>
      <Link v-if="can('receipts.scan')" href="/receipts/scan" class="btn-soft">＋ Quét bill mới</Link>
      <button v-if="can('invoices.delete')" type="button" class="btn-danger" @click="remove">Xóa bill</button>
    </template>

    <div v-if="invoice.has_math_warning" class="mb-5 flex items-start gap-3 rounded-2xl border border-warm-200 bg-warm-50 p-4 text-sm font-medium text-warm-700">
      <svg class="mt-0.5 h-5 w-5 shrink-0 text-warm-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" /><line x1="12" y1="9" x2="12" y2="13" /><line x1="12" y1="17" x2="12.01" y2="17" /></svg>
      <span>{{ invoice.math_warning_note }}</span>
    </div>

    <div class="grid gap-5 xl:grid-cols-[minmax(340px,.85fr)_minmax(0,1.15fr)]">
      <!-- Cột trái: Tài liệu gốc (Ảnh có thu phóng/xoay, Text gốc, JSON) -->
      <div class="panel h-fit overflow-hidden xl:sticky xl:top-[80px]">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3.5 sm:px-5 sm:py-4">
          <div class="min-w-0">
            <h2 class="section-title">Tài liệu gốc</h2>
            <p class="text-xs muted">Ảnh chứng từ, văn bản OCR và JSON</p>
          </div>
          <div class="flex items-center gap-2">
            <div v-if="showEvidence" class="inline-flex rounded-xl bg-surface-soft p-1 text-xs font-bold">
              <button
                v-for="t in ['image', 'text', 'json']"
                :key="t"
                type="button"
                :class="tab === t ? 'bg-white text-brand-600 shadow-xs' : 'text-muted hover:text-ink'"
                class="rounded-lg px-2.5 py-1 transition sm:py-1.5"
                @click="tab = t"
              >
                {{ { image: 'Ảnh', text: 'Text', json: 'JSON' }[t] }}
              </button>
            </div>
            <button type="button" class="btn-soft !min-h-0 !px-2.5 !py-1.5 text-xs xl:hidden" @click="showEvidence = !showEvidence">
              {{ showEvidence ? 'Thu gọn' : 'Mở ảnh' }}
            </button>
          </div>
        </div>

        <template v-if="showEvidence">
          <div v-if="tab === 'image'">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-surface-soft px-4 py-2">
              <span class="text-[11px] font-semibold muted">Thu phóng &amp; xoay ảnh</span>
              <div class="flex items-center gap-1.5">
                <button type="button" class="btn-soft !min-h-0 !px-2.5 !py-1 text-xs" @click="zoom = Math.max(.5, zoom - .25)">−</button>
                <button type="button" class="min-w-[48px] rounded-lg px-1.5 py-1 text-center font-mono text-xs font-bold text-ink-2 hover:bg-brand-100" title="Đặt lại 100%" @click="resetView">
                  {{ Math.round(zoom * 100) }}%
                </button>
                <button type="button" class="btn-soft !min-h-0 !px-2.5 !py-1 text-xs" @click="zoom = Math.min(3, zoom + .25)">＋</button>
                <button type="button" class="btn-soft !min-h-0 !px-2.5 !py-1 text-xs" @click="rotation = (rotation + 90) % 360">↻ Xoay</button>
              </div>
            </div>
            <div class="flex h-[320px] items-start justify-center overflow-auto bg-brand-950 p-3 sm:h-[460px] sm:p-5 xl:h-[620px]">
              <img
                :src="`/invoices/${invoice.id}/image`"
                alt="Ảnh hóa đơn"
                decoding="async"
                class="origin-center rounded-xl bg-white shadow-2xl transition-transform"
                :class="zoom === 1 ? 'max-h-full max-w-full object-contain sm:w-[420px] sm:max-h-none' : 'max-w-none'"
                :style="zoom === 1 ? { transform: `rotate(${rotation}deg)` } : { width: `${Math.round(360 * zoom)}px`, transform: `rotate(${rotation}deg)` }"
              />
            </div>
          </div>

          <div v-else class="relative h-[320px] overflow-auto bg-surface-soft p-4 sm:h-[460px] sm:p-5 xl:h-[660px]">
            <button
              type="button"
              class="btn-soft sticky top-0 float-right !min-h-0 text-xs"
              @click="copy(tab === 'text' ? invoice.json_params?.raw_text : JSON.stringify(invoice.json_params, null, 2))"
            >
              <span>{{ copied ? '✓ Đã sao chép' : 'Sao chép' }}</span>
            </button>
            <pre class="whitespace-pre-wrap break-words pt-2 font-mono text-xs leading-6 text-ink-2">{{ tab === 'text' ? (invoice.json_params?.raw_text || 'Không có text gốc') : JSON.stringify(invoice.json_params, null, 2) }}</pre>
          </div>
        </template>
      </div>

      <!-- Cột phải: Tóm tắt tài chính, mặt hàng & trạng thái -->
      <div class="space-y-5">
        <section class="panel p-5 lg:p-6">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h2 class="section-title">Tóm tắt bill</h2>
              <p class="mt-1 text-xs muted">Mã #{{ invoice.id }} · {{ invoice.scanned_by_ai ? 'Quét tự động bằng AI' : 'Nhập thủ công' }}</p>
            </div>
            <div class="flex flex-wrap gap-1.5">
              <span :class="invoice.type === 'buy' ? 'badge-amber' : 'badge-green'" class="badge">{{ invoice.type === 'buy' ? 'Mua vào' : 'Bán ra' }}</span>
              <span :class="invoice.is_taxable ? 'badge-blue' : 'badge-slate'" class="badge">{{ invoice.is_taxable ? 'Có thuế' : 'Không thuế' }}</span>
              <span :class="invoice.status === 'confirmed' ? 'badge-green' : 'badge-slate'" class="badge">{{ invoice.status === 'confirmed' ? 'Đã xác nhận' : 'Nháp' }}</span>
            </div>
          </div>

          <!-- Dải nổi bật 4 số liệu tài chính: 2x2 trên mobile -->
          <div class="mt-4 grid grid-cols-2 gap-2.5 sm:mt-5 sm:gap-3 lg:grid-cols-4">
            <div class="rounded-2xl border border-line bg-surface-soft p-3.5">
              <p class="text-[11px] font-bold uppercase tracking-wide muted">Trước thuế</p>
              <strong class="mt-1.5 block text-base font-extrabold tabular-nums text-ink">{{ money(invoice.subtotal_net, invoice.currency) }}</strong>
            </div>
            <div class="rounded-2xl border border-line bg-surface-soft p-3.5">
              <p class="text-[11px] font-bold uppercase tracking-wide muted">Thuế · Giảm giá</p>
              <strong class="mt-1.5 block text-sm font-extrabold tabular-nums text-ink">{{ money(invoice.tax_total, invoice.currency) }} · {{ money(invoice.discount_amount, invoice.currency) }}</strong>
            </div>
            <div class="rounded-2xl border border-line bg-surface-soft p-3.5">
              <p class="text-[11px] font-bold uppercase tracking-wide muted">Tổng trên bill</p>
              <strong class="mt-1.5 block text-base font-extrabold tabular-nums text-ink">{{ money(invoice.total_amount, invoice.currency) }}</strong>
            </div>
            <div class="rounded-2xl border border-brand-200 bg-brand-50 p-3.5">
              <p class="text-[11px] font-bold uppercase tracking-wide text-brand-700">Tiền thực trả</p>
              <strong class="mt-1.5 block text-lg font-extrabold tabular-nums text-brand-700">{{ money(invoice.payable_amount ?? invoice.total_amount, invoice.currency) }}</strong>
            </div>
          </div>

          <div v-if="hasCashDetails" class="mt-3 grid gap-3 rounded-xl border border-line bg-surface-soft px-4 py-3 text-sm sm:grid-cols-2">
            <div class="flex items-center justify-between sm:block">
              <p class="text-xs muted">Tiền khách đưa</p>
              <strong class="tabular-nums">{{ paymentDetails.cash_given != null && paymentDetails.cash_given !== '' ? money(paymentDetails.cash_given, invoice.currency) : '—' }}</strong>
            </div>
            <div class="flex items-center justify-between sm:block">
              <p class="text-xs muted">Tiền thừa</p>
              <strong class="tabular-nums">{{ paymentDetails.change_amount != null && paymentDetails.change_amount !== '' ? money(paymentDetails.change_amount, invoice.currency) : '—' }}</strong>
            </div>
          </div>

          <div class="mt-5 grid gap-4 border-t border-line pt-5 text-sm sm:grid-cols-2">
            <div>
              <p class="label">{{ invoice.type === 'buy' ? 'Nhà cung cấp' : 'Tên trên bill / khách hàng' }}</p>
              <p class="font-bold text-ink">{{ invoice.supplier?.name || invoice.supplier_name || '—' }}</p>
              <Link v-if="invoice.type === 'buy' && invoice.supplier" :href="`/invoices?supplier_id=${invoice.supplier.id}`" class="mt-1 inline-flex items-center gap-1 text-xs font-bold text-brand-600 hover:underline">
                Xem các bill cùng NCC →
              </Link>
            </div>
            <div>
              <p class="label">Địa chỉ</p>
              <p>{{ invoice.supplier_address || invoice.supplier?.address || '—' }}</p>
            </div>
            <div>
              <p class="label">Mã số thuế</p>
              <p class="font-mono text-xs">{{ invoice.supplier_tax_id || invoice.supplier?.tax_id || '—' }}</p>
            </div>
            <div>
              <p class="label">Thanh toán</p>
              <p class="font-semibold">{{ paymentLabels[invoice.payment_method] || invoice.payment_method || '—' }}</p>
            </div>
            <div>
              <p class="label">Ngày bill</p>
              <p>{{ date(invoice.issued_at) }}</p>
            </div>
            <div>
              <p class="label">Chi nhánh</p>
              <p class="font-semibold">{{ invoice.restaurant?.name }}</p>
            </div>
            <div>
              <p class="label">Người tạo</p>
              <p>{{ invoice.creator?.name || '—' }}</p>
            </div>
            <div>
              <p class="label">Người cập nhật</p>
              <p>{{ invoice.updater?.name || '—' }}</p>
            </div>
          </div>

          <div v-if="hasPosMeta" class="mt-5 grid gap-3 rounded-2xl border border-line bg-surface-soft px-4 py-3.5 text-sm sm:grid-cols-3">
            <div>
              <p class="text-[11px] font-bold uppercase tracking-wide muted">Máy bán hàng — Pos</p>
              <strong class="mt-0.5 block font-mono text-base text-ink">{{ tseInfo.pos_terminal || '—' }}</strong>
            </div>
            <div>
              <p class="text-[11px] font-bold uppercase tracking-wide muted">Mã nhân viên — Bed</p>
              <strong class="mt-0.5 block font-mono text-base text-ink">{{ tseInfo.cashier_code || '—' }}</strong>
            </div>
            <div>
              <p class="text-[11px] font-bold uppercase tracking-wide muted">Số biên lai — Bon</p>
              <strong class="mt-0.5 block font-mono text-base text-ink">{{ tseInfo.bon_number || '—' }}</strong>
            </div>
          </div>
        </section>

        <section class="panel overflow-hidden">
          <div class="flex items-center justify-between border-b border-line px-5 py-4">
            <div>
              <h2 class="section-title">Chi tiết mặt hàng</h2>
              <p class="mt-0.5 text-xs muted">{{ invoice.items?.length || 0 }} dòng hàng trên chứng từ</p>
            </div>
            <span class="badge badge-slate tabular-nums">{{ invoice.items?.length || 0 }} dòng</span>
          </div>
          <!-- Danh sách mặt hàng dạng thẻ trên mobile -->
          <div class="divide-y divide-line md:hidden">
            <div v-for="item in invoice.items" :key="'m-' + item.id" class="flex items-start justify-between gap-3 px-4 py-3">
              <div class="min-w-0 flex-1">
                <div class="font-bold text-ink">{{ item.raw_name }}</div>
                <div v-if="item.product?.name && item.product.name !== item.raw_name" class="mt-0.5 text-xs muted">
                  {{ item.product.name }}
                </div>
                <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] muted tabular-nums">
                  <span>{{ number(item.quantity, 3) }} {{ item.unit || '' }} × {{ money(item.unit_price, invoice.currency) }}</span>
                  <span v-if="item.tax_rate" class="badge badge-slate !py-0">{{ item.tax_rate }}%</span>
                  <span v-if="item.product?.category?.name" class="rounded bg-surface-soft px-1.5 py-0.5 text-[10.5px]">{{ item.product.category.name }}</span>
                </div>
              </div>
              <div class="shrink-0 text-right text-sm font-extrabold tabular-nums text-brand-700">
                {{ money(item.line_total, invoice.currency) }}
              </div>
            </div>
          </div>

          <div class="hidden overflow-x-auto md:block">
            <table class="data-table">
              <thead>
                <tr>
                  <th>Tên trên bill</th>
                  <th>Sản phẩm chuẩn</th>
                  <th class="text-right">SL</th>
                  <th class="text-right">Đơn giá</th>
                  <th>Thuế</th>
                  <th class="text-right">Thành tiền</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="item in invoice.items" :key="item.id">
                  <td class="font-semibold text-ink">{{ item.raw_name }}</td>
                  <td>
                    <div class="font-medium">{{ item.product?.name || '—' }}</div>
                    <div v-if="item.product?.category?.name" class="text-[11px] muted">{{ item.product.category.name }}</div>
                  </td>
                  <td class="text-right tabular-nums">{{ number(item.quantity, 3) }} {{ item.unit || '' }}</td>
                  <td class="text-right tabular-nums">{{ money(item.unit_price, invoice.currency) }}</td>
                  <td class="tabular-nums">
                    <span v-if="item.tax_rate" class="badge badge-slate">{{ item.tax_rate }}%</span>
                    <span v-else class="muted">—</span>
                  </td>
                  <td class="text-right font-bold tabular-nums text-brand-700">{{ money(item.line_total, invoice.currency) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section class="panel p-5 lg:p-6">
          <h2 class="section-title">Trạng thái &amp; ghi chú</h2>
          <p class="mt-0.5 text-xs muted">
            {{ can('invoices.update') ? 'Chuyển trạng thái nhanh hoặc lưu ghi chú đối soát nội bộ' : 'Thông tin trạng thái và ghi chú đối soát của chứng từ' }}
          </p>
          <form v-if="can('invoices.update')" class="mt-4 space-y-4" @submit.prevent="form.patch(`/invoices/${invoice.id}`)">
            <div>
              <label class="label">Trạng thái chứng từ</label>
              <div class="grid gap-2.5 sm:grid-cols-2">
                <button
                  type="button"
                  class="flex items-center gap-2.5 rounded-xl border p-3 text-left transition"
                  :class="form.status === 'confirmed' ? 'border-brand-600 bg-brand-50 ring-2 ring-brand-600/15' : 'border-line bg-white hover:border-brand-200'"
                  @click="form.status = 'confirmed'"
                >
                  <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg" :class="form.status === 'confirmed' ? 'bg-brand-600 text-white' : 'bg-surface-soft text-muted'">✓</span>
                  <div>
                    <div class="text-sm font-bold" :class="form.status === 'confirmed' ? 'text-brand-700' : 'text-ink'">Đã xác nhận</div>
                    <div class="text-[11px] muted">Tính vào Dashboard &amp; Báo cáo</div>
                  </div>
                </button>
                <button
                  type="button"
                  class="flex items-center gap-2.5 rounded-xl border p-3 text-left transition"
                  :class="form.status === 'draft' ? 'border-brand-600 bg-brand-50 ring-2 ring-brand-600/15' : 'border-line bg-white hover:border-brand-200'"
                  @click="form.status = 'draft'"
                >
                  <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg" :class="form.status === 'draft' ? 'bg-brand-600 text-white' : 'bg-surface-soft text-muted'">✎</span>
                  <div>
                    <div class="text-sm font-bold" :class="form.status === 'draft' ? 'text-brand-700' : 'text-ink'">Nháp</div>
                    <div class="text-[11px] muted">Chưa tính vào báo cáo tổng hợp</div>
                  </div>
                </button>
              </div>
            </div>

            <div>
              <label class="label">Ghi chú nội bộ</label>
              <textarea v-model="form.notes" rows="3" class="input" placeholder="Ghi chú đối soát…"></textarea>
            </div>
            <button type="submit" class="btn-primary" :disabled="form.processing">
              {{ form.processing ? 'Đang lưu...' : 'Lưu thay đổi' }}
            </button>
          </form>
          <div v-else class="mt-4 space-y-3 rounded-2xl border border-line bg-surface-soft p-4 text-sm">
            <div class="flex items-center justify-between gap-2">
              <span class="text-xs font-bold muted">Trạng thái</span>
              <span :class="invoice.status === 'confirmed' ? 'badge-green' : 'badge-slate'" class="badge">
                {{ invoice.status === 'confirmed' ? 'Đã xác nhận' : 'Nháp' }}
              </span>
            </div>
            <div>
              <p class="text-xs font-bold muted">Ghi chú nội bộ</p>
              <p class="mt-1 whitespace-pre-wrap text-sm text-ink-2">{{ invoice.notes || 'Chưa có ghi chú.' }}</p>
            </div>
          </div>
        </section>
      </div>
    </div>
  </AppLayout>
</template>
