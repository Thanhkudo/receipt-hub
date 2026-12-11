<script setup>
/**
 * Trang Đăng ký tài khoản mới: cho phép chọn công ty và chi nhánh có sẵn trên hệ thống
 * hoặc khởi tạo công ty mới kèm chi nhánh đầu tiên ngay lúc đăng ký.
 */
import { computed, ref, watch } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import HelpGuideDrawer from '../../Components/HelpGuideDrawer.vue';

const page = usePage();
const helpOpen = ref(false);
const currentHelpGuide = computed(() => page.props.currentHelpGuide || null);

const props = defineProps({
  companies: { type: Array, default: () => [] },
  restaurants: { type: Array, default: () => [] },
});

const showPassword = ref(false);
const hasCompanies = props.companies.length > 0;
const initialCompanyId = hasCompanies ? props.companies[0].id : '';
const initialBranches = props.restaurants.filter((r) => String(r.company_id) === String(initialCompanyId));

const form = useForm({
  name: '',
  email: '',
  password: '',
  password_confirmation: '',
  company_mode: hasCompanies ? 'existing' : 'new',
  company_id: initialCompanyId,
  restaurant_id: initialBranches.length > 0 ? initialBranches[0].id : '',
  company_name: '',
  company_code: '',
  company_tax_code: '',
  restaurant_name: '',
  restaurant_address: '',
});

/** Danh sách chi nhánh đang hoạt động thuộc công ty đang chọn. */
const companyBranches = computed(() =>
  props.restaurants.filter((r) => String(r.company_id) === String(form.company_id)),
);

/** Khi đổi công ty có sẵn, tự động cập nhật chi nhánh đầu tiên của công ty đó. */
watch(
  () => form.company_id,
  () => {
    const nextBranches = companyBranches.value;
    if (!nextBranches.some((r) => String(r.id) === String(form.restaurant_id))) {
      form.restaurant_id = nextBranches.length > 0 ? nextBranches[0].id : '';
    }
    form.clearErrors('restaurant_id');
  },
);

/** Chuyển chế độ gắn công ty (`existing`: có sẵn, `new`: tạo mới) và xóa các lỗi cũ liên quan. */
function setMode(mode) {
  form.company_mode = mode;
  form.clearErrors('company_id', 'restaurant_id', 'company_name', 'company_code', 'company_tax_code', 'restaurant_name', 'restaurant_address');
}

/** Gửi form đăng ký tài khoản tới `/register` và reset mật khẩu sau khi xử lý xong. */
function submit() {
  form.post('/register', {
    onFinish: () => form.reset('password', 'password_confirmation'),
  });
}
</script>

<template>
  <Head title="Đăng ký tài khoản" />
  <div
    class="grid min-h-screen bg-canvas transition-[padding] duration-200 lg:grid-cols-[minmax(380px,0.9fr)_minmax(0,1.1fr)]"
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

      <div class="relative max-w-md space-y-5">
        <h1 class="text-3xl font-extrabold leading-tight tracking-tight text-white">
          Tạo tài khoản cho công ty của bạn chỉ trong vài giây.
        </h1>
        <p class="text-sm leading-6 text-brand-100/75">
          Bạn có thể tham gia công ty đã có sẵn trên hệ thống hoặc khởi tạo ngay một công ty mới. Toàn bộ hóa đơn và báo cáo sẽ được cô lập riêng theo công ty đó.
        </p>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4 text-xs leading-5 text-brand-100/80">
          <strong class="text-white">Lưu ý bảo mật:</strong> Tài khoản tự đăng ký mặc định thuộc nhóm <span class="font-semibold text-brand-400">Nhân viên công ty</span> và chỉ truy cập dữ liệu của công ty đã chọn.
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

      <div class="w-full max-w-[500px]">
        <div class="mb-6 flex items-center gap-3 lg:hidden">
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
            <h2 class="text-2xl font-extrabold tracking-tight text-ink">Đăng ký tài khoản</h2>
            <p class="mt-1.5 text-sm muted">Điền thông tin cá nhân và gắn với công ty của bạn.</p>
          </div>

          <form class="mt-6 space-y-4" @submit.prevent="submit">
            <div class="grid gap-4 sm:grid-cols-2">
              <div>
                <label class="label" for="reg-name">Họ và tên *</label>
                <input id="reg-name" v-model="form.name" type="text" required class="input" placeholder="Nguyễn Văn A" />
                <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
              </div>
              <div>
                <label class="label" for="reg-email">Email *</label>
                <input id="reg-email" v-model="form.email" type="email" autocomplete="email" required class="input" placeholder="ban@congty.com" />
                <p v-if="form.errors.email" class="error">{{ form.errors.email }}</p>
              </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
              <div>
                <div class="mb-1.5 flex items-center justify-between">
                  <label class="label !mb-0" for="reg-password">Mật khẩu *</label>
                  <button type="button" class="text-[11px] font-semibold text-brand-600 hover:underline" @click="showPassword = !showPassword">
                    {{ showPassword ? 'Ẩn' : 'Hiện' }}
                  </button>
                </div>
                <input
                  id="reg-password"
                  v-model="form.password"
                  :type="showPassword ? 'text' : 'password'"
                  autocomplete="new-password"
                  required
                  class="input"
                  placeholder="Tối thiểu 8 ký tự"
                />
                <p v-if="form.errors.password" class="error">{{ form.errors.password }}</p>
              </div>
              <div>
                <label class="label" for="reg-password-confirm">Xác nhận mật khẩu *</label>
                <input
                  id="reg-password-confirm"
                  v-model="form.password_confirmation"
                  :type="showPassword ? 'text' : 'password'"
                  autocomplete="new-password"
                  required
                  class="input"
                  placeholder="Nhập lại mật khẩu"
                />
              </div>
            </div>

            <div class="rounded-2xl border border-line bg-surface-soft p-4">
              <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <span class="text-xs font-extrabold uppercase tracking-[.08em] text-ink-2">Công ty quản lý</span>
                <div class="inline-flex rounded-lg bg-line/70 p-0.5 text-xs font-bold">
                  <button
                    v-if="hasCompanies"
                    type="button"
                    :class="form.company_mode === 'existing' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted'"
                    class="rounded-md px-2.5 py-1 transition"
                    @click="setMode('existing')"
                  >
                    Công ty có sẵn
                  </button>
                  <button
                    type="button"
                    :class="form.company_mode === 'new' ? 'bg-white text-brand-600 shadow-xs' : 'text-muted'"
                    class="rounded-md px-2.5 py-1 transition"
                    @click="setMode('new')"
                  >
                    Tạo công ty mới
                  </button>
                </div>
              </div>

              <div v-if="form.company_mode === 'existing' && hasCompanies" class="space-y-3">
                <div>
                  <label class="label" for="reg-company-id">Chọn công ty *</label>
                  <select id="reg-company-id" v-model="form.company_id" class="input" required>
                    <option value="">-- Chọn công ty --</option>
                    <option v-for="c in companies" :key="c.id" :value="c.id">
                      {{ c.name }}{{ c.code ? ` (${c.code})` : '' }}
                    </option>
                  </select>
                  <p v-if="form.errors.company_id" class="error">{{ form.errors.company_id }}</p>
                </div>

                <div>
                  <label class="label" for="reg-restaurant-id">
                    Chọn chi nhánh làm việc {{ companyBranches.length ? '*' : '' }}
                  </label>
                  <select
                    id="reg-restaurant-id"
                    v-model="form.restaurant_id"
                    class="input"
                    :required="companyBranches.length > 0"
                    :disabled="!form.company_id || !companyBranches.length"
                  >
                    <option value="">
                      {{ form.company_id && !companyBranches.length ? 'Công ty chưa có chi nhánh' : '-- Chọn chi nhánh --' }}
                    </option>
                    <option v-for="r in companyBranches" :key="r.id" :value="r.id">
                      {{ r.name }}{{ r.address ? ` — ${r.address}` : '' }}
                    </option>
                  </select>
                  <p v-if="companyBranches.length" class="mt-1 text-[11px] muted">
                    Chi nhánh này sẽ được tự động chọn sẵn khi bạn quét hóa đơn.
                  </p>
                  <p v-else-if="form.company_id" class="mt-1 text-[11px] text-warm-700">
                    Công ty này chưa có chi nhánh hoạt động — bạn có thể thêm chi nhánh sau khi đăng nhập.
                  </p>
                  <p v-if="form.errors.restaurant_id" class="error">{{ form.errors.restaurant_id }}</p>
                </div>
              </div>

              <div v-else class="space-y-3">
                <div>
                  <label class="label" for="reg-company-name">Tên công ty mới *</label>
                  <input id="reg-company-name" v-model="form.company_name" type="text" required class="input" placeholder="VD: Công ty TNHH Phở Berlin" />
                  <p v-if="form.errors.company_name" class="error">{{ form.errors.company_name }}</p>
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                  <div>
                    <label class="label" for="reg-company-code">Mã nội bộ</label>
                    <input id="reg-company-code" v-model="form.company_code" type="text" class="input" placeholder="VD: PHO-DE" />
                    <p v-if="form.errors.company_code" class="error">{{ form.errors.company_code }}</p>
                  </div>
                  <div>
                    <label class="label" for="reg-company-tax">Mã số thuế</label>
                    <input id="reg-company-tax" v-model="form.company_tax_code" type="text" class="input" placeholder="VD: DE123456789" />
                    <p v-if="form.errors.company_tax_code" class="error">{{ form.errors.company_tax_code }}</p>
                  </div>
                </div>
                <div class="border-t border-line pt-3">
                  <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                      <label class="label" for="reg-branch-name">Chi nhánh đầu tiên (tùy chọn)</label>
                      <input id="reg-branch-name" v-model="form.restaurant_name" type="text" class="input" placeholder="VD: Chi nhánh Berlin Mitte" />
                      <p v-if="form.errors.restaurant_name" class="error">{{ form.errors.restaurant_name }}</p>
                    </div>
                    <div>
                      <label class="label" for="reg-branch-address">Địa chỉ chi nhánh</label>
                      <input id="reg-branch-address" v-model="form.restaurant_address" type="text" class="input" placeholder="VD: Alexanderplatz 1, Berlin" />
                      <p v-if="form.errors.restaurant_address" class="error">{{ form.errors.restaurant_address }}</p>
                    </div>
                  </div>
                  <p class="mt-1 text-[11px] muted">Nếu nhập tên chi nhánh, tài khoản sẽ tự gắn và chọn sẵn chi nhánh này khi quét bill.</p>
                </div>
              </div>
            </div>

            <button type="submit" class="btn-primary w-full py-3" :disabled="form.processing">
              <span v-if="form.processing">Đang tạo tài khoản…</span>
              <span v-else>Đăng ký &amp; vào hệ thống</span>
            </button>
          </form>

          <div class="mt-6 border-t border-line pt-5 text-center text-sm muted">
            Đã có tài khoản?
            <Link href="/login" class="font-bold text-brand-600 hover:underline">Đăng nhập</Link>
          </div>
        </div>
      </div>
    </section>
  </div>

  <HelpGuideDrawer
    :open="helpOpen"
    :guide="currentHelpGuide"
    current-path="/register"
    page-title="Đăng ký tài khoản"
    :can-manage="false"
    @close="helpOpen = false"
  />
</template>
