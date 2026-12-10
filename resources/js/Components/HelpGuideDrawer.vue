<script setup>
/**
 * Thanh sidebar bên phải hiển thị nội dung hướng dẫn sử dụng khớp với màn hình hiện tại.
 * Luôn hiển thị tên màn hình thân thiện thay vì đường dẫn URL thô; trên màn hình rộng (xl+)
 * sidebar đẩy mượt sang cạnh phải để người dùng vừa đọc vừa thao tác song song.
 */
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { Link } from '@inertiajs/vue3';
import HelpGuideContent from './HelpGuideContent.vue';
import { date } from '../lib/format';

const props = defineProps({
  open: { type: Boolean, default: false },
  guide: { type: Object, default: null },
  currentPath: { type: String, default: '/' },
  pageTitle: { type: String, default: '' },
  canManage: { type: Boolean, default: false },
});

const emit = defineEmits(['close']);

/** Tên màn hình hiển thị thân thiện (ưu tiên page_label từ hướng dẫn, fallback sang tiêu đề trang hiện tại). */
const displayPageName = computed(() => props.guide?.page_label || props.pageTitle || 'Trang hiện tại');

/** Đóng thanh hướng dẫn khi người dùng bấm phím Escape. */
function handleKeydown(event) {
  if (event.key === 'Escape' && props.open) {
    emit('close');
  }
}

onMounted(() => window.addEventListener('keydown', handleKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', handleKeydown));
</script>

<template>
  <!-- Nền mờ trên màn hình nhỏ hơn xl để nhấn ra ngoài là đóng -->
  <div
    v-if="open"
    class="fixed inset-0 z-40 bg-brand-950/45 backdrop-blur-[2px] xl:hidden"
    @click="emit('close')"
  ></div>

  <aside
    :class="open ? 'translate-x-0' : 'translate-x-full pointer-events-none'"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-[420px] flex-col border-l border-line bg-white shadow-2xl transition-transform duration-200 ease-out xl:z-40"
    aria-label="Hướng dẫn sử dụng"
  >
    <!-- Header thanh hướng dẫn -->
    <div class="flex items-start justify-between gap-3 border-b border-line bg-gradient-to-r from-brand-50/80 to-white px-5 py-4">
      <div class="flex min-w-0 items-start gap-3">
        <div class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-600 text-white shadow-xs">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z" />
            <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z" />
          </svg>
        </div>
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-1.5">
            <span class="text-[10px] font-extrabold uppercase tracking-[.14em] text-brand-600">Hướng dẫn sử dụng</span>
            <span class="rounded-md bg-brand-100/80 px-2 py-0.5 text-[10px] font-bold text-brand-700">
              {{ displayPageName }}
            </span>
          </div>
          <h2 class="mt-1 text-base font-extrabold leading-snug tracking-tight text-ink">
            {{ guide ? guide.title : 'Chưa có hướng dẫn cho trang này' }}
          </h2>
        </div>
      </div>

      <div class="flex shrink-0 items-center gap-1.5">
        <span class="kbd-chip hidden sm:inline-flex">ESC</span>
        <button
          type="button"
          class="flex h-8 w-8 items-center justify-center rounded-xl border border-line bg-white text-muted transition hover:border-brand-200 hover:bg-brand-50 hover:text-brand-600"
          aria-label="Đóng hướng dẫn"
          @click="emit('close')"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
        </button>
      </div>
    </div>

    <!-- Nội dung hướng dẫn -->
    <div class="flex-1 overflow-y-auto px-5 py-5">
      <template v-if="guide">
        <div v-if="guide.summary" class="mb-4 rounded-xl border border-brand-200/80 bg-brand-50/70 px-3.5 py-3 text-xs leading-5 font-medium text-brand-700">
          {{ guide.summary }}
        </div>

        <HelpGuideContent :content="guide.content" />
      </template>

      <div v-else class="flex flex-col items-center justify-center py-12 text-center">
        <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-surface-soft text-subtle ring-1 ring-line">
          <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z" />
            <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z" />
          </svg>
        </div>
        <p class="mt-4 text-sm font-bold text-ink">Trang này chưa được cấu hình hướng dẫn</p>
        <p class="mt-1.5 max-w-xs text-xs leading-5 muted">
          Hiện chưa có tài liệu hướng dẫn đang bật cho màn hình <strong class="text-ink-2">{{ displayPageName }}</strong>.
        </p>
        <Link
          v-if="canManage"
          :href="`/help-guides?url=${encodeURIComponent(currentPath)}`"
          class="btn-primary mt-5 text-xs"
          @click="emit('close')"
        >
          ＋ Tạo hướng dẫn cho trang này
        </Link>
      </div>
    </div>

    <!-- Footer thông tin cập nhật & lối tắt quản trị -->
    <div class="border-t border-line bg-surface-soft px-5 pt-3.5 pb-[max(0.9rem,env(safe-area-inset-bottom))]">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <span class="text-[11px] muted">
          <template v-if="guide?.updated_at">Cập nhật: <strong class="text-ink-2">{{ date(guide.updated_at) }}</strong></template>
          <template v-else>Receipt Hub · Trợ giúp theo ngữ cảnh</template>
        </span>

        <div v-if="canManage" class="flex items-center gap-2">
          <Link
            v-if="guide"
            :href="`/help-guides?edit=${guide.id}`"
            class="inline-flex items-center gap-1 rounded-lg border border-brand-200 bg-brand-50 px-2.5 py-1 text-xs font-bold text-brand-700 transition hover:bg-brand-100"
            @click="emit('close')"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" /></svg>
            <span>Sửa hướng dẫn</span>
          </Link>
          <Link
            href="/help-guides"
            class="text-xs font-bold text-brand-600 hover:underline"
            @click="emit('close')"
          >
            Quản lý →
          </Link>
        </div>
      </div>
    </div>
  </aside>
</template>
