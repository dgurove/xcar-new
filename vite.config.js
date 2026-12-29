import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import { cpSync } from 'node:fs';
import postcss from 'postcss';

// Шрифты, cmaps и wasm pdf.js (шторка документов, resources/js/docs/pdf.js) — рядом со сборкой, /build/pdfjs.
const pdfjsAssets = {
    name: 'pdfjs-assets',
    apply: 'build',
    closeBundle() {
        for (const dir of ['cmaps', 'standard_fonts', 'wasm', 'iccs']) {
            cpSync(`node_modules/pdfjs-dist/${dir}`, `public/build/pdfjs/${dir}`, { recursive: true });
        }
    },
};

// iOS 16 (и всё до Safari 17) не знает popover: полифил (`@oddbird/popover-polyfill`, `resources/js/entries`) ставит открытому класс
// `.\:popover-open`, а правило с `:popover-open` такой браузер выбрасывает целиком — даже в списке. Каждому такому правилу —
// копия рядом с классом вместо псевдокласса (30.11.2026, iPhone на iOS 16.3: меню висели открытыми).
const popoverClass = {
    name: 'popover-class',
    apply: 'build',
    generateBundle(_, bundle) {
        for (const file of Object.values(bundle)) {
            if (file.type !== 'asset' || !file.fileName.endsWith('.css')) continue;
            const css = String(file.source);
            if (!css.includes(':popover-open')) continue;
            const root = postcss.parse(css);
            // Сначала собрать, потом клонировать: копия тоже содержит «:popover-open», и обход клонировал бы её без конца.
            const rules = [];
            root.walkRules((rule) => { if (rule.selector.includes(':popover-open')) rules.push(rule); });
            for (const rule of rules) rule.cloneAfter({ selector: rule.selector.replaceAll(':popover-open', '.\\:popover-open') });
            file.source = root.toString();
        }
    },
};

// По сборке на приложение (`App\Support\Bundle`): гость не качает кабинет, менеджер — CRM. Собирает их `scripts/build.mjs` по
// одной; `npm run dev` видит все сразу.
export const APPS = ['guest', 'site', 'crm', 'park', 'logistics', 'partner'];

export default defineConfig(() => ({
    plugins: [
        laravel({
            input: (process.env.XCAR_APP ? [process.env.XCAR_APP] : APPS).flatMap((app) => [`resources/css/entries/${app}.css`, `resources/js/entries/${app}.js`]),
            refresh: true,
        }),
        // CSS сжимает Tailwind, а не Vite: lightningcss Vite склеивал списки селекторов в `:is(…)`, а такое правило браузер
        // проверяет на каждом элементе страницы — на «Все» CRM (30 тыс. узлов) это десятки мс на любой пересчёт (29.10.2026).
        tailwindcss({ optimize: { minify: true } }),
        pdfjsAssets,
        popoverClass,
    ],
    build: {
        cssMinify: false,
        // Библиотеки — отдельным куском: между выкладками он не меняется, и из кэша его не выбрасывает.
        rollupOptions: { output: { codeSplitting: { groups: [{ name: 'vendor', test: /node_modules[\\/](@hotwired|@oddbird)[\\/]/ }] } } },
    },
    server: {
        watch: { ignored: ['**/storage/framework/views/**'] },
    },
}));
