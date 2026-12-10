<script setup>
/**
 * Trang Quét hóa đơn mới: hỗ trợ chụp trực tiếp bằng camera, tải file / kéo thả / dán Ctrl+V,
 * tự gắn công ty của user và gửi ảnh lên AI phân tích. Tạm tắt căn 4 góc & làm phẳng bằng Scanic.
 */
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';

const CameraCaptureModal = defineAsyncComponent(() => import('../../Components/CameraCaptureModal.vue'));
// Tạm tắt căn 4 góc & làm phẳng; giữ mã để bật lại khi cần.
// const ReceiptEnhancerModal = defineAsyncComponent(() => import('../../Components/ReceiptEnhancerModal.vue'));

// === 1. Quyền công ty & cấu hình khởi tạo từ localStorage ===
const props = defineProps({
  companies: Array,
  restaurants: Array,
  vision: Object,
  hasPending: Boolean,
  pendingScans: { type: Array, default: () => [] },
  maxPendingScans: { type: Number, default: 5 },
});
const page = usePage();
const authUser = computed(() => page.props.auth?.user || null);
const canSelectAllCompanies = computed(() => Boolean(authUser.value?.has_global_access));
const userCompanyId = computed(() => authUser.value?.company_id ?? null);
const userRestaurantId = computed(() => authUser.value?.restaurant_id ?? null);
const hasFixedCompany = computed(() => !canSelectAllCompanies.value && Boolean(userCompanyId.value));
const fixedCompanyName = computed(
  () => authUser.value?.company_name || props.companies.find((c) => String(c.id) === String(userCompanyId.value))?.name || '',
);
const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const ALLOWED_EXT = /\.(jpe?g|png|webp)$/i;

const storageKey = computed(() => `receipt_hub_scan_prefs_v2_u${authUser.value?.id || 'guest'}`);

/** Đọc thiết lập quét khởi tạo: ưu tiên tuyệt đối công ty và chi nhánh đã gắn của nhân viên đang đăng nhập. */
function loadInitialPrefs() {
  // 1. Đọc lựa chọn gần nhất của đúng tài khoản hiện tại từ localStorage
  let saved = {};
  try {
    saved = JSON.parse(localStorage.getItem(storageKey.value) || '{}') || {};
  } catch {
    saved = {};
  }

  // 2. Xác định công ty mặc định: cố định theo tài khoản hoặc khôi phục từ lần quét trước
  let companyId = hasFixedCompany.value
    ? userCompanyId.value
    : (props.companies.some((c) => String(c.id) === String(saved.company_id))
      ? saved.company_id
      : (props.companies.length === 1 ? props.companies[0].id : ''));

  // 3. Tự động chọn sẵn chi nhánh của nhân viên đang đăng nhập (ưu tiên cao nhất);
  //    nếu tài khoản chưa gắn chi nhánh thì lấy từ lần quét trước hoặc chi nhánh duy nhất của công ty
  const matchingBranches = props.restaurants.filter((r) => String(r.company_id) === String(companyId));
  let restaurantId = '';
  if (userRestaurantId.value && matchingBranches.some((r) => String(r.id) === String(userRestaurantId.value))) {
    restaurantId = userRestaurantId.value;
  } else if (matchingBranches.some((r) => String(r.id) === String(saved.restaurant_id))) {
    restaurantId = saved.restaurant_id;
  } else if (matchingBranches.length === 1) {
    restaurantId = matchingBranches[0].id;
  }

  // 4. Trả về bộ thiết lập khởi tạo hợp lệ cho form quét
  return {
    company_id: companyId,
    restaurant_id: restaurantId,
    type: saved.type === 'sell' ? 'sell' : 'buy',
    language: ['de', 'vi', ''].includes(saved.language) ? saved.language : 'de',
    autoEnhance: saved.autoEnhance !== false,
  };
}

// === 2. Trạng thái form, xem trước ảnh & lưu thiết lập tự động ===
const initial = loadInitialPrefs();
const form = useForm({
  company_id: initial.company_id,
  restaurant_id: initial.restaurant_id,
  type: initial.type,
  language: initial.language,
  image: null,
});

const fileInput = ref(null);
const cameraInput = ref(null);
const preview = ref('');
const imageMeta = ref({ size: '', dims: '' });
const isDragging = ref(false);
const showCamera = ref(false);
const showEnhancer = ref(false);
const autoEnhance = ref(initial.autoEnhance);
const originalImage = ref(null);
const enhancedMeta = ref(null);
const clientError = ref('');

const maxFileMb = computed(() => Number(props.vision?.maxFileMb || 15));
const branches = computed(() => props.restaurants.filter((r) => String(r.company_id) === String(form.company_id)));
const selectedBranch = computed(() => branches.value.find((r) => String(r.id) === String(form.restaurant_id)) || null);
const isUserDefaultBranch = computed(() => Boolean(userRestaurantId.value && String(form.restaurant_id) === String(userRestaurantId.value)));
const canSubmit = computed(() => Boolean(form.restaurant_id && form.image && props.vision?.configured && !form.processing));
const errorMessages = computed(() => {
  const list = [];
  if (clientError.value) list.push(clientError.value);
  for (const msg of Object.values(form.errors)) {
    if (msg && !list.includes(msg)) list.push(msg);
  }
  return list;
});

watch(
  () => [form.company_id, form.restaurant_id, form.type, form.language, autoEnhance.value],
  ([company_id, restaurant_id, type, language, autoEnhanceVal]) => {
    try {
      localStorage.setItem(storageKey.value, JSON.stringify({ company_id, restaurant_id, type, language, autoEnhance: autoEnhanceVal }));
    } catch {
      // Ignore storage quota errors
    }
  },
);

// === 3. Xử lý chọn ảnh, xem trước, kéo thả, dán Ctrl+V, camera & cắt 4 góc ===

/** Tự chọn chi nhánh nếu công ty mới chọn chỉ có đúng 1 chi nhánh. */
function onCompanyChange() {
  const nextBranches = branches.value;
  form.restaurant_id = nextBranches.length === 1 ? nextBranches[0].id : '';
}

/** Quy đổi dung lượng byte sang chuỗi KB / MB dễ đọc. */
function formatBytes(bytes) {
  if (!bytes) return '';
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

/** Xóa toàn bộ thông báo lỗi phía client và server trên form. */
function clearErrors() {
  clientError.value = '';
  form.clearErrors();
}

/** Cập nhật tệp ảnh đang hiển thị xem trước, đọc kích thước ảnh và tùy chọn lưu bản gốc để chỉnh sửa lại. */
function setActiveImage(file, { asOriginal = false, enhanced = null } = {}) {
  // 1. Gắn tệp ảnh vào form và lưu lại bản gốc nếu đây là ảnh mới tải/chụp
  form.image = file;
  if (asOriginal) {
    originalImage.value = file;
  }
  enhancedMeta.value = enhanced;

  // 2. Giải phóng URL xem trước cũ và tạo ObjectURL mới cho khung hiển thị
  if (preview.value) URL.revokeObjectURL(preview.value);
  const url = URL.createObjectURL(file);
  preview.value = url;
  imageMeta.value = { size: formatBytes(file.size), dims: '' };

  // 3. Đọc kích thước thực (rộng × cao) của ảnh và xử lý khi tệp ảnh bị lỗi
  const probe = new Image();
  probe.onload = () => {
    if (preview.value === url) {
      imageMeta.value = { ...imageMeta.value, dims: `${probe.naturalWidth} × ${probe.naturalHeight}` };
    }
  };
  probe.onerror = () => {
    if (preview.value === url) {
      clearImage();
      clientError.value = 'Không đọc được tệp ảnh này (ảnh có thể bị hỏng). Vui lòng chọn hoặc chụp lại ảnh khác.';
    }
  };
  probe.src = url;
}

/** Kiểm tra định dạng/dung lượng tệp ảnh tải lên, hiển thị xem trước và tự mở modal cắt 4 góc nếu đang bật. */
function pick(file, options = {}) {
  if (!file) return;

  // 1. Reset giá trị input file và xóa các thông báo lỗi trước đó
  if (fileInput.value) fileInput.value.value = '';
  if (cameraInput.value) cameraInput.value.value = '';
  clearErrors();

  // 2. Kiểm tra định dạng tệp có thuộc danh sách ảnh hỗ trợ (JPG, PNG, WebP)
  const typeOk = file.type ? ALLOWED_TYPES.includes(file.type.toLowerCase()) : ALLOWED_EXT.test(file.name || '');
  if (!typeOk) {
    clientError.value = `Định dạng tệp "${file.name || 'không rõ'}" không được hỗ trợ. Vui lòng chọn ảnh JPG, PNG hoặc WebP.`;
    return;
  }

  // 3. Kiểm tra tệp không bị rỗng và dung lượng không vượt giới hạn cấu hình
  if (!file.size) {
    clientError.value = 'Tệp ảnh bị rỗng. Vui lòng chọn hoặc chụp lại ảnh hóa đơn khác.';
    return;
  }

  const limitBytes = maxFileMb.value * 1024 * 1024;
  if (file.size > limitBytes) {
    clientError.value = `Ảnh có dung lượng ${formatBytes(file.size)}, vượt quá giới hạn tối đa ${maxFileMb.value} MB. Vui lòng nén ảnh hoặc chụp lại.`;
    return;
  }

  // 4. Hiển thị và dùng trực tiếp ảnh gốc; tạm bỏ bước căn góc/làm phẳng.
  setActiveImage(file, { asOriginal: true, enhanced: null });

  // const shouldOpenEnhancer = options.openEnhancer ?? autoEnhance.value;
  // if (shouldOpenEnhancer) {
  //   showEnhancer.value = true;
  // }
}

/** Mở modal căn 4 góc & làm phẳng từ bản ảnh gốc. */
function openEnhancer() {
  if (!originalImage.value && !form.image) return;
  showEnhancer.value = true;
}

/** Nhận ảnh đã làm phẳng từ modal và thay làm ảnh chuẩn bị quét. */
function onEnhancedApply({ file }) {
  showEnhancer.value = false;
  clearErrors();
  setActiveImage(file, { asOriginal: false, enhanced: { label: 'Đã làm phẳng' } });
}

/** Khôi phục lại ảnh gốc chưa qua cắt/làm phẳng. */
function restoreOriginal() {
  if (!originalImage.value) return;
  clearErrors();
  setActiveImage(originalImage.value, { asOriginal: false, enhanced: null });
}

/** Xóa ảnh đang chọn và giải phóng URL xem trước tạm. */
function clearImage() {
  form.image = null;
  originalImage.value = null;
  enhancedMeta.value = null;
  showEnhancer.value = false;
  imageMeta.value = { size: '', dims: '' };
  if (preview.value) {
    URL.revokeObjectURL(preview.value);
    preview.value = '';
  }
}

/** Kích hoạt trạng thái vùng kéo thả khi kéo tệp vào khung ảnh. */
function onDragOver(event) {
  event.preventDefault();
  isDragging.value = true;
}

/** Tắt trạng thái kéo thả khi con trỏ rời khỏi khung ảnh. */
function onDragLeave() {
  isDragging.value = false;
}

/** Nhận tệp ảnh khi người dùng thả vào vùng tải ảnh. */
function onDrop(event) {
  event.preventDefault();
  isDragging.value = false;
  pick(event.dataTransfer?.files?.[0]);
}

/** Hỗ trợ dán nhanh ảnh hóa đơn từ clipboard bằng tổ hợp Ctrl+V. */
function onPaste(event) {
  if (showCamera.value || showEnhancer.value || form.processing) return;
  const items = event.clipboardData?.items;
  if (!items) return;
  for (const item of items) {
    if (item.type.startsWith('image/')) {
      const file = item.getAsFile();
      if (file) {
        pick(file);
        break;
      }
    }
  }
}

/** Mở modal camera trực tiếp (hoặc chuyển sang camera gốc của điện thoại nếu trình duyệt không hỗ trợ WebRTC). */
function openCamera() {
  const isTouchDevice = typeof window !== 'undefined' && ('ontouchstart' in window || navigator.maxTouchPoints > 0);
  if ((!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) && isTouchDevice) {
    cameraInput.value?.click();
    return;
  }
  showCamera.value = true;
}

// === 4. Gửi ảnh hóa đơn lên AI phân tích & vòng đời component ===

/** Kiểm tra đủ công ty/chi nhánh/ảnh và gửi yêu cầu POST `/receipts/scan` để AI phân tích hóa đơn. */
function submit() {
  // 1. Kiểm tra đủ công ty, chi nhánh và ảnh hóa đơn ngay phía trình duyệt
  clientError.value = '';
  if (!form.company_id) {
    clientError.value = 'Vui lòng chọn công ty trước khi quét hóa đơn.';
    return;
  }
  if (!form.restaurant_id) {
    clientError.value = 'Vui lòng chọn chi nhánh / nhà hàng trước khi quét hóa đơn.';
    return;
  }
  if (!form.image) {
    clientError.value = 'Vui lòng chụp hoặc tải lên ảnh hóa đơn.';
    return;
  }

  // 2. Chặn gửi trùng hoặc khi chưa cấu hình AI, sau đó tải multipart form lên máy chủ
  if (!props.vision?.configured || form.processing) return;
  form.post('/receipts/scan', { forceFormData: true, preserveState: 'errors', preserveScroll: true });
}

/** Hỗ trợ phím tắt Ctrl+Enter để bắt đầu quét ngay khi đã chọn đủ chi nhánh và ảnh. */
function onKeydown(event) {
  if ((event.ctrlKey || event.metaKey) && event.key === 'Enter' && canSubmit.value && !showCamera.value) {
    event.preventDefault();
    submit();
  }
}

onMounted(() => {
  window.addEventListener('paste', onPaste);
  window.addEventListener('keydown', onKeydown);
});
onBeforeUnmount(() => {
  window.removeEventListener('paste', onPaste);
  window.removeEventListener('keydown', onKeydown);
  if (preview.value) URL.revokeObjectURL(preview.value);
});
</script>

<template>
  <Head title="Quét bill mới" />
  <AppLayout title="Quét hóa đơn" subtitle="Chụp ảnh hoặc tải bill lên để AI tự động bóc tách mặt hàng, thuế và nhà cung cấp.">
    <template #actions>
      <Link
        v-if="hasPending"
        :href="pendingScans[0]?.scan_id ? `/receipts/review?scan=${encodeURIComponent(pendingScans[0].scan_id)}` : '/receipts/review'"
        class="btn-soft"
      >
        <span>{{ pendingScans.length > 1 ? `Tiếp tục đối soát (${pendingScans.length} bill)` : 'Tiếp tục bill đang đối soát' }}</span>
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12" /><polyline points="12 5 19 12 12 19" /></svg>
      </Link>
    </template>

    <!-- Chỉ báo tiến trình: gọn 1 dòng trên mobile, đủ 3 bước trên màn hình rộng -->
    <div class="mb-4 flex items-center justify-between gap-2 rounded-2xl border border-line bg-white px-3.5 py-2.5 sm:hidden">
      <div class="flex min-w-0 items-center gap-2">
        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-600 text-xs font-extrabold text-white">1</span>
        <span class="truncate text-xs font-extrabold text-brand-700">Bước 1/3 · Chụp hoặc tải ảnh</span>
      </div>
      <span v-if="selectedBranch" class="max-w-[130px] truncate rounded-md bg-brand-50 px-2 py-0.5 text-[11px] font-bold text-brand-700">
        {{ selectedBranch.name }}
      </span>
    </div>
    <div class="mb-6 hidden grid-cols-3 gap-3 rounded-2xl border border-line bg-white p-2.5 sm:grid">
      <div class="flex items-center gap-2.5 rounded-xl bg-brand-50 px-3 py-2">
        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-600 text-xs font-extrabold text-white">1</span>
        <div class="min-w-0">
          <div class="truncate text-sm font-extrabold text-brand-700">Chụp / Tải ảnh bill</div>
          <div class="hidden truncate text-[11px] text-brand-600/80 md:block">Chọn ảnh và chi nhánh phát sinh</div>
        </div>
      </div>
      <div class="flex items-center gap-2.5 rounded-xl px-3 py-2 transition-colors" :class="form.processing ? 'bg-brand-50' : 'bg-transparent'">
        <span
          class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-extrabold"
          :class="form.processing ? 'bg-brand-600 text-white animate-pulse' : 'bg-surface-soft text-muted'"
        >2</span>
        <div class="min-w-0">
          <div class="truncate text-sm font-bold" :class="form.processing ? 'text-brand-700' : 'text-ink-2'">AI phân tích</div>
          <div class="hidden truncate text-[11px] muted md:block">Đọc chữ, thuế, NCC &amp; sản phẩm</div>
        </div>
      </div>
      <div class="flex items-center gap-2.5 rounded-xl px-3 py-2">
        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-surface-soft text-xs font-extrabold text-muted">3</span>
        <div class="min-w-0">
          <div class="truncate text-sm font-bold text-ink-2">Đối soát &amp; Lưu</div>
          <div class="hidden truncate text-[11px] muted md:block">Kiểm tra chéo và xác nhận lưu</div>
        </div>
      </div>
    </div>

    <!-- Error alert -->
    <div v-if="errorMessages.length" role="alert" class="mb-5 flex items-start justify-between gap-3 rounded-2xl border border-danger-200 bg-danger-50 px-4 py-3.5 text-sm text-danger-700 shadow-xs">
      <div class="flex items-start gap-3">
        <svg class="mt-0.5 h-5 w-5 shrink-0 text-danger-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" /></svg>
        <div>
          <p class="font-bold">Không thể quét hóa đơn</p>
          <p v-if="errorMessages.length === 1" class="mt-0.5">{{ errorMessages[0] }}</p>
          <ul v-else class="mt-1 list-disc space-y-0.5 pl-4">
            <li v-for="(msg, idx) in errorMessages" :key="idx">{{ msg }}</li>
          </ul>
          <p class="mt-1.5 text-xs text-danger-700/80">Mẹo: Sử dụng ảnh JPG, PNG hoặc WebP chụp thẳng, đủ sáng và dưới {{ maxFileMb }} MB.</p>
        </div>
      </div>
      <button type="button" class="rounded-lg p-1 text-danger-700/70 transition hover:bg-danger-200/40 hover:text-danger-700" aria-label="Đóng thông báo lỗi" @click="clearErrors">✕</button>
    </div>

    <!-- Main 2-column Scanner Studio -->
    <form class="grid gap-6 xl:grid-cols-12" @submit.prevent="submit">
      <!-- Primary: Capture & Preview Studio -->
      <section class="panel flex flex-col overflow-hidden xl:col-span-7">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-4">
          <div class="flex items-center gap-2.5">
            <div class="flex h-8 w-8 items-center justify-center rounded-xl bg-brand-100 text-brand-700">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M4 7V5a1 1 0 0 1 1-1h2" /><path d="M20 7V5a1 1 0 0 0-1-1h-2" />
                <path d="M4 17v2a1 1 0 0 0 1 1h2" /><path d="M20 17v2a1 1 0 0 1-1 1h-2" />
                <rect x="7" y="7" width="10" height="10" rx="1.5" />
              </svg>
            </div>
            <div>
              <h2 class="section-title">Ảnh hóa đơn gốc</h2>
              <p class="text-xs muted">Chụp trực tiếp bằng camera, tải ảnh hoặc dán bằng <kbd class="kbd-chip">Ctrl+V</kbd></p>
            </div>
          </div>
          <div class="items-center gap-2" :class="preview ? 'flex' : 'hidden sm:flex'">
            <button type="button" class="btn-soft !min-h-0 !px-3 !py-1.5 text-xs" :disabled="form.processing" @click="openCamera">
              <svg class="h-3.5 w-3.5 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>
              <span>Chụp ảnh</span>
            </button>
            <button type="button" class="btn-soft !min-h-0 !px-3 !py-1.5 text-xs" :disabled="form.processing" @click="fileInput?.click()">
              <svg class="h-3.5 w-3.5 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" /><polyline points="17 8 12 3 7 8" /><line x1="12" y1="3" x2="12" y2="15" /></svg>
              <span>Chọn file</span>
            </button>
          </div>
        </div>

        <div class="flex-1 p-3.5 sm:p-5">
          <!-- Preview State -->
          <div v-if="preview" class="relative overflow-hidden rounded-2xl border border-brand-800 bg-brand-950">
            <div class="relative flex min-h-[240px] max-h-[380px] items-center justify-center overflow-hidden p-3 sm:min-h-[380px] sm:max-h-[520px] sm:p-6">
              <img :src="preview" alt="Ảnh hóa đơn đã chọn" class="max-h-[340px] max-w-full rounded-xl bg-white object-contain shadow-2xl sm:max-h-[460px]" />

              <!-- Live AI Scan Beam Overlay -->
              <div v-if="form.processing" class="absolute inset-0 flex flex-col items-center justify-center bg-brand-950/65 backdrop-blur-[1.5px]">
                <div class="animate-scan-beam pointer-events-none absolute inset-x-8 h-1 rounded-full bg-gradient-to-r from-transparent via-brand-400 to-transparent shadow-[0_0_24px_6px_rgba(62,201,167,0.55)]"></div>
                <div class="relative z-10 flex items-center gap-3 rounded-2xl border border-white/15 bg-brand-900/95 px-5 py-3.5 text-white shadow-2xl">
                  <svg class="h-5 w-5 animate-spin text-brand-400" viewBox="0 0 24 24" fill="none">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" />
                    <path class="opacity-95" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z" />
                  </svg>
                  <div>
                    <div class="text-sm font-bold">Đang quét &amp; bóc tách hóa đơn…</div>
                    <div class="text-xs text-brand-100/75">Đọc văn bản, nhận diện sản phẩm và đối soát tổng tiền</div>
                  </div>
                </div>
              </div>
            </div>

            <!-- File meta & quick toolbar -->
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-white/10 bg-brand-900 px-4 py-3 text-xs text-brand-100/80">
              <div class="flex min-w-0 flex-wrap items-center gap-2">
                <span class="flex h-2 w-2 shrink-0 rounded-full bg-brand-400"></span>
                <span class="max-w-[180px] truncate font-semibold text-white">{{ form.image?.name }}</span>
                <span v-if="enhancedMeta" class="shrink-0 rounded-md bg-brand-800 px-2 py-0.5 text-[11px] font-bold text-brand-400">
                  ✓ {{ enhancedMeta.label }}
                </span>
                <span v-if="imageMeta.size" class="shrink-0 rounded-md bg-white/10 px-2 py-0.5 font-mono text-[11px]">{{ imageMeta.size }}</span>
                <span v-if="imageMeta.dims" class="hidden shrink-0 rounded-md bg-white/10 px-2 py-0.5 font-mono text-[11px] sm:inline">{{ imageMeta.dims }}</span>
              </div>
              <div class="flex flex-wrap items-center gap-1.5">
                <button type="button" class="rounded-lg border border-white/15 bg-white/8 px-2.5 py-1.5 font-semibold text-white transition hover:bg-white/15" :disabled="form.processing" @click="openCamera">Chụp lại</button>
                <button type="button" class="rounded-lg border border-white/15 bg-white/8 px-2.5 py-1.5 font-semibold text-white transition hover:bg-white/15" :disabled="form.processing" @click="fileInput?.click()">Đổi ảnh</button>
                <button type="button" class="rounded-lg border border-danger-500/40 bg-danger-500/20 px-2.5 py-1.5 font-semibold text-danger-200 transition hover:bg-danger-500/30" :disabled="form.processing" @click="clearImage">Xóa</button>
              </div>
            </div>
          </div>

          <!-- Empty Capture Studio State -->
          <div
            v-else
            class="group relative flex min-h-[245px] cursor-pointer flex-col items-center justify-center overflow-hidden rounded-2xl border-2 border-dashed p-5 text-center transition-all sm:min-h-[400px] sm:p-10"
            :class="isDragging
              ? 'border-brand-600 bg-brand-100/70 scale-[0.995]'
              : 'border-line-strong bg-gradient-to-b from-surface-soft to-brand-50/70 hover:border-brand-400 hover:bg-brand-50'"
            @click="fileInput?.click()"
            @dragover="onDragOver"
            @dragleave="onDragLeave"
            @drop="onDrop"
          >
            <!-- Subtle viewfinder corners -->
            <span class="pointer-events-none absolute left-3.5 top-3.5 h-4 w-4 rounded-tl-md border-l-2 border-t-2 border-brand-200 sm:left-4 sm:top-4 sm:h-5 sm:w-5"></span>
            <span class="pointer-events-none absolute right-3.5 top-3.5 h-4 w-4 rounded-tr-md border-r-2 border-t-2 border-brand-200 sm:right-4 sm:top-4 sm:h-5 sm:w-5"></span>
            <span class="pointer-events-none absolute bottom-3.5 left-3.5 h-4 w-4 rounded-bl-md border-b-2 border-l-2 border-brand-200 sm:bottom-4 sm:left-4 sm:h-5 sm:w-5"></span>
            <span class="pointer-events-none absolute bottom-3.5 right-3.5 h-4 w-4 rounded-br-md border-b-2 border-r-2 border-brand-200 sm:bottom-4 sm:right-4 sm:h-5 sm:w-5"></span>

            <div class="mb-3.5 flex h-13 w-13 items-center justify-center rounded-2xl bg-white text-brand-600 shadow-md shadow-brand-900/10 ring-1 ring-line transition-transform duration-200 group-hover:-translate-y-0.5 sm:mb-5 sm:h-16 sm:w-16">
              <svg class="h-7 w-7 sm:h-8 sm:w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2z" />
                <path d="M9 7h6" /><path d="M9 11h6" /><path d="M9 15h3" />
              </svg>
            </div>

            <h3 class="text-base font-extrabold tracking-tight text-ink sm:text-lg">Chụp ảnh hoặc tải hóa đơn</h3>
            <p class="mt-1 max-w-md text-xs leading-5 muted sm:mt-1.5 sm:text-sm">Hỗ trợ bill siêu thị Đức (<em>Kassenbon</em>) và hóa đơn tiếng Việt. Tự động nhận diện mặt hàng, thuế và nhà cung cấp.</p>

            <div class="mt-5 grid w-full max-w-sm grid-cols-2 gap-2.5 sm:mt-6" @click.stop>
              <button type="button" class="btn-primary min-h-[46px] px-3 text-xs sm:text-sm" @click="openCamera">
                <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>
                <span>Chụp ảnh</span>
              </button>
              <button type="button" class="btn-soft min-h-[46px] px-3 text-xs sm:text-sm" @click="fileInput?.click()">
                <svg class="h-4 w-4 shrink-0 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" /><polyline points="17 8 12 3 7 8" /><line x1="12" y1="3" x2="12" y2="15" /></svg>
                <span>Chọn từ máy</span>
              </button>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-center gap-2 text-[11px] font-semibold muted sm:mt-6">
              <span class="rounded-full bg-white/90 px-2.5 py-1 ring-1 ring-line">JPG · PNG · WebP</span>
              <span class="rounded-full bg-white/90 px-2.5 py-1 ring-1 ring-line">Tối đa {{ vision.maxFileMb }} MB</span>
              <span class="hidden rounded-full bg-white/90 px-2.5 py-1 ring-1 ring-line sm:inline">Dán trực tiếp Ctrl+V</span>
            </div>
          </div>

          <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="pick($event.target.files?.[0])" />
          <input ref="cameraInput" type="file" accept="image/jpeg,image/png,image/webp" capture="environment" class="hidden" @change="pick($event.target.files?.[0])" />
        </div>
      </section>

      <!-- Secondary: Context & Submit Panel -->
      <aside class="flex flex-col gap-5 xl:col-span-5">
        <div class="panel p-5 sm:p-6">
          <div class="mb-5 flex items-center justify-between gap-2">
            <div>
              <h2 class="section-title">Thiết lập lần quét</h2>
              <p class="mt-0.5 text-xs muted">Hệ thống tự ghi nhớ lựa chọn gần nhất của bạn</p>
            </div>
            <span class="badge badge-green">Tự động lưu</span>
          </div>

          <div class="space-y-4">
            <!-- Type selector -->
            <div>
              <label class="label">Loại chứng từ</label>
              <div class="grid grid-cols-2 gap-2.5">
                <button
                  type="button"
                  class="flex items-start gap-2.5 rounded-xl border p-3 text-left transition-all"
                  :class="form.type === 'buy'
                    ? 'border-brand-600 bg-brand-50 ring-2 ring-brand-600/15'
                    : 'border-line bg-white hover:border-brand-200'"
                  @click="form.type = 'buy'"
                >
                  <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg" :class="form.type === 'buy' ? 'bg-brand-600 text-white' : 'bg-surface-soft text-muted'">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="17" y1="7" x2="7" y2="17" /><polyline points="17 17 7 17 7 7" /></svg>
                  </span>
                  <div>
                    <div class="text-sm font-extrabold" :class="form.type === 'buy' ? 'text-brand-700' : 'text-ink'">Mua vào</div>
                    <div class="text-[11px] muted">Nhập hàng &amp; chi phí</div>
                  </div>
                </button>
                <button
                  type="button"
                  class="flex items-start gap-2.5 rounded-xl border p-3 text-left transition-all"
                  :class="form.type === 'sell'
                    ? 'border-brand-600 bg-brand-50 ring-2 ring-brand-600/15'
                    : 'border-line bg-white hover:border-brand-200'"
                  @click="form.type = 'sell'"
                >
                  <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg" :class="form.type === 'sell' ? 'bg-brand-600 text-white' : 'bg-surface-soft text-muted'">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="7" y1="17" x2="17" y2="7" /><polyline points="7 7 17 7 17 17" /></svg>
                  </span>
                  <div>
                    <div class="text-sm font-extrabold" :class="form.type === 'sell' ? 'text-brand-700' : 'text-ink'">Bán ra</div>
                    <div class="text-[11px] muted">Hóa đơn bán khách</div>
                  </div>
                </button>
              </div>
            </div>

            <!-- Company (only shown when account can choose across companies) -->
            <div v-if="!hasFixedCompany">
              <label class="label">Công ty <span class="text-danger-500">*</span></label>
              <select v-model="form.company_id" class="input" @change="onCompanyChange">
                <option value="">Chọn công ty</option>
                <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
              <p v-if="form.errors.company_id" class="error">{{ form.errors.company_id }}</p>
            </div>

            <div>
              <div class="mb-1.5 flex items-center justify-between gap-2">
                <label class="label !mb-0">Chi nhánh / nhà hàng <span class="text-danger-500">*</span></label>
                <span v-if="hasFixedCompany && fixedCompanyName" class="truncate rounded-md bg-brand-50 px-2 py-0.5 text-[11px] font-bold text-brand-700">
                  {{ fixedCompanyName }}
                </span>
              </div>
              <select v-model="form.restaurant_id" class="input" :disabled="!form.company_id || !branches.length">
                <option value="">{{ form.company_id && !branches.length ? 'Công ty chưa có chi nhánh' : 'Chọn chi nhánh' }}</option>
                <option v-for="r in branches" :key="r.id" :value="r.id">{{ r.name }}</option>
              </select>
              <div v-if="branches.length > 1 && branches.length <= 6" class="mt-2 flex flex-wrap gap-1.5">
                <button
                  v-for="r in branches"
                  :key="'chip-' + r.id"
                  type="button"
                  class="pill-btn !text-[11px]"
                  :class="String(form.restaurant_id) === String(r.id) ? 'pill-active' : ''"
                  @click="form.restaurant_id = r.id"
                >
                  {{ r.name }}
                </button>
              </div>
              <p v-if="form.company_id && !branches.length" class="mt-1.5 text-xs text-warm-700">
                Công ty này chưa có chi nhánh hoạt động.
                <Link href="/restaurants" class="font-bold text-brand-600 hover:underline">Tạo chi nhánh ngay →</Link>
              </p>
              <p v-else-if="selectedBranch?.address || isUserDefaultBranch" class="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs muted">
                <span v-if="isUserDefaultBranch" class="inline-flex items-center gap-1 rounded-md bg-brand-50 px-1.5 py-0.5 text-[11px] font-bold text-brand-700 ring-1 ring-brand-200">
                  ✓ Chi nhánh của bạn
                </span>
                <span v-if="selectedBranch?.address" class="inline-flex min-w-0 items-center gap-1">
                  <svg class="h-3.5 w-3.5 shrink-0 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z" /><circle cx="12" cy="10" r="3" /></svg>
                  <span class="truncate">{{ selectedBranch.address }}</span>
                </span>
              </p>
              <p v-if="form.errors.restaurant_id" class="error">{{ form.errors.restaurant_id }}</p>
            </div>

            <!-- Language pills -->
            <div>
              <label class="label">Ngôn ngữ trên bill</label>
              <div class="grid grid-cols-3 gap-1.5 rounded-xl bg-surface-soft p-1">
                <button
                  v-for="opt in [{ v: 'de', label: 'Tiếng Đức' }, { v: 'vi', label: 'Tiếng Việt' }, { v: '', label: 'Tự động' }]"
                  :key="opt.v"
                  type="button"
                  class="rounded-lg py-2 text-xs font-bold transition"
                  :class="form.language === opt.v ? 'bg-white text-brand-600 shadow-xs' : 'text-muted hover:text-ink'"
                  @click="form.language = opt.v"
                >
                  {{ opt.label }}
                </button>
              </div>
            </div>
          </div>

          <!-- Notices -->
          <div
            v-if="hasPending && form.image"
            class="mt-4 flex items-start gap-2.5 rounded-xl border p-3.5 text-xs leading-5"
            :class="pendingScans.length >= maxPendingScans
              ? 'border-warm-200 bg-warm-50 text-warm-700'
              : 'border-brand-200 bg-brand-50 text-brand-700'"
          >
            <svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" /></svg>
            <span v-if="pendingScans.length >= maxPendingScans">
              Bạn đang có {{ pendingScans.length }}/{{ maxPendingScans }} bill chờ đối soát — lần quét mới sẽ tự động dọn bill cũ nhất.
            </span>
            <span v-else>
              Bạn đang có {{ Math.max(1, pendingScans.length) }} bill chờ đối soát — lần quét mới sẽ mở bản đối soát riêng (không ghi đè bản cũ).
            </span>
          </div>

          <div v-if="!vision.configured" class="mt-4 flex items-start gap-2.5 rounded-xl border border-warm-200 bg-warm-50 p-3.5 text-xs leading-5 text-warm-700">
            <svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" /></svg>
            <span><strong>Chưa cấu hình hệ thống AI.</strong> Vui lòng liên hệ quản trị viên để kích hoạt tính năng quét bill tự động.</span>
          </div>

          <!-- Readiness & Submit CTA -->
          <div class="mt-6 border-t border-line pt-5">
            <div class="mb-3.5 flex flex-wrap items-center gap-3 text-xs">
              <span class="inline-flex items-center gap-1.5 font-semibold" :class="form.restaurant_id ? 'text-brand-700' : 'text-subtle'">
                <span class="flex h-4 w-4 items-center justify-center rounded-full text-[10px]" :class="form.restaurant_id ? 'bg-brand-100 text-brand-700' : 'bg-surface-soft'">{{ form.restaurant_id ? '✓' : '1' }}</span>
                Chi nhánh
              </span>
              <span class="inline-flex items-center gap-1.5 font-semibold" :class="form.image ? 'text-brand-700' : 'text-subtle'">
                <span class="flex h-4 w-4 items-center justify-center rounded-full text-[10px]" :class="form.image ? 'bg-brand-100 text-brand-700' : 'bg-surface-soft'">{{ form.image ? '✓' : '2' }}</span>
                Ảnh hóa đơn
              </span>
            </div>

            <button type="submit" class="btn-primary min-h-[48px] w-full text-[15px]" :disabled="!canSubmit">
              <svg v-if="form.processing" class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" />
                <path class="opacity-95" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z" />
              </svg>
              <svg v-else class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7V5a1 1 0 0 1 1-1h2" /><path d="M20 7V5a1 1 0 0 0-1-1h-2" /><path d="M4 17v2a1 1 0 0 0 1 1h2" /><path d="M20 17v2a1 1 0 0 1-1 1h-2" /><line x1="5" y1="12" x2="19" y2="12" /></svg>
              <span>{{ form.processing ? 'Đang phân tích hóa đơn…' : 'Bắt đầu quét hóa đơn' }}</span>
              <span v-if="!form.processing && canSubmit" class="hidden rounded bg-white/18 px-1.5 py-0.5 font-mono text-[10px] font-bold text-white/90 sm:inline">Ctrl+↵</span>
            </button>
            <p class="mt-2.5 text-center text-[11px] muted">AI chỉ trích xuất gợi ý — bạn luôn kiểm tra lại ở bước đối soát trước khi lưu.</p>
          </div>
        </div>
      </aside>

      <!-- Thanh quét nổi tức thì trên mobile ngay khi đã có ảnh bill (không cần cuộn xuống) -->
      <div
        v-if="preview"
        class="sticky bottom-[74px] z-20 xl:hidden"
      >
        <div class="panel flex items-center justify-between gap-3 border-brand-200 bg-white/96 p-3 shadow-xl backdrop-blur-md">
          <div class="min-w-0">
            <div class="truncate text-xs font-extrabold text-ink">
              {{ selectedBranch?.name || 'Chưa chọn chi nhánh' }}
            </div>
            <div class="text-[11px] muted">
              {{ form.type === 'buy' ? 'Mua vào' : 'Bán ra' }} · {{ imageMeta.size || 'Sẵn sàng quét' }}
            </div>
          </div>
          <button type="submit" class="btn-primary shrink-0 px-4 py-2.5 text-xs sm:text-sm" :disabled="!canSubmit">
            <svg v-if="form.processing" class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
              <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" />
              <path class="opacity-95" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z" />
            </svg>
            <span>{{ form.processing ? 'Đang quét…' : 'Bắt đầu quét →' }}</span>
          </button>
        </div>
      </div>
    </form>

    <CameraCaptureModal
      v-if="showCamera"
      @capture="(f) => pick(f, { openEnhancer: false })"
      @close="showCamera = false"
      @fallback="cameraInput?.click()"
    />
    <!-- Tạm tắt modal căn 4 góc/làm phẳng.
    <ReceiptEnhancerModal
      v-if="showEnhancer && (originalImage || form.image)"
      :file="originalImage || form.image"
      @apply="onEnhancedApply"
      @close="showEnhancer = false"
    />
    -->
  </AppLayout>
</template>
