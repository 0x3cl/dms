import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    resolve: {
        alias: {
            // Compile HTML templates declared inside JavaScript components.
            vue: 'vue/dist/vue.esm-bundler.js',
        },
    },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
        vue(),
    ],
    server: {
        watch: {
            /*
             * Vite ignores node_modules, .git and the build output by itself;
             * everything named here is a tree it would otherwise walk and put
             * an inotify watch on every file of.
             *
             * `vendor/` is the one that actually breaks: it is some fifty
             * thousand files against a default `fs.inotify.max_user_watches`
             * of 65,536, shared with the editor and everything else on the
             * machine — so `npm run dev` died with ENOSPC partway through
             * phpunit's own source. None of it is an input to the bundle;
             * composer's packages reach the browser through Blade, never
             * through Rollup.
             *
             * `storage/` is the same shape of mistake with a worse failure:
             * the framework rewrites compiled views, logs and cached config
             * while the server is running, so a watch there is a reload loop
             * fed by the application's own housekeeping. `storage/app` also
             * holds every uploaded document, which no dev server has business
             * watching.
             */
            ignored: [
                '**/vendor/**',
                '**/storage/**',
                '**/public/build/**',
                '**/.phpunit.cache/**',
            ],
        },
    },
});
