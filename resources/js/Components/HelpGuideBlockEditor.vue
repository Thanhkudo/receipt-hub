<script setup>
/**
 * Trình soạn thảo hướng dẫn sử dụng 2 chế độ:
 * - Soạn trực quan: chỉnh sửa theo từng khối (Tiêu đề chính/phụ, Đoạn văn, Các bước 1-2-3, Gạch đầu dòng, Hộp Lưu ý/Mẹo, Ảnh minh họa, Đường kẻ ngang).
 * - Văn bản thuần: kèm thanh nút chèn nhanh tại vị trí con trỏ, dán ảnh Ctrl+V và bảng tra cứu cú pháp đầy đủ bấm để chèn.
 */
import { nextTick, ref, watch } from 'vue';

const props = defineProps({
  modelValue: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue']);

const mode = ref('visual'); // 'visual' | 'raw'
const blocks = ref([]);
const uploading = ref(false);
const uploadError = ref('');
const fileInput = ref(null);
const rawTextarea = ref(null);
const replaceBlockId = ref(null);
const showSyntaxHelp = ref(true);

let uid = 1;
let lastEmitted = null;

/** Danh sách đầy đủ toàn bộ cú pháp hỗ trợ để hiển thị bảng tra cứu & chèn nhanh 1 chạm ở chế độ Văn bản thuần. */
const SYNTAX_GUIDE = [
  { label: 'Tiêu đề mục chính', syntax: '## Tiêu đề mục', desc: 'Phân tách các phần lớn (1. Mô tả, 2. Các bước...)', snippet: '\n## Tiêu đề mục\n' },
  { label: 'Tiêu đề mục phụ', syntax: '### Tiêu đề phụ', desc: 'Tiêu đề nhỏ bên trong một mục lớn', snippet: '\n### Tiêu đề phụ\n' },
  { label: 'Các bước đánh số', syntax: '1. Nội dung bước', desc: 'Tự tạo vòng tròn số 1, 2, 3 rõ ràng', snippet: '\n1. Bước thứ nhất\n2. Bước thứ hai\n' },
  { label: 'Gạch đầu dòng', syntax: '- Ý chính', desc: 'Liệt kê các ý không cần thứ tự (dùng - hoặc *)', snippet: '\n- Ý chính thứ nhất\n- Ý chính thứ hai\n' },
  { label: 'Hộp Lưu ý (vàng)', syntax: '> Lưu ý: Nội dung', desc: 'Cảnh báo quan trọng để thao tác đúng luồng', snippet: '\n> Lưu ý: Nội dung cần chú ý để đúng luồng.\n' },
  { label: 'Hộp Mẹo (xanh)', syntax: '> Mẹo: Nội dung', desc: 'Gợi ý thao tác nhanh, tiện lợi hơn', snippet: '\n> Mẹo: Nội dung gợi ý thao tác nhanh.\n' },
  { label: 'Chữ in đậm', syntax: '**chữ đậm**', desc: 'Nhấn mạnh tên nút, tên chức năng', snippet: '**chữ đậm**' },
  { label: 'Chữ in nghiêng', syntax: '*chữ nghiêng*', desc: 'Chú thích thuật ngữ hoặc ví dụ', snippet: '*chữ nghiêng*' },
  { label: 'Phím tắt / Mã', syntax: '`Ctrl+K`', desc: 'Hiển thị dạng thẻ phím tắt nổi bật', snippet: '`Ctrl+K`' },
  { label: 'Liên kết nhanh', syntax: '[Tên trang](/restaurants)', desc: 'Bấm trực tiếp để nhảy sang trang khác', snippet: '[Mở trang Chi nhánh](/restaurants)' },
  { label: 'Ảnh minh họa', syntax: '![Chú thích](đường-dẫn)', desc: 'Hiển thị ảnh có khung & phóng to lightbox', snippet: '\n![Chú thích ảnh](/images/guides/dashboard.svg)\n' },
  { label: 'Đường kẻ phân cách', syntax: '---', desc: 'Kẻ đường ngang chia rõ 2 khu vực nội dung', snippet: '\n---\n' },
];

/** Tạo ID duy nhất cho từng khối hiển thị trong trình soạn thảo. */
const nextId = () => `blk_${uid++}`;

/** Chuyển nội dung văn bản lưu trong DB thành danh sách khối trực quan để người dùng sửa dễ dàng. */
function parseToBlocks(rawText) {
  const lines = String(rawText || '').replace(/\r\n/g, '\n').split('\n');
  const parsed = [];
  let currentList = null;

  const flushList = () => {
    if (currentList) {
      parsed.push(currentList);
      currentList = null;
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
      parsed.push({ id: nextId(), type: 'divider' });
      continue;
    }

    const imageMatch = line.match(/^!\[([^\]]*)\]\(([^)\s]+)\)$/);
    if (imageMatch) {
      flushList();
      parsed.push({
        id: nextId(),
        type: 'image',
        alt: imageMatch[1].trim(),
        src: imageMatch[2].trim(),
      });
      continue;
    }

    if (line.startsWith('### ')) {
      flushList();
      parsed.push({ id: nextId(), type: 'heading', level: 3, text: line.slice(4).trim() });
      continue;
    }

    if (line.startsWith('## ')) {
      flushList();
      parsed.push({ id: nextId(), type: 'heading', level: 2, text: line.slice(3).trim() });
      continue;
    }

    if (line.startsWith('# ')) {
      flushList();
      parsed.push({ id: nextId(), type: 'heading', level: 2, text: line.slice(2).trim() });
      continue;
    }

    if (line.startsWith('> ')) {
      flushList();
      const body = line.slice(2).trim();
      const isWarm = /^(lưu ý|cảnh báo|chú ý|quan trọng|⚠)/i.test(body);
      const cleaned = body.replace(/^(lưu ý|mẹo)\s*:\s*/i, '');
      parsed.push({
        id: nextId(),
        type: 'callout',
        tone: isWarm ? 'warm' : 'brand',
        text: cleaned,
      });
      continue;
    }

    const orderedMatch = line.match(/^(\d+)[.)]\s+(.+)$/);
    if (orderedMatch) {
      if (!currentList || currentList.type !== 'steps') {
        flushList();
        currentList = { id: nextId(), type: 'steps', items: [] };
      }
      currentList.items.push(orderedMatch[2]);
      continue;
    }

    const bulletMatch = line.match(/^[-*•]\s+(.+)$/);
    if (bulletMatch) {
      if (!currentList || currentList.type !== 'bullets') {
        flushList();
        currentList = { id: nextId(), type: 'bullets', items: [] };
      }
      currentList.items.push(bulletMatch[1]);
      continue;
    }

    flushList();
    parsed.push({ id: nextId(), type: 'paragraph', text: line });
  }

  flushList();
  return parsed;
}

/** Chuyển danh sách khối trực quan ngược lại thành chuỗi chuẩn để lưu vào cơ sở dữ liệu. */
function serializeBlocks(list) {
  const parts = [];

  for (const block of list) {
    if (block.type === 'divider') {
      parts.push('---');
    } else if (block.type === 'heading') {
      const text = String(block.text || '').trim();
      if (text) parts.push(`${block.level === 3 ? '###' : '##'} ${text}`);
    } else if (block.type === 'paragraph') {
      const text = String(block.text || '').trim();
      if (text) parts.push(text);
    } else if (block.type === 'steps') {
      const valid = (block.items || []).map((s) => String(s || '').trim()).filter(Boolean);
      if (valid.length) {
        parts.push(valid.map((item, idx) => `${idx + 1}. ${item}`).join('\n'));
      }
    } else if (block.type === 'bullets') {
      const valid = (block.items || []).map((s) => String(s || '').trim()).filter(Boolean);
      if (valid.length) {
        parts.push(valid.map((item) => `- ${item}`).join('\n'));
      }
    } else if (block.type === 'callout') {
      const text = String(block.text || '').trim();
      if (text) {
        const hasOwnPrefix = /^(lưu ý|cảnh báo|chú ý|quan trọng|mẹo|⚠)/i.test(text);
        const prefix = hasOwnPrefix ? '' : (block.tone === 'warm' ? 'Lưu ý: ' : 'Mẹo: ');
        parts.push(`> ${prefix}${text}`);
      }
    } else if (block.type === 'image') {
      const src = String(block.src || '').trim();
      if (src) {
        const alt = String(block.alt || '').replace(/[\[\]\(\)\r\n]+/g, ' ').trim() || 'Ảnh minh họa';
        parts.push(`![${alt}](${src})`);
      }
    }
  }

  return parts.join('\n\n');
}

/** Đồng bộ khi nội dung từ bên ngoài thay đổi (VD: mở hướng dẫn khác để sửa). */
watch(
  () => props.modelValue,
  (val) => {
    if (val === lastEmitted) return;
    blocks.value = parseToBlocks(val);
    lastEmitted = val;
  },
  { immediate: true },
);

/** Phát sự kiện cập nhật chuỗi nội dung mỗi khi người dùng chỉnh sửa các khối. */
function syncUp() {
  const out = serializeBlocks(blocks.value);
  lastEmitted = out;
  emit('update:modelValue', out);
}

/** Chèn nhanh một đoạn cú pháp vào đúng vị trí con trỏ của ô Văn bản thuần. */
async function insertRawSnippet(snippet) {
  const current = String(props.modelValue || '');
  const el = rawTextarea.value;
  if (!el) {
    const nextVal = `${current}${current ? '\n' : ''}${snippet}`;
    lastEmitted = nextVal;
    emit('update:modelValue', nextVal);
    return;
  }

  const start = el.selectionStart ?? current.length;
  const end = el.selectionEnd ?? current.length;
  const nextVal = `${current.slice(0, start)}${snippet}${current.slice(end)}`;
  lastEmitted = nextVal;
  emit('update:modelValue', nextVal);

  await nextTick();
  el.focus();
  const cursor = start + snippet.length;
  el.setSelectionRange(cursor, cursor);
}

/** Thêm một khối mới vào cuối danh sách trong chế độ Trực quan. */
function addBlock(type) {
  if (type === 'heading') {
    blocks.value.push({ id: nextId(), type: 'heading', level: 2, text: '' });
  } else if (type === 'paragraph') {
    blocks.value.push({ id: nextId(), type: 'paragraph', text: '' });
  } else if (type === 'steps') {
    blocks.value.push({ id: nextId(), type: 'steps', items: [''] });
  } else if (type === 'bullets') {
    blocks.value.push({ id: nextId(), type: 'bullets', items: [''] });
  } else if (type === 'callout') {
    blocks.value.push({ id: nextId(), type: 'callout', tone: 'warm', text: '' });
  } else if (type === 'divider') {
    blocks.value.push({ id: nextId(), type: 'divider' });
  }
  syncUp();
}

/** Chèn nhanh bộ khung chuẩn 3 phần (Mô tả chung + Từng bước + Lưu ý) cho hướng dẫn mới. */
function applyStandardTemplate() {
  blocks.value = [
    { id: nextId(), type: 'heading', level: 2, text: '1. Mô tả chung' },
    { id: nextId(), type: 'paragraph', text: 'Giới thiệu ngắn gọn mục đích và chức năng chính của màn hình này.' },
    { id: nextId(), type: 'heading', level: 2, text: '2. Hướng dẫn thao tác từng bước' },
    { id: nextId(), type: 'steps', items: ['Bước 1: ...', 'Bước 2: ...', 'Bước 3: ...'] },
    { id: nextId(), type: 'heading', level: 2, text: '3. Lưu ý để thao tác đúng luồng' },
    { id: nextId(), type: 'callout', tone: 'warm', text: 'Những điểm quan trọng cần kiểm tra để dữ liệu chính xác.' },
  ];
  syncUp();
}

/** Di chuyển khối lên hoặc xuống một vị trí. */
function moveBlock(index, delta) {
  const next = index + delta;
  if (next < 0 || next >= blocks.value.length) return;
  const copy = [...blocks.value];
  const [item] = copy.splice(index, 1);
  copy.splice(next, 0, item);
  blocks.value = copy;
  syncUp();
}

/** Xóa một khối khỏi nội dung. */
function removeBlock(index) {
  blocks.value.splice(index, 1);
  syncUp();
}

/** Thêm mục con vào khối Bước hoặc Gạch đầu dòng. */
function addListItem(block, afterIndex = null) {
  if (afterIndex === null) {
    block.items.push('');
  } else {
    block.items.splice(afterIndex + 1, 0, '');
  }
  syncUp();
}

/** Xóa một mục con trong khối Bước hoặc Gạch đầu dòng (giữ lại tối thiểu 1 ô nhập). */
function removeListItem(block, idx) {
  if (block.items.length <= 1) {
    block.items[0] = '';
  } else {
    block.items.splice(idx, 1);
  }
  syncUp();
}

/** Đọc XSRF-TOKEN từ cookie của Laravel để gửi yêu cầu tải ảnh an toàn. */
function getXsrfToken() {
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  return match ? decodeURIComponent(match[1]) : '';
}

/** Mở hộp chọn tệp ảnh để thêm mới hoặc thay ảnh của một khối ảnh có sẵn. */
function triggerImageUpload(blockId = null) {
  replaceBlockId.value = blockId;
  fileInput.value?.click();
}

/** Tải ảnh minh họa lên máy chủ và thêm vào nội dung theo chế độ đang mở (Trực quan hoặc Văn bản thuần). */
async function uploadImageFile(file) {
  if (!file || uploading.value) return;
  uploadError.value = '';
  uploading.value = true;

  try {
    const formData = new FormData();
    formData.append('image', file);

    const response = await fetch('/help-guides/upload-image', {
      method: 'POST',
      headers: {
        'X-XSRF-TOKEN': getXsrfToken(),
        Accept: 'application/json',
      },
      body: formData,
      credentials: 'same-origin',
    });

    const payload = await response.json().catch(() => ({}));
    if (!response.ok) {
      uploadError.value = payload?.errors?.image?.[0] || payload?.message || 'Không thể tải ảnh minh họa lên.';
      return;
    }

    if (mode.value === 'raw') {
      await insertRawSnippet(`\n${payload.markdown}\n`);
    } else if (replaceBlockId.value) {
      const target = blocks.value.find((b) => b.id === replaceBlockId.value);
      if (target) {
        target.src = payload.url;
        if (!target.alt) target.alt = payload.alt || 'Ảnh minh họa';
      }
      syncUp();
    } else {
      blocks.value.push({
        id: nextId(),
        type: 'image',
        alt: payload.alt || 'Ảnh minh họa',
        src: payload.url,
      });
      syncUp();
    }
  } catch {
    uploadError.value = 'Lỗi kết nối khi tải ảnh minh họa.';
  } finally {
    uploading.value = false;
    replaceBlockId.value = null;
    if (fileInput.value) fileInput.value.value = '';
  }
}

/** Hỗ trợ dán ảnh chụp màn hình (Ctrl+V) trực tiếp ở cả 2 chế độ soạn thảo. */
function onPaste(event) {
  const items = event.clipboardData?.items;
  if (!items) return;
  for (const item of items) {
    if (item.type.startsWith('image/')) {
      const file = item.getAsFile();
      if (file) {
        event.preventDefault();
        uploadImageFile(file);
        break;
      }
    }
  }
}

/** Chuyển qua lại giữa chế độ Trực quan (khối) và Văn bản thuần. */
async function switchMode(nextMode) {
  if (nextMode === 'visual' && mode.value === 'raw') {
    blocks.value = parseToBlocks(props.modelValue);
  }
  mode.value = nextMode;
  await nextTick();
}

function onRawInput(event) {
  lastEmitted = event.target.value;
  emit('update:modelValue', event.target.value);
}
</script>

<template>
  <div class="space-y-3" @paste="onPaste">
    <!-- Thanh tiêu đề & chuyển chế độ -->
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div class="flex flex-wrap items-center gap-2">
        <span class="label !mb-0">Nội dung hướng dẫn *</span>
        <button
          v-if="!blocks.length && mode === 'visual'"
          type="button"
          class="rounded-lg border border-brand-200 bg-brand-50 px-2.5 py-1 text-[11px] font-bold text-brand-700 hover:bg-brand-100"
          @click="applyStandardTemplate"
        >
          ✦ Chèn mẫu 3 phần chuẩn
        </button>
      </div>

      <div class="inline-flex rounded-xl border border-line bg-surface-soft p-0.5 text-[11px] font-bold">
        <button
          type="button"
          class="rounded-lg px-2.5 py-1 transition"
          :class="mode === 'visual' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted hover:text-ink'"
          @click="switchMode('visual')"
        >
          Soạn trực quan
        </button>
        <button
          type="button"
          class="rounded-lg px-2.5 py-1 transition"
          :class="mode === 'raw' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted hover:text-ink'"
          @click="switchMode('raw')"
        >
          Văn bản thuần
        </button>
      </div>
    </div>

    <input
      ref="fileInput"
      type="file"
      accept="image/jpeg,image/png,image/webp,image/gif"
      class="hidden"
      @change="uploadImageFile($event.target.files?.[0])"
    />

    <p v-if="uploadError" class="rounded-xl border border-danger-200 bg-danger-50 px-3 py-2 text-xs font-semibold text-danger-700">
      {{ uploadError }}
    </p>

    <!-- CHẾ ĐỘ SOẠN TRỰC QUAN DẠNG KHỐI -->
    <template v-if="mode === 'visual'">
      <div v-if="blocks.length" class="space-y-2.5">
        <div
          v-for="(block, idx) in blocks"
          :key="block.id"
          class="rounded-2xl border border-line bg-white p-3.5 shadow-2xs transition hover:border-brand-200"
        >
          <!-- Đầu thẻ mỗi khối: nhãn loại + nút Lên / Xuống / Xóa -->
          <div class="mb-2.5 flex items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
              <span
                class="badge"
                :class="{
                  'badge-green': block.type === 'heading' || block.type === 'steps',
                  'badge-slate': block.type === 'paragraph' || block.type === 'bullets' || block.type === 'divider',
                  'badge-amber': block.type === 'callout' && block.tone === 'warm',
                  'badge-blue': block.type === 'image' || (block.type === 'callout' && block.tone === 'brand'),
                }"
              >
                {{
                  {
                    heading: block.level === 3 ? 'Tiêu đề mục phụ' : 'Tiêu đề mục chính',
                    paragraph: 'Đoạn văn bản',
                    steps: 'Các bước thao tác',
                    bullets: 'Gạch đầu dòng',
                    callout: block.tone === 'warm' ? 'Lưu ý quan trọng' : 'Mẹo thao tác',
                    image: 'Ảnh minh họa',
                    divider: 'Đường kẻ phân cách',
                  }[block.type]
                }}
              </span>

              <!-- Chọn cấp tiêu đề Mục chính / Mục phụ -->
              <div v-if="block.type === 'heading'" class="inline-flex rounded-lg border border-line bg-surface-soft p-0.5 text-[10px] font-bold">
                <button type="button" class="rounded-md px-2 py-0.5 transition" :class="block.level !== 3 ? 'bg-brand-100 text-brand-700' : 'text-muted'" @click="block.level = 2; syncUp()">Mục chính</button>
                <button type="button" class="rounded-md px-2 py-0.5 transition" :class="block.level === 3 ? 'bg-brand-100 text-brand-700' : 'text-muted'" @click="block.level = 3; syncUp()">Mục phụ</button>
              </div>

              <!-- Nút chuyển màu Lưu ý / Mẹo ngay trên khối callout -->
              <div v-if="block.type === 'callout'" class="inline-flex rounded-lg border border-line bg-surface-soft p-0.5 text-[10px] font-bold">
                <button type="button" class="rounded-md px-2 py-0.5 transition" :class="block.tone === 'warm' ? 'bg-warm-100 text-warm-700' : 'text-muted'" @click="block.tone = 'warm'; syncUp()">Lưu ý</button>
                <button type="button" class="rounded-md px-2 py-0.5 transition" :class="block.tone === 'brand' ? 'bg-brand-100 text-brand-700' : 'text-muted'" @click="block.tone = 'brand'; syncUp()">Mẹo</button>
              </div>
            </div>

            <div class="flex items-center gap-1">
              <button type="button" class="flex h-6 w-6 items-center justify-center rounded-lg border border-line bg-surface-soft text-xs font-bold text-muted hover:border-brand-200 hover:text-brand-600 disabled:opacity-35" title="Đưa lên trên" :disabled="idx === 0" @click="moveBlock(idx, -1)">↑</button>
              <button type="button" class="flex h-6 w-6 items-center justify-center rounded-lg border border-line bg-surface-soft text-xs font-bold text-muted hover:border-brand-200 hover:text-brand-600 disabled:opacity-35" title="Đưa xuống dưới" :disabled="idx === blocks.length - 1" @click="moveBlock(idx, 1)">↓</button>
              <button type="button" class="flex h-6 w-6 items-center justify-center rounded-lg border border-line bg-surface-soft text-xs font-bold text-danger-700 hover:border-danger-200 hover:bg-danger-50" title="Xóa khối này" @click="removeBlock(idx)">×</button>
            </div>
          </div>

          <hr v-if="block.type === 'divider'" class="my-1 border-line-strong" />

          <input
            v-else-if="block.type === 'heading'"
            v-model="block.text"
            type="text"
            class="input font-extrabold text-ink"
            :class="block.level === 3 ? 'text-sm' : ''"
            placeholder="VD: 1. Mô tả chung hoặc 2. Hướng dẫn thao tác từng bước"
            @input="syncUp"
          />

          <textarea
            v-else-if="block.type === 'paragraph'"
            v-model="block.text"
            rows="2"
            class="input text-sm leading-6"
            placeholder="Nhập đoạn giải thích... (hỗ trợ **đậm**, *nghiêng*, `phím tắt`, [tên liên kết](/đường-dẫn))"
            @input="syncUp"
          ></textarea>

          <div v-else-if="block.type === 'steps'" class="space-y-2">
            <div v-for="(stepText, sIdx) in block.items" :key="sIdx" class="flex items-start gap-2">
              <span class="mt-2 flex h-6 min-w-6 shrink-0 items-center justify-center rounded-full bg-brand-100 text-xs font-extrabold text-brand-700 tabular-nums">
                {{ sIdx + 1 }}
              </span>
              <input
                v-model="block.items[sIdx]"
                type="text"
                class="input !py-1.5 text-sm"
                :placeholder="`Nhập nội dung bước ${sIdx + 1}... (Enter để thêm bước mới)`"
                @input="syncUp"
                @keydown.enter.prevent="addListItem(block, sIdx)"
              />
              <button type="button" class="mt-1 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-danger-50 hover:text-danger-700" title="Xóa bước này" @click="removeListItem(block, sIdx)">×</button>
            </div>
            <button type="button" class="ml-8 inline-flex items-center gap-1 rounded-lg bg-brand-50 px-2.5 py-1 text-xs font-bold text-brand-700 hover:bg-brand-100" @click="addListItem(block)">
              ＋ Thêm bước
            </button>
          </div>

          <div v-else-if="block.type === 'bullets'" class="space-y-2">
            <div v-for="(bulletText, bIdx) in block.items" :key="bIdx" class="flex items-center gap-2">
              <span class="h-2 w-2 shrink-0 rounded-full bg-brand-500"></span>
              <input
                v-model="block.items[bIdx]"
                type="text"
                class="input !py-1.5 text-sm"
                placeholder="Nhập ý chính... (Enter để thêm dòng mới)"
                @input="syncUp"
                @keydown.enter.prevent="addListItem(block, bIdx)"
              />
              <button type="button" class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-danger-50 hover:text-danger-700" title="Xóa dòng này" @click="removeListItem(block, bIdx)">×</button>
            </div>
            <button type="button" class="ml-4 inline-flex items-center gap-1 rounded-lg bg-surface-soft px-2.5 py-1 text-xs font-bold text-ink-2 ring-1 ring-line hover:border-brand-200 hover:text-brand-600" @click="addListItem(block)">
              ＋ Thêm gạch đầu dòng
            </button>
          </div>

          <textarea
            v-else-if="block.type === 'callout'"
            v-model="block.text"
            rows="2"
            class="input text-sm leading-6"
            :class="block.tone === 'warm' ? '!border-warm-200 !bg-warm-50/70' : '!border-brand-200 !bg-brand-50/60'"
            :placeholder="block.tone === 'warm' ? 'Nhập lưu ý quan trọng giúp người dùng thao tác đúng luồng...' : 'Nhập mẹo giúp thao tác nhanh hơn...'"
            @input="syncUp"
          ></textarea>

          <div v-else-if="block.type === 'image'" class="space-y-2.5">
            <div class="flex flex-col gap-3 rounded-xl border border-line bg-surface-soft p-3 sm:flex-row sm:items-center">
              <img :src="block.src" :alt="block.alt || 'Ảnh minh họa'" class="h-24 w-full shrink-0 rounded-lg border border-line bg-white object-contain sm:w-40" />
              <div class="min-w-0 flex-1 space-y-2">
                <div>
                  <label class="mb-1 block text-[11px] font-bold muted">Chú thích hiển thị dưới ảnh</label>
                  <input v-model="block.alt" type="text" class="input !py-1.5 text-xs" placeholder="VD: Sơ đồ thao tác quét hóa đơn 3 bước" @input="syncUp" />
                </div>
                <button type="button" class="btn-soft !px-3 !py-1 text-xs" :disabled="uploading" @click="triggerImageUpload(block.id)">
                  {{ uploading && replaceBlockId === block.id ? 'Đang tải ảnh…' : 'Đổi ảnh khác' }}
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div v-else class="rounded-2xl border border-dashed border-line-strong bg-surface-soft px-5 py-8 text-center">
        <p class="text-sm font-bold text-ink">Chưa có nội dung hướng dẫn</p>
        <p class="mt-1 text-xs muted">Bấm nút chèn mẫu 3 phần hoặc thêm từng khối nội dung ngay bên dưới.</p>
        <button type="button" class="btn-soft mt-3 text-xs" @click="applyStandardTemplate">
          ✦ Chèn mẫu 3 phần chuẩn (Mô tả · Các bước · Lưu ý)
        </button>
      </div>

      <!-- Thanh thêm khối mới nhanh gọn -->
      <div class="rounded-2xl border border-line bg-surface-soft p-3">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
          <span class="text-[11px] font-extrabold uppercase tracking-[.08em] muted">Thêm khối nội dung mới</span>
          <span class="text-[11px] muted">Dán ảnh chụp màn hình bằng <kbd class="kbd-chip">Ctrl+V</kbd></span>
        </div>
        <div class="flex flex-wrap gap-1.5">
          <button type="button" class="pill-btn !py-1.5" @click="addBlock('heading')">＋ Tiêu đề mục</button>
          <button type="button" class="pill-btn !py-1.5" @click="addBlock('paragraph')">＋ Đoạn văn</button>
          <button type="button" class="pill-btn !py-1.5" @click="addBlock('steps')">＋ Các bước (1, 2, 3)</button>
          <button type="button" class="pill-btn !py-1.5" @click="addBlock('bullets')">＋ Gạch đầu dòng</button>
          <button type="button" class="pill-btn !py-1.5" @click="addBlock('callout')">＋ Lưu ý / Mẹo</button>
          <button type="button" class="pill-btn !py-1.5" @click="addBlock('divider')">＋ Đường kẻ ngang</button>
          <button
            type="button"
            class="inline-flex items-center gap-1.5 rounded-full border border-brand-200 bg-brand-50 px-3 py-1.5 text-xs font-bold text-brand-700 transition hover:bg-brand-100 disabled:opacity-50"
            :disabled="uploading"
            @click="triggerImageUpload(null)"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" /><circle cx="8.5" cy="8.5" r="1.5" /><polyline points="21 15 16 10 5 21" /></svg>
            <span>{{ uploading && !replaceBlockId ? 'Đang tải ảnh…' : '＋ Tải ảnh minh họa' }}</span>
          </button>
        </div>
      </div>
    </template>

    <!-- CHẾ ĐỘ VĂN BẢN THUẦN (có thanh chèn nhanh + bảng cú pháp đầy đủ bấm để chèn) -->
    <div v-else class="space-y-2.5">
      <div class="flex flex-wrap items-center gap-1.5 rounded-xl border border-line bg-surface-soft p-2">
        <button
          type="button"
          class="inline-flex items-center gap-1 rounded-lg border border-brand-200 bg-brand-50 px-2.5 py-1 text-[11px] font-bold text-brand-700 transition hover:bg-brand-100 disabled:opacity-50"
          :disabled="uploading"
          @click="triggerImageUpload(null)"
        >
          <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" /><circle cx="8.5" cy="8.5" r="1.5" /><polyline points="21 15 16 10 5 21" /></svg>
          <span>{{ uploading ? 'Đang tải ảnh…' : '+ Tải ảnh' }}</span>
        </button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] font-bold text-ink-2 hover:border-brand-200 hover:text-brand-600" @click="insertRawSnippet('\n## Tiêu đề mục\n')">## Mục chính</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] font-bold text-ink-2 hover:border-brand-200 hover:text-brand-600" @click="insertRawSnippet('\n### Tiêu đề phụ\n')">### Mục phụ</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] font-bold text-ink-2 hover:border-brand-200 hover:text-brand-600" @click="insertRawSnippet('\n1. Bước 1\n2. Bước 2\n')">1. Bước</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] font-bold text-ink-2 hover:border-brand-200 hover:text-brand-600" @click="insertRawSnippet('\n- Ý chính\n')">- Gạch đầu dòng</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] font-bold text-warm-700 hover:border-warm-200 hover:bg-warm-50" @click="insertRawSnippet('\n> Lưu ý: Nội dung quan trọng.\n')">Lưu ý</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] font-bold text-brand-700 hover:border-brand-200 hover:bg-brand-50" @click="insertRawSnippet('\n> Mẹo: Nội dung gợi ý.\n')">Mẹo</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] font-bold text-ink-2 hover:border-brand-200 hover:text-brand-600" @click="insertRawSnippet('**chữ đậm**')">**Đậm**</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] italic font-semibold text-ink-2 hover:border-brand-200 hover:text-brand-600" @click="insertRawSnippet('*chữ nghiêng*')">*Nghiêng*</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 font-mono text-[11px] font-bold text-ink-2 hover:border-brand-200 hover:text-brand-600" @click="insertRawSnippet('`Ctrl+K`')">`Phím tắt`</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] font-bold text-ink-2 hover:border-brand-200 hover:text-brand-600" @click="insertRawSnippet('[Tên liên kết](/invoices)')">Liên kết</button>
        <button type="button" class="rounded-lg border border-line bg-white px-2 py-1 text-[11px] font-bold text-ink-2 hover:border-brand-200 hover:text-brand-600" @click="insertRawSnippet('\n---\n')">--- Kẻ ngang</button>
      </div>

      <textarea
        ref="rawTextarea"
        :value="modelValue"
        rows="13"
        class="input font-mono text-xs leading-6"
        placeholder="## 1. Mô tả chung&#10;Nội dung..."
        @input="onRawInput"
      ></textarea>

      <!-- Bảng tra cứu cú pháp đầy đủ — bấm vào từng thẻ để chèn nhanh -->
      <div class="rounded-2xl border border-line bg-surface-soft p-3.5">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <span class="text-xs font-extrabold text-ink">Bảng cú pháp hỗ trợ đầy đủ</span>
            <span class="ml-1.5 text-[11px] muted">(bấm vào từng mục để chèn nhanh, hoặc chuyển lại tab <strong>Soạn trực quan</strong> bất cứ lúc nào)</span>
          </div>
          <button type="button" class="text-[11px] font-bold text-brand-600 hover:underline" @click="showSyntaxHelp = !showSyntaxHelp">
            {{ showSyntaxHelp ? 'Thu gọn' : 'Mở rộng' }}
          </button>
        </div>

        <div v-if="showSyntaxHelp" class="mt-3 grid gap-2 sm:grid-cols-2">
          <button
            v-for="item in SYNTAX_GUIDE"
            :key="item.label"
            type="button"
            class="flex items-start justify-between gap-2 rounded-xl border border-line bg-white px-3 py-2 text-left transition hover:border-brand-200 hover:bg-brand-50/50"
            @click="insertRawSnippet(item.snippet)"
          >
            <div class="min-w-0">
              <div class="text-xs font-bold text-ink">{{ item.label }}</div>
              <div class="mt-0.5 text-[11px] muted">{{ item.desc }}</div>
            </div>
            <code class="shrink-0 rounded-md bg-surface-soft px-1.5 py-0.5 font-mono text-[10px] font-bold text-brand-700 ring-1 ring-line">
              {{ item.syntax }}
            </code>
          </button>
        </div>

        <p class="mt-2.5 text-[11px] muted">
          Mẹo ảnh minh họa: Bấm <strong>+ Tải ảnh</strong> phía trên hoặc chụp màn hình rồi nhấn <kbd class="kbd-chip">Ctrl+V</kbd> ngay trong khung soạn thảo để tự tải lên và chèn cú pháp ảnh.
        </p>
      </div>
    </div>
  </div>
</template>
