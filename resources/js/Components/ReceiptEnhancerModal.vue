<script setup>
/**
 * Modal căn chỉnh 4 góc và làm phẳng ảnh hóa đơn bằng Scanic (hỗ trợ tự tìm viền, kính lúp phóng đại 2.2x và xoay 90°).
 */
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import {
  canvasToReceiptFile,
  detectReceiptCorners,
  fullImageCorners,
  loadFileToCanvas,
  rotateCanvas90,
  warpReceiptCanvas,
} from '../lib/receiptImageProcessor';

const props = defineProps({
  file: { type: Object, required: true },
});

const emit = defineEmits(['apply', 'close']);

const busy = ref(true);
const busyMessage = ref('Đang nhận diện viền hóa đơn…');
const error = ref('');
const autoDetected = ref(false);
const ready = ref(false);

const editorHost = ref(null);
let sourceCanvas = null;
let currentCorners = null;
let editorInstance = null;

/** Hủy instance trình kéo 4 góc của Scanic để dọn DOM và sự kiện. */
function destroyEditor() {
  if (editorInstance) {
    try {
      editorInstance.destroy();
    } catch {
      // Ignore cleanup errors
    }
    editorInstance = null;
  }
}

/** Khởi tạo trình kéo chỉnh 4 góc Scanic kèm kính lúp phóng đại bên trong khung hiển thị. */
async function mountCornerEditor() {
  // 1. Dọn instance cũ (nếu có) và chờ Vue hoàn tất render thẻ khung chứa
  destroyEditor();
  await nextTick();
  if (!editorHost.value || !sourceCanvas) return;

  // 2. Tải động Scanic và gắn trình kéo 4 góc kèm kính lúp phóng đại 2.2x + phím mũi tên
  const { createCornerEditor } = await import('scanic');
  editorInstance = createCornerEditor({
    container: editorHost.value,
    image: sourceCanvas,
    corners: currentCorners,
    magnifier: {
      enabled: true,
      size: 112,
      zoom: 2.2,
      borderColor: '#3ec9a7',
      borderWidth: 2.5,
      crosshairColor: '#3ec9a7',
    },
    toolbar: { enabled: false },
    nudges: { enabled: false },
    keyboard: true,
    handleHitArea: 46,
    theme: {
      accent: '#3ec9a7',
      mask: 'rgba(9, 30, 26, 0.58)',
      edgeColor: '#3ec9a7',
      edgeWidth: 2.5,
      handleSize: 22,
      handleColor: '#ffffff',
      handleRingColor: '#0f6e5d',
    },
    onChange: (corners) => {
      currentCorners = corners;
    },
  });
}

/** Nạp tệp ảnh gốc lên Canvas, chạy tự nhận diện 4 góc rồi gắn trình chỉnh sửa. */
async function initializeSource() {
  busy.value = true;
  busyMessage.value = 'Đang nhận diện viền hóa đơn…';
  error.value = '';

  try {
    // 1. Nạp ảnh gốc lên Canvas 2D (giới hạn cạnh dài 2400px)
    sourceCanvas = await loadFileToCanvas(props.file, 2400);

    // 2. Chạy Scanic tự nhận diện 4 góc viền hóa đơn
    const detection = await detectReceiptCorners(sourceCanvas);
    autoDetected.value = detection.detected;
    currentCorners = detection.corners;

    // 3. Đánh dấu sẵn sàng và dựng trình kéo chỉnh 4 góc trên giao diện
    ready.value = true;
    busy.value = false;
    await mountCornerEditor();
  } catch (err) {
    busy.value = false;
    error.value = err?.message || 'Không thể mở ảnh hóa đơn để chỉnh góc.';
  }
}

/** Chạy lại thuật toán tự nhận diện 4 góc của Scanic trên ảnh hiện tại. */
async function redetect() {
  if (!sourceCanvas || busy.value) return;
  busy.value = true;
  busyMessage.value = 'Đang tự tìm lại 4 góc hóa đơn…';
  error.value = '';
  try {
    const detection = await detectReceiptCorners(sourceCanvas);
    autoDetected.value = detection.detected;
    currentCorners = detection.corners;
    if (editorInstance) {
      editorInstance.setCorners(currentCorners);
    }
  } finally {
    busy.value = false;
  }
}

/** Mở rộng khung chọn 4 góc ra trọn toàn bộ bức ảnh. */
function selectFullImage() {
  if (!sourceCanvas || busy.value) return;
  currentCorners = fullImageCorners(sourceCanvas.width, sourceCanvas.height);
  autoDetected.value = false;
  if (editorInstance) {
    editorInstance.setCorners(currentCorners);
  }
}

/** Xoay ảnh nguồn 90° theo chiều kim đồng hồ, nhận diện lại viền và dựng lại trình kéo góc. */
async function rotateSource() {
  if (!sourceCanvas || busy.value) return;
  busy.value = true;
  busyMessage.value = 'Đang xoay ảnh & nhận diện lại viền…';
  error.value = '';
  try {
    // 1. Hủy trình kéo hiện tại và xoay ảnh nguồn 90° theo chiều kim đồng hồ
    destroyEditor();
    sourceCanvas = rotateCanvas90(sourceCanvas);

    // 2. Chạy lại nhận diện 4 góc trên ảnh đã xoay và gắn lại trình kéo chỉnh góc
    const detection = await detectReceiptCorners(sourceCanvas);
    autoDetected.value = detection.detected;
    currentCorners = detection.corners;
    busy.value = false;
    await mountCornerEditor();
  } catch (err) {
    busy.value = false;
    error.value = err?.message || 'Không xoay được ảnh.';
  }
}

/** Cắt và làm phẳng phối cảnh theo 4 góc người dùng đã căn, xuất tệp JPEG và trả về trang Quét. */
async function applyFlatten() {
  if (!sourceCanvas || busy.value) return;

  // 1. Lấy tọa độ 4 góc mới nhất từ trình kéo chỉnh trước khi xử lý
  if (editorInstance) {
    currentCorners = editorInstance.getCorners();
  }
  busy.value = true;
  busyMessage.value = 'Đang cắt & làm phẳng hóa đơn…';
  error.value = '';

  try {
    // 2. Cắt làm phẳng phối cảnh bằng Scanic (giới hạn cạnh dài 2048px) và đóng gói tệp JPEG
    const flattened = await warpReceiptCanvas(sourceCanvas, currentCorners, 2048);
    const outFile = await canvasToReceiptFile(flattened, props.file?.name || 'bill.jpg', 0.9);

    // 3. Dọn trình chỉnh sửa và trả tệp ảnh đã làm phẳng về trang Quét
    destroyEditor();
    emit('apply', { file: outFile });
  } catch (err) {
    busy.value = false;
    error.value = err?.message || 'Không thể cắt và làm phẳng hóa đơn. Hãy thử điều chỉnh lại 4 góc.';
  }
}

/** Hủy trình kéo góc và đóng modal nếu không đang xử lý. */
function handleClose() {
  if (busy.value) return;
  destroyEditor();
  emit('close');
}

/** Đóng modal khi nhấn phím Escape. */
function onKeydown(event) {
  if (event.key === 'Escape' && !busy.value) {
    handleClose();
  }
}

onMounted(() => {
  window.addEventListener('keydown', onKeydown);
  initializeSource();
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown);
  destroyEditor();
});
</script>

<template>
  <div class="fixed inset-0 z-50 flex items-center justify-center bg-brand-950/85 p-2 backdrop-blur-md sm:p-4" @click.self="handleClose">
    <div class="flex max-h-[96vh] w-full max-w-3xl flex-col overflow-hidden rounded-3xl border border-white/10 bg-brand-950 text-white shadow-2xl">
      <!-- Header -->
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-white/10 bg-brand-900 px-5 py-3.5">
        <div class="flex items-center gap-3">
          <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-800 text-brand-400">
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M4 7V5a1 1 0 0 1 1-1h2" /><path d="M20 7V5a1 1 0 0 0-1-1h-2" />
              <path d="M4 17v2a1 1 0 0 0 1 1h2" /><path d="M20 17v2a1 1 0 0 1-1 1h-2" />
              <rect x="7" y="7" width="10" height="10" rx="1" />
            </svg>
          </div>
          <div>
            <h3 class="text-sm font-extrabold sm:text-base">Căn 4 góc &amp; làm phẳng hóa đơn</h3>
            <p class="text-xs text-brand-200/75">Kéo 4 chấm tròn ôm sát 4 mép tờ bill (có kính lúp phóng đại khi kéo)</p>
          </div>
        </div>
        <button
          type="button"
          class="flex h-8 w-8 items-center justify-center rounded-xl border border-white/15 bg-white/10 text-white transition hover:bg-white/20 disabled:opacity-40"
          aria-label="Đóng"
          :disabled="busy"
          @click="handleClose"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
        </button>
      </div>

      <!-- Error Banner -->
      <div v-if="error" class="border-b border-danger-500/30 bg-danger-500/15 px-5 py-2.5 text-xs font-semibold text-danger-200">
        {{ error }}
      </div>

      <!-- 4-Corner Perspective Studio -->
      <div class="relative flex-1 bg-brand-950">
        <div v-if="busy" class="absolute inset-0 z-30 flex flex-col items-center justify-center gap-3 bg-brand-950/80 backdrop-blur-[2px]">
          <svg class="h-7 w-7 animate-spin text-brand-400" viewBox="0 0 24 24" fill="none">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" />
            <path class="opacity-95" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z" />
          </svg>
          <span class="text-xs font-semibold text-brand-100">{{ busyMessage }}</span>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-white/10 bg-brand-900/90 px-4 py-2 text-xs">
          <span
            class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-bold"
            :class="autoDetected ? 'bg-brand-800 text-brand-400' : 'bg-warm-500/20 text-warm-200'"
          >
            <span class="h-1.5 w-1.5 rounded-full" :class="autoDetected ? 'bg-brand-400' : 'bg-warm-500'"></span>
            {{ autoDetected ? 'Đã tự nhận diện viền bill' : 'Kéo 4 góc để căn mép bill' }}
          </span>
          <div class="flex flex-wrap items-center gap-1.5">
            <button type="button" class="rounded-lg border border-white/15 bg-white/8 px-2.5 py-1 text-[11px] font-semibold text-white transition hover:bg-white/15" :disabled="busy" @click="rotateSource">
              ↻ Xoay 90°
            </button>
            <button type="button" class="rounded-lg border border-white/15 bg-white/8 px-2.5 py-1 text-[11px] font-semibold text-white transition hover:bg-white/15" :disabled="busy" @click="redetect">
              ⌖ Tự tìm viền
            </button>
            <button type="button" class="rounded-lg border border-white/15 bg-white/8 px-2.5 py-1 text-[11px] font-semibold text-white transition hover:bg-white/15" :disabled="busy" @click="selectFullImage">
              ⤢ Toàn ảnh
            </button>
          </div>
        </div>

        <div ref="editorHost" class="relative h-[60vh] min-h-[360px] max-h-[640px] w-full overflow-hidden bg-brand-950"></div>
      </div>

      <!-- Footer -->
      <div class="flex flex-wrap items-center justify-between gap-2.5 border-t border-white/10 bg-brand-900 px-5 py-3.5">
        <button
          type="button"
          class="rounded-xl border border-white/15 px-4 py-2.5 text-xs font-bold text-brand-100/85 transition hover:bg-white/10"
          :disabled="busy"
          @click="handleClose"
        >
          Hủy
        </button>

        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-brand-500 to-brand-600 px-5 py-2.5 text-sm font-extrabold text-white shadow-lg transition hover:brightness-110 disabled:opacity-40"
          :disabled="busy || !ready"
          @click="applyFlatten"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12" /></svg>
          <span>Cắt &amp; làm phẳng</span>
        </button>
      </div>
    </div>
  </div>
</template>
