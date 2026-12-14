import { fileURLToPath, URL } from 'node:url';

import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import vueDevTools from 'vite-plugin-vue-devtools';

export default defineConfig(({ mode }) => ({
    plugins: [
        vue(),
        ...(mode === 'development' ? [vueDevTools()] : []),
    ],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./src', import.meta.url)),
        },
    },
    build: {
        target: 'es2022',
        cssCodeSplit: true,
        rollupOptions: {
            output: {
                manualChunks(id) {
                    if (!id.includes('node_modules')) return;
                    if (id.includes('chart.js') || id.includes('vue-chartjs')) {
                        return 'vendor-charts';
                    }
                    if (id.includes('pusher-js') || id.includes('laravel-echo')) {
                        return 'vendor-realtime';
                    }
                    if (id.includes('bootstrap') || id.includes('@popperjs')) {
                        return 'vendor-bootstrap';
                    }
                    if (id.includes('axios')) {
                        return 'vendor-axios';
                    }
                    if (id.includes('vue-toastification')) {
                        return 'vendor-toast';
                    }
                    if (id.includes('vue') || id.includes('pinia')) {
                        return 'vendor-vue';
                    }
                },
            },
        },
    },
}));
