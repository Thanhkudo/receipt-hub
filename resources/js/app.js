/**
 * Điểm khởi chạy chính của ứng dụng Frontend (Vue 3 + Inertia v2):
 * tải lười (lazy-load) từng trang theo route và cấu hình thanh tiến trình chuyển trang.
 */
import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';

createInertiaApp({
    /** Định dạng tiêu đề tab trình duyệt cho từng trang. */
    title: (title) => (title ? `${title} · Receipt Hub` : 'Receipt Hub'),
    /** Tải động component trang Vue tương ứng với tên trang từ Laravel Inertia. */
    resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue')),
    progress: {
        color: '#168a73',
        showSpinner: false,
    },
    /** Gắn ứng dụng Vue gốc vào phần tử DOM của Inertia. */
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
    },
});
