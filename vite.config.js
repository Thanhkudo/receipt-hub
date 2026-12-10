import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/app.js'], refresh: true }),
        vue(),
        tailwindcss(),
    ],
    build: {
        rollupOptions: {
            output: {
                manualChunks(id) {
                    if (!id.includes('node_modules')) return;
                    if (id.includes('scanic')) return 'scanner-engine';
                    if (id.includes('/vue/') || id.includes('\\vue\\') || id.includes('@vue')) return 'vendor-vue';
                    return 'vendor';
                },
            },
        },
    },
    server: { watch: { ignored: ['**/storage/framework/views/**'] } },
});
