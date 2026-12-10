<script setup>
/**
 * Modal chụp ảnh hóa đơn trực tiếp bằng camera thiết bị (WebRTC getUserMedia),
 * hỗ trợ chuyển camera trước/sau và nén cạnh dài tối đa 2048px. Tạm tắt bước cắt 4 góc.
 */
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

const emit = defineEmits(['capture', 'enhance', 'close', 'fallback']);

const videoEl = ref(null);
const loading = ref(true);
const error = ref('');
const facingMode = ref('environment');
const canSwitch = ref(false);
const capturedUrl = ref('');
const capturedBlob = ref(null);
let stream = null;

/** Dừng luồng video camera đang chạy để giải phóng phần cứng. */
function stopStream() {
  if (stream) {
    stream.getTracks().forEach((track) => track.stop());
    stream = null;
  }
  if (videoEl.value) {
    videoEl.value.srcObject = null;
  }
}

/** Giải phóng URL tạm của ảnh vừa chụp để tránh rò rỉ bộ nhớ. */
function clearCaptured() {
  if (capturedUrl.value) {
    URL.revokeObjectURL(capturedUrl.value);
    capturedUrl.value = '';
  }
  capturedBlob.value = null;
}

/** Xin quyền và khởi động luồng camera ưu tiên camera sau độ phân giải cao. */
async function startCamera() {
  // 1. Dừng luồng cũ, xóa ảnh chụp tạm và kiểm tra trình duyệt có hỗ trợ WebRTC/HTTPS không
  stopStream();
  clearCaptured();
  error.value = '';
  loading.value = true;

  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    loading.value = false;
    error.value = !window.isSecureContext
      ? 'Trình duyệt hiện tại không hỗ trợ mở camera trực tiếp. Hãy thử lại trên một trang HTTPS.'
      : 'Trình duyệt hiện tại không hỗ trợ mở camera trực tiếp. Hãy dùng nút mở camera thiết bị bên dưới.';
    return;
  }

  try {
    // 2. Ưu tiên mở camera độ phân giải cao theo hướng chọn; fallback cấu hình mặc định nếu thiết bị từ chối
    try {
      stream = await navigator.mediaDevices.getUserMedia({
        video: {
          facingMode: { ideal: facingMode.value },
          width: { ideal: 1920 },
          height: { ideal: 2560 },
        },
        audio: false,
      });
    } catch {
      stream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
    }

    // 3. Kiểm tra thiết bị có nhiều camera để bật nút chuyển ống kính, sau đó gắn luồng vào thẻ <video>
    const devices = await navigator.mediaDevices.enumerateDevices().catch(() => []);
    canSwitch.value = devices.filter((d) => d.kind === 'videoinput').length > 1;

    loading.value = false;
    await nextTick();
    if (videoEl.value) {
      videoEl.value.srcObject = stream;
      await videoEl.value.play().catch(() => {});
    }
  } catch (err) {
    // 4. Phân loại lỗi quyền truy cập / thiếu phần cứng / xung đột ứng dụng sang thông báo tiếng Việt
    loading.value = false;
    const name = err?.name || '';
    if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
      error.value = 'Bạn chưa cấp quyền sử dụng camera cho trình duyệt. Hãy bật quyền Camera trên thanh địa chỉ rồi thử lại.';
    } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
      error.value = 'Không tìm thấy camera trên thiết bị này.';
    } else if (name === 'NotReadableError' || name === 'TrackStartError') {
      error.value = 'Camera đang được ứng dụng khác sử dụng. Hãy đóng ứng dụng kia rồi thử lại.';
    } else {
      error.value = 'Không thể khởi động camera. Vui lòng thử lại hoặc chọn ảnh từ máy.';
    }
  }
}

/** Chuyển đổi qua lại giữa camera sau (environment) và camera trước (user). */
function switchCamera() {
  facingMode.value = facingMode.value === 'environment' ? 'user' : 'environment';
  startCamera();
}

/** Chụp khung hình hiện tại từ video, giới hạn cạnh dài 2048px và xuất Blob JPEG xem lại. */
function takePhoto() {
  const video = videoEl.value;
  if (!video || !video.videoWidth || !video.videoHeight) return;

  // 1. Tính tỷ lệ thu nhỏ giữ cạnh dài tối đa 2048px để ảnh đủ nét mà không quá nặng
  const MAX_EDGE = 2048;
  const longest = Math.max(video.videoWidth, video.videoHeight);
  const scale = longest > MAX_EDGE ? MAX_EDGE / longest : 1;

  // 2. Vẽ khung hình video hiện tại lên Canvas 2D với chế độ làm mịn chất lượng cao
  const canvas = document.createElement('canvas');
  canvas.width = Math.round(video.videoWidth * scale);
  canvas.height = Math.round(video.videoHeight * scale);
  const ctx = canvas.getContext('2d');
  if (!ctx) return;
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

  // 3. Xuất Blob JPEG để hiển thị màn hình xem lại và tạm dừng luồng camera
  canvas.toBlob((blob) => {
    if (!blob) return;
    clearCaptured();
    capturedBlob.value = blob;
    capturedUrl.value = URL.createObjectURL(blob);
    stopStream();
  }, 'image/jpeg', 0.88);
}

/** Đóng gói Blob ảnh chụp thành đối tượng File kèm dấu thời gian. */
function buildCapturedFile() {
  if (!capturedBlob.value) return null;
  const now = new Date();
  const pad = (n) => String(n).padStart(2, '0');
  const stamp = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}-${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`;
  return new File([capturedBlob.value], `bill-${stamp}.jpg`, { type: 'image/jpeg' });
}

/** Xác nhận ảnh chụp: gửi kèm sự kiện 'enhance' (mở cắt 4 góc) hoặc 'capture' (dùng ảnh thô). */
function confirmPhoto(withEnhance = false) {
  const file = buildCapturedFile();
  if (!file) return;
  emit(withEnhance ? 'enhance' : 'capture', file);
  close();
}

/** Hủy ảnh vừa chụp và bật lại camera để chụp lại. */
function retake() {
  startCamera();
}

/** Dọn tài nguyên camera/blob và đóng modal. */
function close() {
  stopStream();
  clearCaptured();
  emit('close');
}

/** Đóng modal khi người dùng nhấn phím Escape. */
function onKeydown(event) {
  if (event.key === 'Escape') close();
}

onMounted(() => {
  window.addEventListener('keydown', onKeydown);
  startCamera();
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown);
  stopStream();
  clearCaptured();
});
</script>

<template>
  <div class="fixed inset-0 z-50 flex items-center justify-center bg-brand-950/85 p-2 backdrop-blur-md sm:p-5" @click.self="close">
    <div class="flex max-h-[95vh] w-full max-w-2xl flex-col overflow-hidden rounded-3xl border border-white/10 bg-brand-950 text-white shadow-2xl">
      <div class="flex items-center justify-between border-b border-white/10 bg-brand-900 px-5 py-4">
        <div class="flex items-center gap-3">
          <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-brand-800 text-brand-400">
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>
          </div>
          <div>
            <div class="flex items-center gap-2">
              <h3 class="text-sm font-extrabold sm:text-base">Chụp ảnh hóa đơn</h3>
              <span v-if="!loading && !error" class="rounded-full bg-white/10 px-2 py-0.5 text-[10px] font-bold text-brand-400">{{ capturedUrl ? 'Xem lại' : 'Trực tiếp' }}</span>
            </div>
            <p class="text-xs text-brand-200/75">Căn thẳng mép bill trong khung để AI đọc chuẩn nhất</p>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <button v-if="canSwitch && !capturedUrl && !error" type="button" class="inline-flex items-center gap-1.5 rounded-xl border border-white/15 bg-white/10 px-3 py-1.5 text-xs font-bold text-white transition hover:bg-white/20" @click="switchCamera">
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10" /><polyline points="1 20 1 14 7 14" /><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15" /></svg>
            <span class="hidden sm:inline">Đổi camera</span>
          </button>
          <button type="button" class="flex h-8 w-8 items-center justify-center rounded-xl border border-white/15 bg-white/10 text-white transition hover:bg-white/20" aria-label="Đóng" @click="close">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
          </button>
        </div>
      </div>

      <div class="relative flex min-h-[380px] flex-1 items-center justify-center overflow-hidden bg-black">
        <div v-if="loading" class="flex flex-col items-center gap-3 p-8 text-center text-sm text-brand-100/80">
          <svg class="h-7 w-7 animate-spin text-brand-400" viewBox="0 0 24 24" fill="none">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" />
            <path class="opacity-95" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z" />
          </svg>
          <span>Đang khởi động camera…</span>
        </div>

        <div v-else-if="error" class="max-w-md space-y-4 p-6 text-center">
          <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-warm-500/20 text-warm-200">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" /></svg>
          </div>
          <p class="text-sm leading-6 text-warm-100">{{ error }}</p>
          <div class="flex flex-wrap justify-center gap-2">
            <button type="button" class="rounded-xl bg-brand-600 px-4 py-2.5 text-xs font-bold text-white transition hover:bg-brand-500" @click="emit('fallback'); close()">Mở camera thiết bị / chọn ảnh</button>
            <button type="button" class="rounded-xl border border-white/20 px-4 py-2.5 text-xs font-bold text-white transition hover:bg-white/10" @click="startCamera">Thử lại</button>
          </div>
        </div>

        <img v-else-if="capturedUrl" :src="capturedUrl" alt="Ảnh bill vừa chụp" class="max-h-[66vh] w-full object-contain" />

        <template v-else>
          <video ref="videoEl" autoplay playsinline muted class="max-h-[66vh] w-full object-contain"></video>
          <!-- Pro document alignment brackets -->
          <div class="pointer-events-none absolute inset-6 sm:inset-8">
            <span class="absolute left-0 top-0 h-8 w-8 rounded-tl-xl border-l-[3px] border-t-[3px] border-brand-400 shadow-sm"></span>
            <span class="absolute right-0 top-0 h-8 w-8 rounded-tr-xl border-r-[3px] border-t-[3px] border-brand-400 shadow-sm"></span>
            <span class="absolute bottom-0 left-0 h-8 w-8 rounded-bl-xl border-b-[3px] border-l-[3px] border-brand-400 shadow-sm"></span>
            <span class="absolute bottom-0 right-0 h-8 w-8 rounded-br-xl border-b-[3px] border-r-[3px] border-brand-400 shadow-sm"></span>
          </div>
        </template>
      </div>

      <div class="flex items-center justify-between gap-3 border-t border-white/10 bg-brand-900 px-5 py-4">
        <button type="button" class="rounded-xl border border-white/15 px-4 py-2.5 text-xs font-bold text-brand-100/85 transition hover:bg-white/10" @click="close">Hủy</button>

        <div v-if="capturedUrl" class="flex flex-wrap items-center justify-end gap-2">
          <button type="button" class="inline-flex items-center gap-1.5 rounded-xl border border-white/20 bg-white/10 px-3.5 py-2.5 text-xs font-bold text-white transition hover:bg-white/20 sm:text-sm" @click="retake">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10" /><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10" /></svg>
            <span>Chụp lại</span>
          </button>
          <button type="button" class="rounded-xl bg-gradient-to-r from-brand-500 to-brand-600 px-4 py-2.5 text-xs font-extrabold text-white shadow-md transition hover:brightness-110 sm:text-sm" @click="confirmPhoto(false)">
            Dùng ảnh này
          </button>
        </div>

        <div v-else-if="!loading && !error" class="flex flex-1 justify-center pr-12">
          <button
            type="button"
            aria-label="Chụp ảnh"
            class="group flex h-14 w-14 items-center justify-center rounded-full border-[3px] border-white/80 bg-white/15 p-1 transition hover:scale-105 active:scale-95"
            @click="takePhoto"
          >
            <span class="h-full w-full rounded-full bg-white transition group-hover:bg-brand-100"></span>
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
