<script setup>
/**
 * Layout khung chính của ứng dụng: thanh điều hướng bên trái (sidebar), thanh tiêu đề,
 * hộp điều hướng nhanh (Ctrl+K), thanh thao tác di động, hiển thị tài khoản và thông báo flash.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import HelpGuideDrawer from '../Components/HelpGuideDrawer.vue';
import { usePermissions } from '../lib/permissions';

defineProps({ title: { type: String, required: true }, subtitle: { type: String, default: '' } });
const page = usePage();
const { can, hasGlobalAccess } = usePermissions();
const open = ref(false);
const helpOpen = ref(false);
const quickOpen = ref(false);
const quickQuery = ref('');
const quickInput = ref(null);
const dismissedFlash = ref({ success: '', error: '' });

const url = computed(() => page.url.split('?')[0]);
const authUser = computed(() => page.props.auth?.user || null);
const currentHelpGuide = computed(() => page.props.currentHelpGuide || null);

/** Hiển thị flash hiện tại nếu người dùng chưa bấm ẩn. */
const flashSuccess = computed(() => {
  const msg = page.props.flash?.success || '';
  return msg && msg !== dismissedFlash.value.success ? msg : '';
});
const flashError = computed(() => {
  const msg = page.props.flash?.error || '';
  return msg && msg !== dismissedFlash.value.error ? msg : '';
});

watch(() => page.props.flash?.success, () => { dismissedFlash.value.success = ''; });
watch(() => page.props.flash?.error, () => { dismissedFlash.value.error = ''; });

/** Lấy 2 ký tự viết tắt từ họ tên người dùng để hiển thị trên avatar. */
const userInitials = computed(() => {
  const name = (authUser.value?.name || 'RH').trim();
  const parts = name.split(/\s+/).filter(Boolean);
  if (parts.length >= 2) {
    return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
  }
  return name.slice(0, 2).toUpperCase();
});

/** Danh sách nhóm điều hướng sidebar đã lọc tự động theo quyền RBAC của người dùng hiện tại. */
const nav = computed(() => {
  const rawSections = [
    {
      group: 'TỔNG QUAN',
      links: [
        { label: 'Dashboard', href: '/', icon: 'dashboard', permission: 'dashboard.view', hint: 'Tổng quan dòng tiền & thuế' },
        { label: 'Báo cáo', href: '/reports', icon: 'reports', permission: 'reports.view', hint: 'Phân tích chi nhánh, NCC, sản phẩm' },
      ],
    },
    {
      group: 'VẬN HÀNH',
      links: [
        { label: 'Quét bill mới', href: '/receipts/scan', icon: 'scan', permission: 'receipts.scan', hint: 'Chụp hoặc tải ảnh hóa đơn' },
        { label: 'Hóa đơn', href: '/invoices', icon: 'invoices', permission: 'invoices.view', hint: 'Tra cứu & quản lý hóa đơn đã lưu' },
      ],
    },
    {
      group: 'DANH MỤC',
      links: [
        { label: 'Công ty', href: '/companies', icon: 'companies', permission: 'companies.view', hint: 'Danh sách công ty / pháp nhân' },
        { label: 'Chi nhánh', href: '/restaurants', icon: 'restaurants', permission: 'restaurants.view', hint: 'Quản lý nhà hàng / chi nhánh' },
        { label: 'Nhà cung cấp', href: '/suppliers', icon: 'suppliers', permission: 'suppliers.view', hint: 'Đối tác & nhà cung cấp' },
        { label: 'Nhóm hàng', href: '/categories', icon: 'categories', permission: 'categories.manage', hint: 'Phân loại nhóm sản phẩm' },
        { label: 'Sản phẩm', href: '/products', icon: 'products', permission: 'products.manage', hint: 'Danh mục hàng hóa & tên rút gọn' },
      ],
    },
    {
      group: 'QUẢN TRỊ',
      links: [
        { label: 'Vai trò & Phân quyền', href: '/roles', icon: 'roles', permission: 'roles.manage', hint: 'Ma trận quyền chức năng & phạm vi dữ liệu' },
        { label: 'Người dùng', href: '/users', icon: 'users', permission: 'users.view', hint: 'Tài khoản, vai trò & chi nhánh trực thuộc' },
        { label: 'Quản lý API AI', href: '/ai-keys', icon: 'ai', permission: 'ai_keys.manage', hint: 'Chọn mô hình AI, quản lý API Key và kiểm tra kết nối' },
        { label: 'Nhật ký hoạt động', href: '/activity-logs', icon: 'logs', permission: 'activity_logs.view', hint: 'Theo dõi lịch sử thao tác người dùng và sự kiện hệ thống' },
        { label: 'Cấu hình hướng dẫn', href: '/help-guides', icon: 'help', permission: 'help_guides.manage', hint: 'Soạn thảo tài liệu hướng dẫn cho từng màn hình' },
      ],
    },
  ];

  return rawSections
    .map((section) => ({
      ...section,
      links: section.links.filter((link) => can(link.permission)),
    }))
    .filter((section) => section.links.length > 0);
});

/** Đường dẫn mặc định khi nhấn vào logo thương hiệu (ưu tiên trang đầu tiên người dùng có quyền). */
const homeHref = computed(() => nav.value[0]?.links[0]?.href || '/');

/** Các nút hiển thị trên thanh điều hướng di động phía đáy màn hình (lọc theo quyền thực tế). */
const mobileBottomTabs = computed(() => {
  const items = [];
  if (can('dashboard.view')) items.push({ key: 'dashboard', label: 'Tổng quan', href: '/' });
  if (can('invoices.view')) items.push({ key: 'invoices', label: 'Hóa đơn', href: '/invoices' });
  if (can('receipts.scan')) items.push({ key: 'scan', label: 'Quét bill', href: '/receipts/scan', featured: true });
  if (can('reports.view')) items.push({ key: 'reports', label: 'Báo cáo', href: '/reports' });
  return items;
});

const mobileGridColsClass = computed(() => {
  const count = mobileBottomTabs.value.length + 1;
  return {
    2: 'grid-cols-2',
    3: 'grid-cols-3',
    4: 'grid-cols-4',
    5: 'grid-cols-5',
  }[count] || 'grid-cols-5';
});

/** Danh sách trang phẳng phục vụ hộp nhảy nhanh Ctrl+K. */
const quickItems = computed(() => {
  const all = nav.value.flatMap((section) => section.links.map((item) => ({ ...item, group: section.group })));
  const keyword = quickQuery.value.trim().toLowerCase();
  if (!keyword) return all;
  return all.filter((item) =>
    item.label.toLowerCase().includes(keyword)
    || item.hint.toLowerCase().includes(keyword)
    || item.group.toLowerCase().includes(keyword),
  );
});

/** Kiểm tra mục menu có đang khớp với đường dẫn hiện tại hay không. */
const active = (href) => (href === '/' ? url.value === '/' : url.value === href || url.value.startsWith(href + '/'));
const isScanPage = computed(() => url.value.startsWith('/receipts/scan'));
const isSecondaryPage = computed(() => !active('/') && !active('/invoices') && !isScanPage.value && !active('/reports'));

/** Khóa cuộn trang nền khi mở menu/drawer toàn màn hình trên điện thoại. */
function syncBodyScrollLock() {
  if (typeof document === 'undefined') return;
  const mobileOverlayOpen = open.value || quickOpen.value || (helpOpen.value && window.innerWidth < 1280);
  document.body.style.overflow = mobileOverlayOpen ? 'hidden' : '';
}

watch([open, helpOpen, quickOpen], syncBodyScrollLock);

/** Mở hộp điều hướng nhanh và tự động focus ô tìm kiếm. */
async function openQuickJump() {
  quickOpen.value = true;
  quickQuery.value = '';
  await nextTick();
  quickInput.value?.focus();
}

/** Điều hướng nhanh tới trang đã chọn hoặc tìm thẳng trong danh sách hóa đơn. */
function goQuick(href) {
  quickOpen.value = false;
  open.value = false;
  router.visit(href);
}

function submitQuickSearch() {
  const term = quickQuery.value.trim();
  if (!term) {
    if (quickItems.value.length) goQuick(quickItems.value[0].href);
    return;
  }
  if (quickItems.value.length === 1) {
    goQuick(quickItems.value[0].href);
    return;
  }
  if (can('invoices.view')) {
    quickOpen.value = false;
    router.get('/invoices', { q: term });
  } else if (quickItems.value.length) {
    goQuick(quickItems.value[0].href);
  }
}

/** Phím tắt toàn cục Ctrl+K / Cmd+K mở điều hướng nhanh, Escape để đóng. */
function onGlobalKeydown(event) {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
    event.preventDefault();
    if (quickOpen.value) {
      quickOpen.value = false;
    } else {
      openQuickJump();
    }
    return;
  }
  if (event.key === 'Escape' && quickOpen.value) {
    quickOpen.value = false;
  }
}

onMounted(() => window.addEventListener('keydown', onGlobalKeydown));
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onGlobalKeydown);
  if (typeof document !== 'undefined') document.body.style.overflow = '';
});

/** Đóng menu di động và gửi yêu cầu đăng xuất tài khoản. */
function logout() {
  open.value = false;
  router.post('/logout');
}
</script>

<template>
  <div class="min-h-screen bg-canvas">
    <div v-if="open" class="fixed inset-0 z-40 bg-brand-950/55 backdrop-blur-[2px] lg:hidden" @click="open = false"></div>

    <aside
      :class="open ? 'translate-x-0' : '-translate-x-full'"
      class="fixed inset-y-0 left-0 z-50 flex w-[272px] max-w-[85vw] flex-col bg-gradient-to-b from-brand-900 to-brand-950 text-white shadow-2xl transition-transform duration-200 lg:z-40 lg:w-[258px] lg:translate-x-0"
    >
      <div class="flex h-[68px] items-center justify-between border-b border-white/10 px-4 sm:h-[74px] sm:px-5">
        <Link :href="homeHref" class="flex min-w-0 items-center gap-3 transition hover:opacity-90" @click="open = false">
          <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-brand-400 to-brand-500 text-brand-950 shadow-lg shadow-brand-950/40">
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M4 7V5a1 1 0 0 1 1-1h2" /><path d="M20 7V5a1 1 0 0 0-1-1h-2" />
              <path d="M4 17v2a1 1 0 0 0 1 1h2" /><path d="M20 17v2a1 1 0 0 1-1 1h-2" />
              <path d="M8 9h8" /><path d="M8 13h5" /><path d="M8 17h3" />
            </svg>
          </div>
          <div class="min-w-0">
            <div class="truncate text-[16px] font-extrabold tracking-tight text-white">Receipt Hub</div>
            <div class="truncate text-[10px] font-semibold uppercase tracking-[.18em] text-brand-200/75">Smart Receipt Desk</div>
          </div>
        </Link>
        <button
          type="button"
          class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-white/15 bg-white/8 text-brand-100 hover:bg-white/15 lg:hidden"
          aria-label="Đóng menu"
          @click="open = false"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
        </button>
      </div>

      <div v-if="can('receipts.scan')" class="px-3 pt-4">
        <Link
          href="/receipts/scan"
          class="group flex items-center justify-center gap-2 rounded-xl bg-gradient-to-r from-brand-500 to-brand-600 px-4 py-2.5 text-sm font-bold text-white shadow-lg shadow-brand-950/35 transition hover:-translate-y-[1px] hover:brightness-110"
          @click="open = false"
        >
          <svg class="h-4 w-4 transition-transform group-hover:scale-110" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" />
            <circle cx="12" cy="13" r="4" />
          </svg>
          <span>Quét hóa đơn mới</span>
        </Link>
      </div>

      <nav class="flex-1 space-y-5 overflow-y-auto px-3 py-5">
        <div v-for="section in nav" :key="section.group">
          <p class="mb-1.5 px-3 text-[10px] font-bold tracking-[.15em] text-brand-200/55">{{ section.group }}</p>
          <div class="space-y-0.5">
            <Link
              v-for="item in section.links"
              :key="item.href"
              :href="item.href"
              @click="open = false"
              :class="active(item.href) ? 'bg-white/14 text-white shadow-sm ring-1 ring-white/12' : 'text-brand-100/75 hover:bg-white/7 hover:text-white'"
              class="group relative flex items-center gap-3 rounded-xl px-3 py-2.5 text-[13.5px] font-semibold transition-all"
            >
              <span v-if="active(item.href)" class="absolute left-0 top-2 bottom-2 w-1 rounded-r-full bg-brand-400 shadow-[0_0_10px_#3ec9a7]"></span>
              <svg class="h-[18px] w-[18px] shrink-0 transition-transform group-hover:scale-105" :class="active(item.href) ? 'text-brand-400' : 'opacity-85'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                <template v-if="item.icon === 'dashboard'"><rect x="3" y="3" width="7" height="9" rx="1.5" /><rect x="14" y="3" width="7" height="5" rx="1.5" /><rect x="14" y="12" width="7" height="9" rx="1.5" /><rect x="3" y="16" width="7" height="5" rx="1.5" /></template>
                <template v-else-if="item.icon === 'reports'"><path d="M3 3v18h18" /><path d="M7 15l4-4 3 3 5-6" /></template>
                <template v-else-if="item.icon === 'scan'"><path d="M4 7V5a1 1 0 0 1 1-1h2" /><path d="M20 7V5a1 1 0 0 0-1-1h-2" /><path d="M4 17v2a1 1 0 0 0 1 1h2" /><path d="M20 17v2a1 1 0 0 1-1 1h-2" /><line x1="5" y1="12" x2="19" y2="12" /></template>
                <template v-else-if="item.icon === 'invoices'"><path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2z" /><path d="M9 8h6" /><path d="M9 12h6" /><path d="M9 16h4" /></template>
                <template v-else-if="item.icon === 'companies'"><path d="M3 21h18" /><path d="M5 21V7l7-4 7 4v14" /><path d="M9 21v-5h6v5" /></template>
                <template v-else-if="item.icon === 'restaurants'"><path d="M3 10l9-7 9 7v11a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V10z" /><path d="M9 22V12h6v10" /></template>
                <template v-else-if="item.icon === 'suppliers'"><path d="M16 3H5a2 2 0 0 0-2 2v11h13V3z" /><path d="M16 8h4l2 3v5h-6V8z" /><circle cx="7.5" cy="18.5" r="2" /><circle cx="18.5" cy="18.5" r="2" /></template>
                <template v-else-if="item.icon === 'categories'"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z" /><circle cx="7" cy="7" r="1.5" /></template>
                <template v-else-if="item.icon === 'roles'"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" /><polyline points="9 12 11 14 15 10" /></template>
                <template v-else-if="item.icon === 'users'"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" /><circle cx="9" cy="7" r="4" /><path d="M23 21v-2a4 4 0 0 0-3-3.87" /><path d="M16 3.13a4 4 0 0 1 0 7.75" /></template>
                <template v-else-if="item.icon === 'ai'"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4" /></template>
                <template v-else-if="item.icon === 'logs'"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12" /></template>
                <template v-else-if="item.icon === 'help'"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z" /><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z" /></template>
                <template v-else><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" /><polyline points="3.27 6.96 12 12.01 20.73 6.96" /><line x1="12" y1="22.08" x2="12" y2="12" /></template>
              </svg>
              <span>{{ item.label }}</span>
            </Link>
          </div>
        </div>
      </nav>

      <!-- Nút mở nhanh hướng dẫn ngay trong menu trượt trên mobile -->
      <div class="px-3 pb-1 lg:hidden">
        <button
          type="button"
          class="flex w-full items-center justify-between gap-2 rounded-xl border border-brand-400/30 bg-brand-400/14 px-3.5 py-2.5 text-xs font-bold text-brand-100 transition hover:bg-brand-400/22"
          @click="open = false; helpOpen = true"
        >
          <span class="flex items-center gap-2">
            <svg class="h-4 w-4 text-brand-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
              <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z" />
              <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z" />
            </svg>
            <span>Hướng dẫn màn hình này</span>
          </span>
          <span v-if="currentHelpGuide" class="h-2 w-2 rounded-full bg-brand-400"></span>
        </button>
      </div>

      <div v-if="authUser" class="m-3 rounded-xl border border-white/10 bg-white/6 p-3">
        <div class="flex items-center gap-2.5">
          <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-800 text-xs font-extrabold text-brand-400 ring-1 ring-white/10">
            {{ userInitials }}
          </div>
          <div class="min-w-0 flex-1">
            <div class="truncate text-xs font-bold text-white">{{ authUser.name }}</div>
            <div class="truncate text-[11px] text-brand-200/75">
              {{ authUser.has_global_access ? 'Toàn hệ thống' : (authUser.restaurant_name ? `${authUser.company_name || ''} · ${authUser.restaurant_name}` : (authUser.company_name || 'Chưa gắn công ty')) }}
            </div>
            <div v-if="!authUser.has_global_access && authUser.role_name" class="mt-0.5 truncate text-[10px] font-semibold text-brand-300/90">
              {{ authUser.role_name }}
            </div>
          </div>
        </div>
        <button
          type="button"
          class="mt-2.5 flex w-full items-center justify-center gap-1.5 rounded-lg border border-white/12 bg-white/6 px-3 py-1.5 text-xs font-semibold text-brand-100/85 transition hover:bg-white/14 hover:text-white"
          @click="logout"
        >
          <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" /><polyline points="16 17 21 12 16 7" /><line x1="21" y1="12" x2="9" y2="12" /></svg>
          <span>Đăng xuất</span>
        </button>
      </div>
    </aside>

    <div class="min-h-screen transition-[padding] duration-200 lg:pl-[258px]" :class="helpOpen ? 'xl:pr-[420px]' : ''">
      <header class="sticky top-0 z-20 flex h-[56px] items-center justify-between gap-2 border-b border-line bg-white/92 px-3.5 backdrop-blur-md sm:h-[64px] sm:gap-3 sm:px-6 lg:px-8">
        <div class="flex min-w-0 items-center gap-2.5 sm:gap-3">
          <button
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-line bg-white text-brand-600 hover:bg-brand-50 lg:hidden"
            aria-label="Mở menu"
            @click="open = true"
          >
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="4" y1="7" x2="20" y2="7" /><line x1="4" y1="12" x2="20" y2="12" /><line x1="4" y1="17" x2="20" y2="17" /></svg>
          </button>
          <div class="flex min-w-0 items-center gap-2 text-sm">
            <Link :href="homeHref" class="hidden text-xs font-bold uppercase tracking-[.12em] text-subtle transition hover:text-brand-600 sm:inline">Receipt Hub</Link>
            <span class="hidden text-line-strong sm:inline">/</span>
            <span class="truncate text-[15px] font-extrabold text-ink sm:text-sm sm:font-bold">{{ title }}</span>
          </div>
        </div>

        <div class="flex shrink-0 items-center gap-1.5 sm:gap-2.5">
          <button
            type="button"
            class="hidden items-center gap-2 rounded-xl border border-line bg-surface-soft px-3 py-1.5 text-xs font-semibold text-muted transition hover:border-brand-200 hover:bg-white hover:text-ink md:inline-flex"
            title="Nhảy nhanh tới trang hoặc tìm số hóa đơn (Ctrl+K)"
            @click="openQuickJump"
          >
            <svg class="h-3.5 w-3.5 text-subtle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
            <span>Tìm nhanh / nhảy trang...</span>
            <span class="kbd-chip">Ctrl+K</span>
          </button>

          <button
            type="button"
            class="flex h-9 w-9 items-center justify-center rounded-xl border border-line bg-surface-soft text-muted hover:bg-white md:hidden"
            aria-label="Tìm nhanh"
            @click="openQuickJump"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
          </button>

          <button
            type="button"
            class="relative inline-flex h-9 items-center gap-1.5 rounded-xl border px-3 text-xs font-extrabold transition active:scale-95 sm:h-auto sm:py-1.5"
            :class="helpOpen
              ? 'border-brand-600 bg-brand-600 text-white shadow-xs'
              : (currentHelpGuide
                ? 'border-brand-200 bg-brand-50 text-brand-700 shadow-xs hover:border-brand-400 hover:bg-brand-100'
                : 'border-line bg-white text-ink-2 hover:border-brand-200 hover:bg-brand-50 hover:text-brand-700')"
            :title="currentHelpGuide ? `Hướng dẫn: ${currentHelpGuide.title}` : 'Mở hướng dẫn sử dụng cho trang này'"
            aria-label="Hướng dẫn sử dụng"
            @click="helpOpen = !helpOpen"
          >
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z" />
              <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z" />
            </svg>
            <span>Hướng dẫn</span>
            <span
              v-if="currentHelpGuide && !helpOpen"
              class="h-2 w-2 shrink-0 rounded-full bg-brand-500 ring-2 ring-brand-200"
            ></span>
          </button>

          <Link
            v-if="!isScanPage && can('receipts.scan')"
            href="/receipts/scan"
            class="hidden items-center gap-1.5 rounded-xl bg-gradient-to-r from-brand-500 to-brand-700 px-3 py-1.5 text-xs font-bold text-white shadow-xs transition hover:brightness-110 sm:inline-flex"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>
            <span>Quét bill</span>
          </Link>

          <div v-if="authUser" class="hidden border-l border-line pl-2.5 text-right sm:block">
            <div class="text-xs font-bold leading-4 text-ink">{{ authUser.name }}</div>
            <div class="text-[11px] leading-4 muted">
              {{ authUser.has_global_access ? 'Toàn hệ thống' : (authUser.restaurant_name ? `${authUser.company_name || ''} · ${authUser.restaurant_name}` : (authUser.company_name || 'Chưa gắn công ty')) }}
            </div>
          </div>
          <div class="hidden h-8 w-8 items-center justify-center rounded-full bg-brand-900 text-[11px] font-extrabold text-brand-400 shadow-xs sm:flex" :title="authUser?.email">
            {{ userInitials }}
          </div>
          <button
            v-if="authUser"
            type="button"
            class="hidden h-8 w-8 items-center justify-center rounded-xl border border-line bg-white text-muted transition hover:border-danger-200 hover:bg-danger-50 hover:text-danger-700 sm:flex"
            title="Đăng xuất"
            aria-label="Đăng xuất"
            @click="logout"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" /><polyline points="16 17 21 12 16 7" /><line x1="21" y1="12" x2="9" y2="12" /></svg>
          </button>
        </div>
      </header>

      <main class="mx-auto max-w-[1480px] px-3.5 pb-28 pt-4 sm:px-6 sm:pt-6 lg:px-8 lg:pb-14">
        <div class="mb-4 flex flex-col gap-3 sm:mb-6 sm:flex-row sm:flex-wrap sm:items-end sm:justify-between sm:gap-4">
          <div class="min-w-0">
            <h1 class="text-[21px] font-extrabold tracking-[-0.03em] text-ink sm:text-[27px]">{{ title }}</h1>
            <p v-if="subtitle" class="mt-0.5 text-xs leading-5 muted sm:mt-1 sm:text-sm">{{ subtitle }}</p>
          </div>
          <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2">
            <slot name="actions" />
          </div>
        </div>

        <div v-if="flashSuccess" class="animate-fade-up mb-5 flex items-center justify-between gap-3 rounded-2xl border border-brand-200 bg-brand-50 px-4 py-3 text-sm font-semibold text-brand-700 shadow-xs">
          <div class="flex items-center gap-2.5">
            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-600 text-white">
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12" /></svg>
            </span>
            <span>{{ flashSuccess }}</span>
          </div>
          <button type="button" class="rounded-lg p-1 text-brand-700/70 hover:bg-brand-100 hover:text-brand-700" aria-label="Đóng thông báo" @click="dismissedFlash.success = flashSuccess">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
          </button>
        </div>

        <div v-if="flashError" class="animate-fade-up mb-5 flex items-center justify-between gap-3 rounded-2xl border border-danger-200 bg-danger-50 px-4 py-3 text-sm font-semibold text-danger-700 shadow-xs">
          <div class="flex items-center gap-2.5">
            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-danger-500 text-white">
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><line x1="12" y1="8" x2="12" y2="12" /><circle cx="12" cy="16" r="1" /></svg>
            </span>
            <span>{{ flashError }}</span>
          </div>
          <button type="button" class="rounded-lg p-1 text-danger-700/70 hover:bg-danger-200/40 hover:text-danger-700" aria-label="Đóng thông báo" @click="dismissedFlash.error = flashError">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></svg>
          </button>
        </div>

        <slot />
      </main>
    </div>

    <!-- Thanh điều hướng tầm ngón cái cố định ở đáy màn hình cho điện thoại (tự thích ứng theo quyền) -->
    <nav class="fixed inset-x-0 bottom-0 z-30 border-t border-line bg-white/96 px-1.5 pb-[max(0.45rem,env(safe-area-inset-bottom))] pt-1.5 shadow-[0_-6px_24px_-12px_rgba(9,30,26,0.16)] backdrop-blur-md lg:hidden" aria-label="Điều hướng di động">
      <div class="mx-auto grid max-w-lg items-end gap-0.5" :class="mobileGridColsClass">
        <template v-for="tab in mobileBottomTabs" :key="tab.key">
          <Link
            v-if="tab.featured"
            :href="tab.href"
            class="-mt-3 flex flex-col items-center justify-center gap-0.5 rounded-2xl bg-gradient-to-br from-brand-500 to-brand-700 py-2 text-[10.5px] font-extrabold text-white shadow-lg shadow-brand-900/25 ring-4 ring-white transition active:scale-95"
          >
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>
            <span>{{ tab.label }}</span>
          </Link>
          <Link
            v-else
            :href="tab.href"
            :class="active(tab.href) ? 'bg-brand-50 text-brand-600' : 'text-muted'"
            class="flex flex-col items-center justify-center gap-0.5 rounded-xl py-1.5 text-[10.5px] font-bold transition"
          >
            <svg v-if="tab.key === 'dashboard'" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1.5" /><rect x="14" y="3" width="7" height="5" rx="1.5" /><rect x="14" y="12" width="7" height="9" rx="1.5" /><rect x="3" y="16" width="7" height="5" rx="1.5" /></svg>
            <svg v-else-if="tab.key === 'invoices'" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2z" /><path d="M9 8h6" /><path d="M9 12h6" /></svg>
            <svg v-else class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18" /><path d="M7 15l4-4 3 3 5-6" /></svg>
            <span>{{ tab.label }}</span>
          </Link>
        </template>
        <button
          type="button"
          :class="open || isSecondaryPage ? 'bg-brand-50 text-brand-600' : 'text-muted'"
          class="flex flex-col items-center justify-center gap-0.5 rounded-xl py-1.5 text-[10.5px] font-bold transition"
          @click="open = true"
        >
          <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1.5" /><rect x="14" y="3" width="7" height="7" rx="1.5" /><rect x="3" y="14" width="7" height="7" rx="1.5" /><rect x="14" y="14" width="7" height="7" rx="1.5" /></svg>
          <span>Menu</span>
        </button>
      </div>
    </nav>

    <!-- Thanh sidebar hướng dẫn sử dụng đẩy ra từ bên phải theo màn hình hiện tại -->
    <HelpGuideDrawer
      :open="helpOpen"
      :guide="currentHelpGuide"
      :current-path="url"
      :page-title="title"
      :can-manage="can('help_guides.manage')"
      @close="helpOpen = false"
    />

    <!-- Hộp nhảy nhanh & tìm hóa đơn (Ctrl+K) -->
    <div v-if="quickOpen" class="fixed inset-0 z-50 flex items-start justify-center bg-brand-950/55 px-4 pt-16 backdrop-blur-[2px] sm:pt-24" @click.self="quickOpen = false">
      <div class="animate-fade-up w-full max-w-lg overflow-hidden rounded-2xl border border-line bg-white shadow-2xl">
        <form class="flex items-center gap-3 border-b border-line px-4 py-3.5" @submit.prevent="submitQuickSearch">
          <svg class="h-5 w-5 shrink-0 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8" /><line x1="21" y1="21" x2="16.65" y2="16.65" /></svg>
          <input
            ref="quickInput"
            v-model="quickQuery"
            type="text"
            class="w-full bg-transparent text-sm font-medium text-ink outline-none placeholder:text-subtle"
            placeholder="Nhập tên trang hoặc số hóa đơn, tên nhà cung cấp rồi nhấn Enter..."
          />
          <span class="kbd-chip shrink-0">ESC</span>
        </form>

        <div class="max-h-[360px] overflow-y-auto p-2">
          <button
            v-if="quickQuery.trim() && can('invoices.view')"
            type="button"
            class="mb-1 flex w-full items-center justify-between rounded-xl bg-brand-50 px-3.5 py-2.5 text-left text-sm font-bold text-brand-700 transition hover:bg-brand-100"
            @click="submitQuickSearch"
          >
            <span class="truncate">Tìm hóa đơn chứa "{{ quickQuery.trim() }}"</span>
            <span class="kbd-chip shrink-0">Enter</span>
          </button>

          <div class="space-y-0.5">
            <button
              v-for="item in quickItems"
              :key="item.href"
              type="button"
              class="flex w-full items-center justify-between gap-3 rounded-xl px-3.5 py-2.5 text-left transition hover:bg-surface-soft"
              @click="goQuick(item.href)"
            >
              <div class="min-w-0">
                <div class="text-sm font-bold text-ink">{{ item.label }}</div>
                <div class="truncate text-xs muted">{{ item.hint }}</div>
              </div>
              <span class="badge badge-slate shrink-0">{{ item.group }}</span>
            </button>
          </div>
          <p v-if="!quickItems.length" class="px-3 py-6 text-center text-xs muted">
            Nhấn <strong>Enter</strong> để tìm trực tiếp từ khóa này trong danh sách Hóa đơn.
          </p>
        </div>
      </div>
    </div>
  </div>
</template>
