<script setup>
/**
 * Component hiển thị nội dung hướng dẫn sử dụng có định dạng đầy đủ:
 * tiêu đề mục chính/phụ, các bước đánh số, gạch đầu dòng, hộp Lưu ý/Mẹo,
 * đường kẻ phân cách, chữ đậm, chữ nghiêng, phím tắt, liên kết an toàn và ảnh minh họa có phóng to lightbox.
 * Hoàn toàn không dùng v-html để đảm bảo an toàn XSS.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';

const props = defineProps({
  content: { type: String, default: '' },
});

const lightbox = ref(null);

/** Chỉ cho phép URL nội bộ (/...) hoặc http(s) hợp lệ để ngăn chặn URL độc hại. */
function isSafeUrl(url) {
  const trimmed = String(url || '').trim();
  if (!trimmed) return false;
  if (trimmed.startsWith('/') && !trimmed.startsWith('//')) return true;
  return /^https?:\/\/[^\s]+$/i.test(trimmed);
}

/** Phân tách nội dung inline thành chữ thường, chữ đậm (**...**), chữ nghiêng (*...*), phím tắt (`...`) và liên kết ([nhãn](url)). */
function parseInline(text) {
  const tokens = [];
  const regex = /(\*\*[^*]+\*\*|\*[^*\n]+\*|`[^`]+`|\[[^\]]+\]\([^)\s]+\))/g;
  let lastIndex = 0;
  let match;

  while ((match = regex.exec(text)) !== null) {
    if (match.index > lastIndex) {
      tokens.push({ type: 'text', value: text.slice(lastIndex, match.index) });
    }
    const raw = match[0];
    if (raw.startsWith('**') && raw.endsWith('**')) {
      tokens.push({ type: 'bold', value: raw.slice(2, -2) });
    } else if (raw.startsWith('*') && raw.endsWith('*')) {
      tokens.push({ type: 'italic', value: raw.slice(1, -1) });
    } else if (raw.startsWith('`') && raw.endsWith('`')) {
      tokens.push({ type: 'code', value: raw.slice(1, -1) });
    } else if (raw.startsWith('[')) {
      const linkMatch = raw.match(/^\[([^\]]+)\]\(([^)\s]+)\)$/);
      if (linkMatch && isSafeUrl(linkMatch[2])) {
        const href = linkMatch[2].trim();
        tokens.push({
          type: 'link',
          label: linkMatch[1].trim(),
          href,
          external: /^https?:\/\//i.test(href),
        });
      } else {
        tokens.push({ type: 'text', value: raw });
      }
    }
    lastIndex = regex.lastIndex;
  }

  if (lastIndex < text.length) {
    tokens.push({ type: 'text', value: text.slice(lastIndex) });
  }

  return tokens.length ? tokens : [{ type: 'text', value: text }];
}

/** Phân tích toàn bộ văn bản hướng dẫn thành danh sách khối hiển thị có cấu trúc. */
const blocks = computed(() => {
  const lines = String(props.content || '').replace(/\r\n/g, '\n').split('\n');
  const result = [];
  let listBlock = null;

  const flushList = () => {
    if (listBlock) {
      result.push(listBlock);
      listBlock = null;
    }
  };

  for (const rawLine of lines) {
    const line = rawLine.trim();
    if (!line) {
      flushList();
      continue;
    }

    if (/^[-*_]{3,}$/.test(line)) {
      flushList();
      result.push({ type: 'hr' });
      continue;
    }

    const imageMatch = line.match(/^!\[([^\]]*)\]\(([^)\s]+)\)$/);
    if (imageMatch && isSafeUrl(imageMatch[2])) {
      flushList();
      result.push({
        type: 'image',
        alt: imageMatch[1].trim() || 'Ảnh minh họa hướng dẫn',
        src: imageMatch[2].trim(),
      });
      continue;
    }

    if (line.startsWith('### ')) {
      flushList();
      result.push({ type: 'h3', tokens: parseInline(line.slice(4).trim()) });
      continue;
    }

    if (line.startsWith('## ')) {
      flushList();
      result.push({ type: 'h2', tokens: parseInline(line.slice(3).trim()) });
      continue;
    }

    if (line.startsWith('# ')) {
      flushList();
      result.push({ type: 'h2', tokens: parseInline(line.slice(2).trim()) });
      continue;
    }

    if (line.startsWith('> ')) {
      flushList();
      const body = line.slice(2).trim();
      const isWarning = /^(lưu ý|cảnh báo|chú ý|quan trọng|⚠)/i.test(body);
      result.push({ type: 'callout', tone: isWarning ? 'warm' : 'brand', tokens: parseInline(body) });
      continue;
    }

    const orderedMatch = line.match(/^(\d+)[.)]\s+(.+)$/);
    if (orderedMatch) {
      if (!listBlock || listBlock.type !== 'ol') {
        flushList();
        listBlock = { type: 'ol', items: [] };
      }
      listBlock.items.push({ num: orderedMatch[1], tokens: parseInline(orderedMatch[2]) });
      continue;
    }

    const bulletMatch = line.match(/^[-*•]\s+(.+)$/);
    if (bulletMatch) {
      if (!listBlock || listBlock.type !== 'ul') {
        flushList();
        listBlock = { type: 'ul', items: [] };
      }
      listBlock.items.push({ tokens: parseInline(bulletMatch[1]) });
      continue;
    }

    flushList();
    result.push({ type: 'p', tokens: parseInline(line) });
  }

  flushList();
  return result;
});

function onKeydown(event) {
  if (event.key === 'Escape' && lightbox.value) {
    lightbox.value = null;
  }
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
  <div class="space-y-3.5 text-sm leading-6 text-ink-2">
    <template v-for="(block, idx) in blocks" :key="idx">
      <hr v-if="block.type === 'hr'" class="my-2 border-line" />

      <figure
        v-else-if="block.type === 'image'"
        class="group overflow-hidden rounded-2xl border border-line bg-surface-soft shadow-xs transition hover:border-brand-200"
      >
        <button
          type="button"
          class="relative block w-full overflow-hidden bg-white text-left"
          title="Bấm để phóng to ảnh minh họa"
          @click="lightbox = block"
        >
          <img
            :src="block.src"
            :alt="block.alt"
            loading="lazy"
            class="max-h-[260px] w-full object-contain transition-transform duration-200 group-hover:scale-[1.01]"
          />
          <span class="pointer-events-none absolute right-2.5 bottom-2.5 inline-flex items-center gap-1 rounded-lg bg-brand-950/75 px-2 py-1 text-[10px] font-bold text-white opacity-90 backdrop-blur-xs transition group-hover:bg-brand-600">
            <svg class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /><line x1="11" y1="8" x2="11" y2="14" /><line x1="8" y1="11" x2="14" y2="11" /></svg>
            Phóng to
          </span>
        </button>
        <figcaption v-if="block.alt" class="border-t border-line px-3.5 py-2 text-[11px] font-medium muted">
          {{ block.alt }}
        </figcaption>
      </figure>

      <h3 v-else-if="block.type === 'h2'" class="border-b border-line pb-1.5 pt-2 text-[15px] font-extrabold tracking-tight text-ink first:pt-0">
        <template v-for="(t, i) in block.tokens" :key="i">
          <strong v-if="t.type === 'bold'" class="font-extrabold text-ink">{{ t.value }}</strong>
          <em v-else-if="t.type === 'italic'" class="italic">{{ t.value }}</em>
          <kbd v-else-if="t.type === 'code'" class="kbd-chip mx-0.5 align-middle">{{ t.value }}</kbd>
          <a v-else-if="t.type === 'link' && t.external" :href="t.href" target="_blank" rel="noopener noreferrer" class="font-bold text-brand-600 underline decoration-brand-200 underline-offset-2 hover:text-brand-700">{{ t.label }}</a>
          <Link v-else-if="t.type === 'link'" :href="t.href" class="font-bold text-brand-600 underline decoration-brand-200 underline-offset-2 hover:text-brand-700">{{ t.label }}</Link>
          <span v-else>{{ t.value }}</span>
        </template>
      </h3>

      <h4 v-else-if="block.type === 'h3'" class="pt-1 text-sm font-bold text-brand-700">
        <template v-for="(t, i) in block.tokens" :key="i">
          <strong v-if="t.type === 'bold'" class="font-extrabold">{{ t.value }}</strong>
          <em v-else-if="t.type === 'italic'" class="italic">{{ t.value }}</em>
          <kbd v-else-if="t.type === 'code'" class="kbd-chip mx-0.5 align-middle">{{ t.value }}</kbd>
          <a v-else-if="t.type === 'link' && t.external" :href="t.href" target="_blank" rel="noopener noreferrer" class="font-bold underline underline-offset-2">{{ t.label }}</a>
          <Link v-else-if="t.type === 'link'" :href="t.href" class="font-bold underline underline-offset-2">{{ t.label }}</Link>
          <span v-else>{{ t.value }}</span>
        </template>
      </h4>

      <div
        v-else-if="block.type === 'callout'"
        class="flex items-start gap-2.5 rounded-xl border px-3.5 py-3 text-xs leading-5 font-medium"
        :class="block.tone === 'warm' ? 'border-warm-200 bg-warm-50 text-warm-700' : 'border-brand-200 bg-brand-50 text-brand-700'"
      >
        <svg v-if="block.tone === 'warm'" class="mt-0.5 h-4 w-4 shrink-0 text-warm-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" /><line x1="12" y1="9" x2="12" y2="13" /><line x1="12" y1="17" x2="12.01" y2="17" /></svg>
        <svg v-else class="mt-0.5 h-4 w-4 shrink-0 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10" /><line x1="12" y1="16" x2="12" y2="12" /><line x1="12" y1="8" x2="12.01" y2="8" /></svg>
        <div class="min-w-0 flex-1">
          <template v-for="(t, i) in block.tokens" :key="i">
            <strong v-if="t.type === 'bold'" class="font-extrabold">{{ t.value }}</strong>
            <em v-else-if="t.type === 'italic'" class="italic">{{ t.value }}</em>
            <kbd v-else-if="t.type === 'code'" class="kbd-chip mx-0.5 align-middle">{{ t.value }}</kbd>
            <a v-else-if="t.type === 'link' && t.external" :href="t.href" target="_blank" rel="noopener noreferrer" class="font-extrabold underline underline-offset-2">{{ t.label }}</a>
            <Link v-else-if="t.type === 'link'" :href="t.href" class="font-extrabold underline underline-offset-2">{{ t.label }}</Link>
            <span v-else>{{ t.value }}</span>
          </template>
        </div>
      </div>

      <ol v-else-if="block.type === 'ol'" class="space-y-2.5">
        <li v-for="(item, j) in block.items" :key="j" class="flex items-start gap-2.5">
          <span class="mt-0.5 flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-brand-100 px-1 text-[11px] font-extrabold text-brand-700 tabular-nums">
            {{ item.num }}
          </span>
          <span class="min-w-0 flex-1">
            <template v-for="(t, i) in item.tokens" :key="i">
              <strong v-if="t.type === 'bold'" class="font-bold text-ink">{{ t.value }}</strong>
              <em v-else-if="t.type === 'italic'" class="italic">{{ t.value }}</em>
              <kbd v-else-if="t.type === 'code'" class="kbd-chip mx-0.5 align-middle">{{ t.value }}</kbd>
              <a v-else-if="t.type === 'link' && t.external" :href="t.href" target="_blank" rel="noopener noreferrer" class="font-bold text-brand-600 underline decoration-brand-200 underline-offset-2 hover:text-brand-700">{{ t.label }}</a>
              <Link v-else-if="t.type === 'link'" :href="t.href" class="font-bold text-brand-600 underline decoration-brand-200 underline-offset-2 hover:text-brand-700">{{ t.label }}</Link>
              <span v-else>{{ t.value }}</span>
            </template>
          </span>
        </li>
      </ol>

      <ul v-else-if="block.type === 'ul'" class="space-y-2">
        <li v-for="(item, j) in block.items" :key="j" class="flex items-start gap-2.5">
          <span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-brand-500"></span>
          <span class="min-w-0 flex-1">
            <template v-for="(t, i) in item.tokens" :key="i">
              <strong v-if="t.type === 'bold'" class="font-bold text-ink">{{ t.value }}</strong>
              <em v-else-if="t.type === 'italic'" class="italic">{{ t.value }}</em>
              <kbd v-else-if="t.type === 'code'" class="kbd-chip mx-0.5 align-middle">{{ t.value }}</kbd>
              <a v-else-if="t.type === 'link' && t.external" :href="t.href" target="_blank" rel="noopener noreferrer" class="font-bold text-brand-600 underline decoration-brand-200 underline-offset-2 hover:text-brand-700">{{ t.label }}</a>
              <Link v-else-if="t.type === 'link'" :href="t.href" class="font-bold text-brand-600 underline decoration-brand-200 underline-offset-2 hover:text-brand-700">{{ t.label }}</Link>
              <span v-else>{{ t.value }}</span>
            </template>
          </span>
        </li>
      </ul>

      <p v-else>
        <template v-for="(t, i) in block.tokens" :key="i">
          <strong v-if="t.type === 'bold'" class="font-bold text-ink">{{ t.value }}</strong>
          <em v-else-if="t.type === 'italic'" class="italic">{{ t.value }}</em>
          <kbd v-else-if="t.type === 'code'" class="kbd-chip mx-0.5 align-middle">{{ t.value }}</kbd>
          <a v-else-if="t.type === 'link' && t.external" :href="t.href" target="_blank" rel="noopener noreferrer" class="font-bold text-brand-600 underline decoration-brand-200 underline-offset-2 hover:text-brand-700">{{ t.label }}</a>
          <Link v-else-if="t.type === 'link'" :href="t.href" class="font-bold text-brand-600 underline decoration-brand-200 underline-offset-2 hover:text-brand-700">{{ t.label }}</Link>
          <span v-else>{{ t.value }}</span>
        </template>
      </p>
    </template>

    <!-- Lightbox phóng to ảnh minh họa -->
    <Teleport to="body">
      <div
        v-if="lightbox"
        class="fixed inset-0 z-[70] flex items-center justify-center bg-brand-950/85 p-4 backdrop-blur-sm"
        @click.self="lightbox = null"
      >
        <div class="animate-fade-up relative max-h-[92vh] w-full max-w-4xl overflow-hidden rounded-2xl border border-white/15 bg-white shadow-2xl">
          <div class="flex items-center justify-between gap-3 border-b border-line bg-surface-soft px-4 py-3">
            <span class="truncate text-xs font-bold text-ink">{{ lightbox.alt }}</span>
            <button
              type="button"
              class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl border border-line bg-white text-muted hover:border-brand-200 hover:text-brand-600"
              aria-label="Đóng xem ảnh"
              @click="lightbox = null"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
            </button>
          </div>
          <div class="flex max-h-[82vh] items-center justify-center overflow-auto bg-brand-950 p-4">
            <img :src="lightbox.src" :alt="lightbox.alt" class="max-h-[76vh] max-w-full rounded-xl bg-white object-contain shadow-xl" />
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
