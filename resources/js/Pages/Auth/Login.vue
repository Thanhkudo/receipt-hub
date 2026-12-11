<script setup>
/**
 * Trang Đăng nhập hệ thống (hỗ trợ ẩn/hiện mật khẩu và tùy chọn ghi nhớ đăng nhập).
 */
import { computed, ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import HelpGuideDrawer from '../../Components/HelpGuideDrawer.vue';

const page = usePage();
const showPassword = ref(false);
const helpOpen = ref(false);
const currentHelpGuide = computed(() => page.props.currentHelpGuide || null);

const form = useForm({
  email: '',
  password: '',
  remember: false,
});

const LOGIN_ACCOUNTS = [
  {
    label: 'Tài khoản dùng thử',
    email: 'demo@receipt-hub.test',
    password: 'password',
  },
  {
    label: 'Tài khoản Superadmin',
    email: 'admin@receipt-hub.test',
    password: 'password',
  },
];

/** Điền nhanh thông tin tài khoản được chọn vào biểu mẫu đăng nhập. */
function fillAccount(account) {
  form.email = account.email;
  form.password = account.password;
  form.clearErrors();
}

/** Gửi thông tin đăng nhập tới `/login` và xóa trắng trường mật khẩu sau khi hoàn tất. */
function submit() {
  form.post('/login', {
    onFinish: () => form.reset('password'),
  });
}
</script>

<template>
  <Head title="Đăng nhập" />
  <div
    class="grid min-h-screen bg-canvas transition-[padding] duration-200 lg:grid-cols-[minmax(400px,0.95fr)_minmax(0,1.05fr)]"
    :class="helpOpen ? 'xl:pr-[420px]' : ''"
  >
    <section class="relative hidden flex-col justify-between overflow-hidden bg-gradient-to-br from-brand-900 to-brand-950 p-12 text-white lg:flex">
      <div class="pointer-events-none absolute -right-24 -top-24 h-80 w-80 rounded-full bg-brand-400/14 blur-3xl"></div>
      <div class="pointer-events-none absolute -bottom-24 -left-24 h-80 w-80 rounded-full bg-brand-500/14 blur-3xl"></div>

      <div class="relative flex items-center gap-3.5">
        <div class="flex h-11 w-11 items-center justify-center rounded-2xl bg-gradient-to-br from-brand-400 to-brand-500 text-brand-950 shadow-lg">
          <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M4 7V5a1 1 0 0 1 1-1h2" /><path d="M20 7V5a1 1 0 0 0-1-1h-2" />
            <path d="M4 17v2a1 1 0 0 0 1 1h2" /><path d="M20 17v2a1 1 0 0 1-1 1h-2" />
            <path d="M8 9h8" /><path d="M8 13h5" /><path d="M8 17h3" />
          </svg>
        </div>
        <div>
          <div class="text-xl font-extrabold tracking-tight text-white">Receipt Hub</div>
          <div class="text-[11px] font-semibold uppercase tracking-[.2em] text-brand-200/75">Smart Receipt Desk</div>
        </div>
      </div>

      <div class="relative max-w-md space-y-6">
        <span class="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/8 px-3.5 py-1.5 text-xs font-semibold text-brand-200">
          <span class="h-2 w-2 rounded-full bg-brand-400"></span>
          Quản lý hóa đơn đa công ty
        </span>
        <h1 class="text-3xl font-extrabold leading-tight tracking-tight text-white">
          Quét bill nhanh, phân tách dữ liệu chuẩn theo từng công ty.
        </h1>
        <p class="text-sm leading-6 text-brand-100/75">
          Chụp hoặc tải ảnh hóa đơn, đối soát chi tiết từng mặt hàng, tổng hợp báo cáo tài chính và theo dõi lịch sử thao tác người dùng tập trung.
        </p>

        <div class="space-y-3 pt-2">
          <div class="flex items-start gap-3 rounded-xl border border-white/10 bg-white/5 p-3.5">
            <div class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-brand-400/20 text-brand-400">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12" /></svg>
            </div>
            <div>
              <div class="text-sm font-bold text-white">Phân quyền theo công ty</div>
              <div class="text-xs text-brand-100/70">Mỗi tài khoản chỉ xem và quản lý hóa đơn thuộc công ty của mình.</div>
            </div>
          </div>
          <div class="flex items-start gap-3 rounded-xl border border-white/10 bg-white/5 p-3.5">
            <div class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-brand-400/20 text-brand-400">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" /></svg>
            </div>
            <div>
              <div class="text-sm font-bold text-white">Lưu vết thao tác rõ ràng</div>
              <div class="text-xs text-brand-100/70">Tự động ghi nhận người tạo và người cập nhật trên từng hóa đơn và danh mục.</div>
            </div>
          </div>
        </div>
      </div>

      <div class="relative text-xs text-brand-200/60">
        © {{ new Date().getFullYear() }} Receipt Hub · Hệ thống quản lý &amp; đối soát hóa đơn
      </div>
    </section>

    <section class="relative flex items-center justify-center px-5 py-10 sm:px-8">
      <button
        type="button"
        class="fixed top-3.5 right-3.5 z-30 inline-flex h-9 items-center gap-1.5 rounded-xl border px-3 text-xs font-extrabold shadow-xs transition active:scale-95 sm:top-5 sm:right-5"
        :class="helpOpen
          ? 'border-brand-600 bg-brand-600 text-white'
          : 'border-brand-200 bg-white/95 text-brand-700 backdrop-blur-xs hover:border-brand-400 hover:bg-brand-50'"
        @click="helpOpen = !helpOpen"
      >
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z" />
          <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z" />
        </svg>
        <span>Hướng dẫn</span>
        <span v-if="currentHelpGuide && !helpOpen" class="h-2 w-2 shrink-0 rounded-full bg-brand-500 ring-2 ring-brand-200"></span>
      </button>

      <div class="w-full max-w-[440px]">
        <div class="mb-7 flex items-center gap-3 lg:hidden">
          <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-brand-800 to-brand-500 text-white shadow-md">
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M4 7V5a1 1 0 0 1 1-1h2" /><path d="M20 7V5a1 1 0 0 0-1-1h-2" />
              <path d="M4 17v2a1 1 0 0 0 1 1h2" /><path d="M20 17v2a1 1 0 0 1-1 1h-2" />
              <path d="M8 9h8" /><path d="M8 13h5" /><path d="M8 17h3" />
            </svg>
          </div>
          <div>
            <div class="text-lg font-extrabold tracking-tight text-ink">Receipt Hub</div>
            <div class="text-[10px] font-semibold uppercase tracking-[.16em] muted">Smart Receipt Desk</div>
          </div>
        </div>

        <div class="panel p-7 sm:p-8">
          <div>
            <h2 class="text-2xl font-extrabold tracking-tight text-ink">Đăng nhập</h2>
            <p class="mt-1.5 text-sm muted">Đăng nhập bằng tài khoản của bạn để tiếp tục làm việc.</p>
          </div>

          <div v-if="page.props.flash?.success" class="mt-5 flex items-center gap-2 rounded-xl border border-brand-200 bg-brand-50 px-3.5 py-2.5 text-xs font-semibold text-brand-700">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12" /></svg>
            <span>{{ page.props.flash.success }}</span>
          </div>

          <form class="mt-6 space-y-4" @submit.prevent="submit">
            <div>
              <label class="label" for="login-email">Email</label>
              <input
                id="login-email"
                v-model="form.email"
                type="email"
                autocomplete="email"
                required
                class="input"
                placeholder="ban@congty.com"
              />
              <p v-if="form.errors.email" class="error">{{ form.errors.email }}</p>
            </div>

            <div>
              <div class="mb-1.5 flex items-center justify-between">
                <label class="label !mb-0" for="login-password">Mật khẩu</label>
                <button
                  type="button"
                  class="text-xs font-semibold text-brand-600 hover:underline"
                  @click="showPassword = !showPassword"
                >
                  {{ showPassword ? 'Ẩn mật khẩu' : 'Hiện mật khẩu' }}
                </button>
              </div>
              <input
                id="login-password"
                v-model="form.password"
                :type="showPassword ? 'text' : 'password'"
                autocomplete="current-password"
                required
                class="input"
                placeholder="Nhập mật khẩu"
              />
              <p v-if="form.errors.password" class="error">{{ form.errors.password }}</p>
            </div>

            <label class="flex items-center gap-2.5 pt-1 text-sm font-medium text-ink-2">
              <input v-model="form.remember" type="checkbox" class="h-4 w-4 rounded accent-brand-600" />
              <span>Ghi nhớ đăng nhập trên thiết bị này</span>
            </label>

            <button type="submit" class="btn-primary mt-2 w-full py-3" :disabled="form.processing">
              <span v-if="form.processing">Đang đăng nhập…</span>
              <span v-else>Đăng nhập</span>
            </button>
          </form>

          <div
            v-for="account in LOGIN_ACCOUNTS"
            :key="account.email"
            class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-surface-soft px-3.5 py-2.5 text-xs"
          >
            <div class="min-w-0 leading-5">
              <div class="font-bold text-ink-2">{{ account.label }}</div>
              <div class="break-words muted">
                <span class="font-mono font-semibold text-ink">{{ account.email }}</span>
                <span class="mx-1.5 text-subtle">·</span>
                <span>MK: <strong class="font-mono text-ink">{{ account.password }}</strong></span>
              </div>
            </div>
            <button
              type="button"
              class="shrink-0 rounded-lg border border-brand-200 bg-brand-50 px-2.5 py-1.5 font-bold text-brand-700 transition hover:bg-brand-100"
              :aria-label="`Điền nhanh ${account.label.toLowerCase()}`"
              @click="fillAccount(account)"
            >
              Điền nhanh
            </button>
          </div>

          <div class="mt-5 border-t border-line pt-5 text-center text-sm muted">
            Chưa có tài khoản?
            <Link href="/register" class="font-bold text-brand-600 hover:underline">Đăng ký ngay</Link>
          </div>
        </div>
      </div>
    </section>
  </div>

  <HelpGuideDrawer
    :open="helpOpen"
    :guide="currentHelpGuide"
    current-path="/login"
    page-title="Đăng nhập hệ thống"
    :can-manage="false"
    @close="helpOpen = false"
  />
</template>
