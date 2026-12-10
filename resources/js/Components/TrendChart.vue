<script setup>
/**
 * Biểu đồ xu hướng tương tác (chuyển nhanh dạng Đường / Cột) hiển thị tổng mua vào,
 * bán ra và chênh lệch theo ngày hoặc theo tháng kèm tooltip khi di chuột / chạm.
 */
import { computed, ref } from 'vue';
import { money } from '../lib/format';

const props = defineProps({
  rows: { type: Array, default: () => [] },
  currency: { type: String, default: 'EUR' },
});

const mode = ref('line');
const activeIndex = ref(null);

/** Giá trị trục tung lớn nhất (cộng thêm 14% khoảng đệm phía trên). */
const peakValue = computed(() => Math.max(0, ...props.rows.flatMap((r) => [Number(r.buy_total || 0), Number(r.sell_total || 0)])));
const max = computed(() => Math.max(1, peakValue.value * 1.14));

/** Tọa độ % X cho từng điểm dữ liệu (dùng chung cho SVG và overlay HTML để không bị méo hình tròn). */
const xPct = (i) => (props.rows.length < 2 ? 50 : (i / (props.rows.length - 1)) * 100);
/** Tọa độ % Y tính từ đỉnh khung vẽ (0% ở trên, 100% ở đáy). */
const yPct = (v) => Math.max(4, Math.min(100, 100 - (Number(v || 0) / max.value) * 94));

/** Chuyển sang hệ tọa độ SVG 0..1000 x 0..220 cho polyline/polygon. */
const svgX = (i) => (props.rows.length < 2 ? 500 : (i / (props.rows.length - 1)) * 1000);
const svgY = (v) => (yPct(v) / 100) * 220;
const points = (field) => props.rows.map((r, i) => `${svgX(i).toFixed(1)},${svgY(r[field]).toFixed(1)}`).join(' ');

/** Nhãn trục hoành chọn lọc (tối đa 6 mốc) để tránh chồng chữ. */
const ticks = computed(() => {
  if (props.rows.length <= 6) return props.rows;
  const step = Math.ceil(props.rows.length / 5);
  return props.rows.filter((_, i) => i % step === 0 || i === props.rows.length - 1);
});

/** Điểm đang được di chuột/chạm để hiển thị tooltip chi tiết. */
const hoveredRow = computed(() => (activeIndex.value !== null ? props.rows[activeIndex.value] || null : null));
const tooltipAlign = computed(() => {
  if (activeIndex.value === null || props.rows.length <= 1) return 'center';
  const ratio = activeIndex.value / (props.rows.length - 1);
  if (ratio < 0.22) return 'left';
  if (ratio > 0.78) return 'right';
  return 'center';
});
</script>

<template>
  <div v-if="rows.length" class="w-full select-none">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3 text-xs font-semibold text-muted">
      <div class="flex flex-wrap items-center gap-4">
        <span class="inline-flex items-center gap-1.5">
          <i class="inline-block h-2.5 w-2.5 rounded-full bg-brand-600"></i>Bán ra
        </span>
        <span class="inline-flex items-center gap-1.5">
          <i class="inline-block h-2.5 w-2.5 rounded-full bg-warm-500"></i>Mua vào
        </span>
        <span class="hidden text-subtle sm:inline">Đỉnh: <strong class="tabular-nums text-ink-2">{{ money(peakValue, currency) }}</strong></span>
      </div>

      <div class="inline-flex items-center rounded-xl border border-line bg-surface-soft p-0.5 text-[11px] font-bold">
        <button
          type="button"
          :class="mode === 'line' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted hover:text-ink'"
          class="rounded-lg px-2.5 py-1 transition"
          @click="mode = 'line'"
        >
          Đường
        </button>
        <button
          type="button"
          :class="mode === 'bar' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted hover:text-ink'"
          class="rounded-lg px-2.5 py-1 transition"
          @click="mode = 'bar'"
        >
          Cột
        </button>
      </div>
    </div>

    <!-- Khung biểu đồ chính -->
    <div class="relative h-[230px] w-full pt-2" @mouseleave="activeIndex = null">
      <!-- Lưới ngang + nhãn trục tung -->
      <div class="pointer-events-none absolute inset-0 flex flex-col justify-between pb-1">
        <div v-for="step in [1, 0.75, 0.5, 0.25, 0]" :key="step" class="flex items-center gap-2">
          <span class="hidden w-14 shrink-0 text-right text-[10px] font-semibold tabular-nums text-subtle sm:inline">
            {{ step === 0 ? '0' : money((max * step), currency) }}
          </span>
          <div class="h-px flex-1 border-b border-dashed border-line"></div>
        </div>
      </div>

      <!-- Vùng vẽ dữ liệu -->
      <div class="relative h-full sm:ml-16">
        <!-- Chế độ Biểu đồ Đường -->
        <template v-if="mode === 'line'">
          <svg class="h-full w-full overflow-visible" viewBox="0 0 1000 220" preserveAspectRatio="none" role="img" aria-label="Biểu đồ xu hướng mua và bán">
            <defs>
              <linearGradient id="sellAreaGrad" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stop-color="#168a73" stop-opacity=".26" />
                <stop offset="100%" stop-color="#168a73" stop-opacity="0" />
              </linearGradient>
              <linearGradient id="buyAreaGrad" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stop-color="#e08e24" stop-opacity=".18" />
                <stop offset="100%" stop-color="#e08e24" stop-opacity="0" />
              </linearGradient>
            </defs>
            <polygon v-if="rows.length > 1" :points="`0,220 ${points('buy_total')} 1000,220`" fill="url(#buyAreaGrad)" />
            <polygon v-if="rows.length > 1" :points="`0,220 ${points('sell_total')} 1000,220`" fill="url(#sellAreaGrad)" />
            <polyline :points="points('buy_total')" fill="none" stroke="#e08e24" stroke-width="2.8" vector-effect="non-scaling-stroke" stroke-linejoin="round" stroke-linecap="round" />
            <polyline :points="points('sell_total')" fill="none" stroke="#0f6e5d" stroke-width="3.2" vector-effect="non-scaling-stroke" stroke-linejoin="round" stroke-linecap="round" />
          </svg>

          <!-- Các điểm tròn không méo & đường gióng khi di chuột -->
          <div
            v-if="activeIndex !== null"
            class="pointer-events-none absolute inset-y-0 w-px bg-brand-600/35"
            :style="{ left: `${xPct(activeIndex)}%` }"
          ></div>

          <template v-for="(r, i) in rows" :key="'dot-' + i">
            <span
              class="pointer-events-none absolute -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white bg-warm-500 shadow-xs transition-all"
              :class="activeIndex === i ? 'h-3.5 w-3.5 ring-4 ring-warm-500/25' : (rows.length <= 16 ? 'h-2 w-2 opacity-85' : 'h-0 w-0 opacity-0')"
              :style="{ left: `${xPct(i)}%`, top: `${yPct(r.buy_total)}%` }"
            ></span>
            <span
              class="pointer-events-none absolute -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white bg-brand-600 shadow-xs transition-all"
              :class="activeIndex === i ? 'h-3.5 w-3.5 ring-4 ring-brand-600/25' : (rows.length <= 16 ? 'h-2.5 w-2.5' : 'h-0 w-0 opacity-0')"
              :style="{ left: `${xPct(i)}%`, top: `${yPct(r.sell_total)}%` }"
            ></span>
          </template>

          <!-- Vùng bắt chuột tương tác theo từng mốc -->
          <div class="absolute inset-0 flex">
            <button
              v-for="(r, i) in rows"
              :key="'hit-' + i"
              type="button"
              class="h-full flex-1 bg-transparent focus:outline-none"
              :aria-label="`Xem chi tiết ${r.period}`"
              @mouseenter="activeIndex = i"
              @focus="activeIndex = i"
              @click="activeIndex = i"
            ></button>
          </div>
        </template>

        <!-- Chế độ Biểu đồ Cột -->
        <div v-else class="flex h-full items-end gap-1.5 pt-2">
          <button
            v-for="(r, i) in rows"
            :key="'bar-' + i"
            type="button"
            class="group flex h-full flex-1 items-end justify-center gap-1 rounded-t-lg px-0.5 transition focus:outline-none"
            :class="activeIndex === i ? 'bg-brand-600/8' : 'hover:bg-brand-600/4'"
            @mouseenter="activeIndex = i"
            @focus="activeIndex = i"
            @click="activeIndex = i"
          >
            <span
              class="w-full max-w-[16px] rounded-t-md bg-gradient-to-t from-brand-700 to-brand-500 transition-all"
              :style="{ height: `${Math.max(2, (Number(r.sell_total || 0) / max) * 94)}%` }"
            ></span>
            <span
              class="w-full max-w-[16px] rounded-t-md bg-gradient-to-t from-warm-700 to-warm-500 transition-all"
              :style="{ height: `${Math.max(2, (Number(r.buy_total || 0) / max) * 94)}%` }"
            ></span>
          </button>
        </div>

        <!-- Tooltip chi tiết nổi theo điểm đang chọn -->
        <div
          v-if="hoveredRow"
          class="pointer-events-none absolute top-1 z-20 min-w-[186px] rounded-xl border border-white/15 bg-brand-900/96 p-3 text-xs text-white shadow-xl backdrop-blur-xs transition-all"
          :class="tooltipAlign === 'left' ? 'translate-x-0' : tooltipAlign === 'right' ? '-translate-x-full' : '-translate-x-1/2'"
          :style="{ left: `${mode === 'line' ? xPct(activeIndex) : ((activeIndex + 0.5) / rows.length) * 100}%` }"
        >
          <div class="mb-1.5 flex items-center justify-between border-b border-white/15 pb-1 text-[11px] font-bold text-brand-400">
            <span>{{ hoveredRow.period }}</span>
          </div>
          <div class="space-y-1 tabular-nums">
            <div class="flex items-center justify-between gap-4">
              <span class="text-brand-100/80"><i class="mr-1.5 inline-block h-2 w-2 rounded-full bg-brand-400"></i>Bán ra</span>
              <strong class="font-bold">{{ money(hoveredRow.sell_total, currency) }}</strong>
            </div>
            <div class="flex items-center justify-between gap-4">
              <span class="text-brand-100/80"><i class="mr-1.5 inline-block h-2 w-2 rounded-full bg-warm-500"></i>Mua vào</span>
              <strong class="font-bold">{{ money(hoveredRow.buy_total, currency) }}</strong>
            </div>
            <div class="flex items-center justify-between gap-4 border-t border-white/12 pt-1">
              <span class="text-brand-200/75">Chênh lệch</span>
              <strong :class="(Number(hoveredRow.sell_total || 0) - Number(hoveredRow.buy_total || 0)) >= 0 ? 'text-brand-400' : 'text-warm-200'">
                {{ money(Number(hoveredRow.sell_total || 0) - Number(hoveredRow.buy_total || 0), currency) }}
              </strong>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Nhãn trục hoành -->
    <div class="mt-2.5 flex justify-between text-[11px] font-semibold text-subtle sm:pl-16">
      <span v-for="r in ticks" :key="r.period">{{ r.period }}</span>
    </div>
  </div>

  <div v-else class="flex h-[230px] flex-col items-center justify-center rounded-2xl border border-dashed border-line-strong bg-surface-soft px-6 text-center">
    <svg class="h-10 w-10 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18" /><path d="M7 15l4-4 3 3 5-6" /></svg>
    <p class="mt-3 text-sm font-semibold text-ink-2">Chưa có dữ liệu xu hướng trong khoảng lọc này</p>
    <p class="mt-1 text-xs muted">Thử chọn mốc thời gian rộng hơn hoặc bấm "Xóa bộ lọc".</p>
  </div>
</template>
