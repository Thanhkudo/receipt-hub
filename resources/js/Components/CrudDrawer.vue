<script setup>
/**
 * Ngăn kéo trượt bên phải dùng chung cho các form thêm mới / chỉnh sửa danh mục, người dùng và cấu hình hướng dẫn.
 * Hỗ trợ đóng nhanh bằng phím Escape hoặc nhấp ra ngoài nền mờ.
 */
import { onBeforeUnmount, onMounted } from 'vue';

defineProps({
  title: String,
  subtitle: String,
  size: { type: String, default: 'md' },
});
const emit = defineEmits(['close']);

/** Đóng ngăn kéo khi người dùng bấm phím Escape. */
function handleKeydown(event) {
  if (event.key === 'Escape') {
    emit('close');
  }
}

onMounted(() => window.addEventListener('keydown', handleKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', handleKeydown));
</script>
<template>
  <div class="fixed inset-0 z-50 flex justify-end bg-brand-950/45 backdrop-blur-[2px]" @click.self="emit('close')">
    <div
      :class="size === 'lg' ? 'max-w-2xl' : 'max-w-lg'"
      class="animate-drawer-slide flex h-full w-full flex-col border-l border-line bg-white shadow-2xl"
    >
      <div class="flex items-start justify-between gap-3 border-b border-line bg-gradient-to-r from-surface-soft to-white px-6 py-5">
        <div class="min-w-0">
          <h2 class="text-lg font-extrabold tracking-tight text-ink sm:text-xl">{{ title }}</h2>
          <p v-if="subtitle" class="mt-1 text-xs leading-5 muted sm:text-sm">{{ subtitle }}</p>
        </div>
        <div class="flex shrink-0 items-center gap-2">
          <span class="kbd-chip hidden sm:inline-flex">ESC</span>
          <button
            type="button"
            class="flex h-8 w-8 items-center justify-center rounded-xl border border-line bg-white text-muted transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-600"
            aria-label="Đóng"
            @click="emit('close')"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
          </button>
        </div>
      </div>
      <div class="flex-1 overflow-y-auto p-6">
        <slot />
      </div>
    </div>
  </div>
</template>
