<script setup>
/**
 * Thẻ tóm tắt tổng mua/bán theo từng loại tiền tệ (chỉ hiển thị khi dữ liệu có từ 2 loại tiền trở lên)
 * cho phép chuyển nhanh tiền tệ đang xem báo cáo.
 */
import { Link } from '@inertiajs/vue3';
import { money } from '../lib/format';

const props = defineProps({
  rows: { type: Array, default: () => [] },
  selectedCurrency: String,
  filters: { type: Object, default: () => ({}) },
  target: String,
});

/** Tạo URL đích kèm bộ lọc hiện tại đã thay thế tham số `currency`. */
function currencyUrl(currency) {
  const params = new URLSearchParams(Object.entries({ ...props.filters, currency })
    .filter(([, value]) => value !== '' && value !== null && value !== undefined));
  return `${props.target}?${params.toString()}`;
}
</script>

<template>
  <section v-if="rows.length > 1" class="panel mb-5 p-4 lg:p-5">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div class="flex items-center gap-2">
        <h2 class="section-title">Tổng theo tiền tệ</h2>
        <span class="badge badge-slate">{{ rows.length }} loại tiền</span>
      </div>
      <p class="text-xs muted">Chạm vào thẻ tiền tệ để chuyển góc nhìn báo cáo tương ứng.</p>
    </div>
    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
      <Link
        v-for="row in rows"
        :key="row.currency"
        :href="currencyUrl(row.currency)"
        class="group rounded-2xl border p-4 transition-all"
        :class="row.currency === selectedCurrency
          ? 'border-brand-600 bg-brand-50 shadow-xs ring-2 ring-brand-600/12'
          : 'border-line bg-white hover:-translate-y-[1px] hover:border-brand-200 hover:bg-surface-soft'"
      >
        <div class="flex items-center justify-between gap-2">
          <div class="flex items-center gap-2">
            <strong class="text-lg font-extrabold text-brand-600">{{ row.currency }}</strong>
            <span v-if="row.currency === selectedCurrency" class="badge badge-green">Đang xem</span>
          </div>
          <span class="badge badge-slate">{{ row.invoice_count }} bill</span>
        </div>
        <div class="mt-3 grid grid-cols-2 gap-2 border-t border-line pt-2.5 text-xs tabular-nums">
          <div>
            <span class="block text-[10px] font-bold uppercase tracking-wide text-subtle">Mua vào</span>
            <strong class="text-warm-700">{{ money(row.buy_total, row.currency) }}</strong>
          </div>
          <div class="text-right">
            <span class="block text-[10px] font-bold uppercase tracking-wide text-subtle">Bán ra</span>
            <strong class="text-brand-600">{{ money(row.sell_total, row.currency) }}</strong>
          </div>
        </div>
      </Link>
    </div>
  </section>
</template>
