<script setup>
/**
 * Thẻ hiển thị một chỉ số KPI tài chính sử dụng bảng màu đồng nhất (Emerald Slate):
 * green (Bán ra), amber (Mua vào), blue/teal (Chênh lệch), slate/purple (Số lượng & Thuế).
 */
import { computed } from 'vue';

const props = defineProps({
  label: String,
  value: String,
  note: String,
  tone: { type: String, default: 'green' },
  icon: String,
});

const styles = computed(() => {
  if (props.tone === 'amber') {
    return {
      bar: 'from-warm-500 to-warm-700',
      badge: 'bg-warm-100 text-warm-700 ring-1 ring-warm-200',
      value: 'text-ink',
    };
  }
  if (props.tone === 'blue' || props.tone === 'teal') {
    return {
      bar: 'from-teal-500 to-teal-700',
      badge: 'bg-teal-100 text-teal-700 ring-1 ring-teal-200',
      value: 'text-ink',
    };
  }
  if (props.tone === 'purple' || props.tone === 'slate') {
    return {
      bar: 'from-brand-800 to-brand-900',
      badge: 'bg-surface-soft text-ink-2 ring-1 ring-line',
      value: 'text-ink',
    };
  }
  return {
    bar: 'from-brand-500 to-brand-700',
    badge: 'bg-brand-100 text-brand-700 ring-1 ring-brand-200',
    value: 'text-brand-700',
  };
});

/** Ánh xạ ký hiệu cũ hoặc tên icon sang SVG vector. */
const iconKey = computed(() => {
  const map = { '↗': 'sell', '↙': 'buy', '≋': 'net', '▤': 'count', '%': 'tax' };
  return map[props.icon] || props.icon || 'sell';
});
</script>

<template>
  <div class="panel panel-interactive relative overflow-hidden p-3.5 sm:p-5">
    <div :class="styles.bar" class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r"></div>
    <div class="flex items-start justify-between gap-2 sm:gap-3">
      <div class="min-w-0">
        <p class="truncate text-[10.5px] font-extrabold uppercase tracking-[.08em] muted sm:text-[11px]">{{ label }}</p>
        <p :class="styles.value" class="mt-2 truncate text-[19px] font-extrabold tracking-[-.035em] tabular-nums sm:mt-3 sm:text-[26px]">{{ value }}</p>
      </div>
      <div :class="styles.badge" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl shadow-xs sm:h-11 sm:w-11 sm:rounded-2xl">
        <svg v-if="iconKey === 'sell'" class="h-4 w-4 sm:h-5 sm:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18" /><polyline points="17 6 23 6 23 12" /></svg>
        <svg v-else-if="iconKey === 'buy'" class="h-4 w-4 sm:h-5 sm:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z" /><line x1="3" y1="6" x2="21" y2="6" /><path d="M16 10a4 4 0 0 1-8 0" /></svg>
        <svg v-else-if="iconKey === 'net'" class="h-4 w-4 sm:h-5 sm:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20" /><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6" /></svg>
        <svg v-else-if="iconKey === 'count'" class="h-4 w-4 sm:h-5 sm:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2z" /><path d="M9 8h6" /><path d="M9 12h6" /><path d="M9 16h4" /></svg>
        <svg v-else-if="iconKey === 'tax'" class="h-4 w-4 sm:h-5 sm:w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="5" x2="5" y2="19" /><circle cx="6.5" cy="6.5" r="2.5" /><circle cx="17.5" cy="17.5" r="2.5" /></svg>
        <span v-else class="text-sm font-extrabold sm:text-lg">{{ icon }}</span>
      </div>
    </div>
    <p class="mt-2 line-clamp-2 text-[11px] font-medium leading-4 muted sm:mt-2.5 sm:text-xs">{{ note }}</p>
  </div>
</template>
