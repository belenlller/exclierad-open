import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { ZiggyVue } from '../../vendor/tightenco/ziggy'; // standard relative path or from ziggy-js package
// Matriz 2, renglón 42: tooltips de toda la app a partir de title, data-tip y aria-label.
import { installTooltips } from './lib/tooltips';

// Marca (config/brand.php): el layout raíz la deja en <meta> para el título y la barra de progreso.
const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.getAttribute('content') || '';
const brandProduct = meta('brand-product');

// UI: Tailwind v4 + shadcn-vue (Reka UI) + Lucide. Sin Vuetify/Material (reskin completo).
createInertiaApp({
    title: (title) => (title && brandProduct ? `${title} - ${brandProduct}` : title || brandProduct),
    resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        installTooltips();
        return createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: meta('brand-primary') || '#0d9488', // token --primary de la marca (respaldo teal-600)
    },
});
