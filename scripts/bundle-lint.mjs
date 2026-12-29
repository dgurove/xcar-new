// Сторож сборок по приложениям (`resources/{css,js}/entries`, `App\Support\Bundle`), зовёт `deploy.sh`. Останавливает выкладку, если:
// - правило стилей нужно приложению, а его файла нет в списке этого приложения (класс есть в шаблонах, стиля не придёт);
// - контроллер назван на экране приложения, а лежит в чужой папке;
// - два списка ставят одни и те же файлы в разном порядке (равные по силе правила перебивали бы друг друга по-разному);
// - файл стилей не подключён ни в одном списке;
// - сборка тяжелее предела (сжатая, КБ) — проверяется, если `public/build` свежая (`--no-size` — без веса).
import { existsSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { brotliCompressSync } from 'node:zlib';
import { APPS, ROOT, classApps, controllerApps, controllerName, files, graph, guestViews } from './bundle-graph.mjs';

const postcss = createRequire(import.meta.url)('postcss');
/** Предел, сжатые КБ: стили и скрипты вместе. Поднимать — только зная, что именно добавилось. */
const LIMIT = { guest: 120, site: 235, crm: 260, park: 255, logistics: 245, partner: 180 };
/** Класс-состояние или класс на корне сам по себе файла не требует. */
const STATE = /^(dark|on-|is-|has-|surface-|sm:|md:|:)/;

const css = `${ROOT}resources/css/`;
const g = graph();
const ctl = controllerApps(g);
const known = classApps(g, ctl);
const guest = guestViews(g);
const errors = [];

const imports = (app) => [...readFileSync(`${css}entries/${app}.css`, 'utf8').matchAll(/@import "\.\.\/([\w/-]+)\.css"/g)].map((m) => m[1]);
const lists = Object.fromEntries(APPS.map((a) => [a, imports(a)]));

// Порядок: пара файлов стоит одинаково во всех списках.
const before = new Map();
for (const [app, list] of Object.entries(lists)) list.forEach((a, i) => list.slice(i + 1).forEach((b) => {
    if (before.has(`${b} ${a}`)) errors.push(`${app}.css: ${a} раньше ${b}, а в ${before.get(`${b} ${a}`)}.css — позже`);
    before.set(`${a} ${b}`, app);
}));

// Правила: чей файл не подключён, а класс приложению известен.
/** Обёртки пишут эти классы и на страницах без входа, но рисуют их только вошедшему (окно строки, меню, чат, ряд кнопок списка). */
const MEMBERS = /^(is-embedded|chats-wide|chat-(open|page|car)|split(-main|-detail)?|vendor-logo|toolbar|menu-item|slot|card(-dot)?|arrive|plate|docs|pills)$/;
const MEMBER_CONTROLLERS = ['back', 'detail'];
/** Стоят в общей обёртке, но поставщику не рисуются: ни поиска, ни чатов, ни Telegram, ни сделок у него нет. */
const NOT_FOR_B2B = ['ask-sheet', 'deal-sheet', 'extra-pick', 'global-search', 'ice', 'lots-island', 'purchase-intro', 'share', 'lock', 'me-sheet', 'notifications',
    'offers-feed', 'push-offer', 'tabbar', 'take-sheet', 'task-count', 'telegram', 'photo-strip'];
/** Слова, что в шаблонах и скриптах приложения звучат, а блока такого на его экранах нет: чатов, сделки сайта, карточек. */
const CHATS = 'chat|chat-(open|page|head|screen|car|rows[\\w-]*)|chats-wide|with-car|like';
const NOT_THEIRS = {
    crm: /^pass-(card|state|qr)/,
    park: new RegExp(`^(${CHATS}|btn-ice|btn-ice-quiet|ice-line-dot)$`),
    logistics: new RegExp(`^(${CHATS}|chat-row|cards?|card-(check|title)|btn-ice|btn-ice-quiet)$`),
    partner: new RegExp(`^(${CHATS}|cards?|card-title|letter|steps?|chain|route|step-check-state--\\w+|slot|lock|tg-tag|banner|banner-\\w+|island|search-mark|qr-scanner[\\w-]*)$`),
};
const has = (app, c) => (app === 'guest' ? guest.classes(c) : known.get(c)?.has(app));
const need = (app, selector) => postcss.list.comma(selector).some((s) => {
    const own = [...s.replace(/:not\((?:[^()]|\([^()]*\))*\)/g, '').matchAll(/\.((?:\\.|[\w-])+)/g)].map((m) => m[1].replace(/\\/g, ''));
    if (app === 'guest' && own.some((c) => MEMBERS.test(c))) return false;
    if (NOT_THEIRS[app] && own.some((c) => NOT_THEIRS[app].test(c))) return false;
    const real = own.filter((c) => !STATE.test(c));
    const skin = s.match(/\.surface-([a-z]+)/)?.[1];
    if (skin && app !== 'guest' && skin !== app) return false;
    return real.length > 0 && real.every((c) => has(app, c));
});
for (const file of files(css, /\.css$/)) {
    const name = file.slice(css.length).replace('.css', '');
    if (name.startsWith('entries/')) continue;
    const without = APPS.filter((a) => !lists[a].includes(name));
    // Обратное: файл в списке, а приложению из него не нужно ни одного правила — лишний вес.
    const spare = new Set(APPS.filter((a) => lists[a].includes(name) && !/^(base|guest)\//.test(name) && !(a === 'guest' && name === 'kit/tabbar'))); // панель внизу гостю рисует сама оболочка
    if (spare.size) postcss.parse(readFileSync(file, 'utf8')).walkRules((rule) => {
        if (rule.parent.type === 'atrule' && /keyframes/.test(rule.parent.name)) return;
        for (const a of spare) if (need(a, rule.selector) || !/\.(?!is-)/.test(rule.selector)) spare.delete(a);
    });
    for (const a of spare) errors.push(`${a}: ${name}.css в списке, а его экранам не нужно ни одного правила`);
    if (without.length === APPS.length) { errors.push(`${name}.css не подключён ни в одном списке entries`); continue; }
    if (!without.length) continue;
    const lost = Object.fromEntries(without.map((a) => [a, []]));
    postcss.parse(readFileSync(file, 'utf8')).walkRules((rule) => {
        if (rule.parent.type === 'atrule' && /keyframes/.test(rule.parent.name)) return;
        for (const a of without) if (need(a, rule.selector)) lost[a].push(rule.selector.replace(/\s+/g, ' ').slice(0, 70));
    });
    for (const [a, l] of Object.entries(lost)) if (l.length) errors.push(`${a}: правила из ${name}.css нужны, а файла в списке нет — ${l.slice(0, 3).join(' | ')}${l.length > 3 ? ` и ещё ${l.length - 3}` : ''}`);
}

// Контроллеры: папка или список точки входа.
const taken = (app) => {
    const src = readFileSync(`${ROOT}resources/js/entries/${app}.js`, 'utf8');
    const own = new Set();
    const packs = [...src.matchAll(/import \* as (\w+) from '\.\.\/packs\/\w+'/g)].map((m) => m[1]);
    for (const f of files(`${ROOT}resources/js/controllers`, /_controller\.js$/)) {
        const [dir] = f.slice(`${ROOT}resources/js/controllers/`.length).split('/');
        const file = f.split('/').pop().replace('_controller.js', '');
        if (packs.includes(dir) || new RegExp(`controllers/${dir}/(lazy/)?\\*_controller`).test(src)) { own.add(controllerName(f)); continue; }
        const named = [...src.matchAll(new RegExp(`controllers/${dir}/(?:lazy/)?\\{([^}]*)\\}`, 'g'))].flatMap((m) => m[1].split(','));
        if (named.includes(file)) own.add(controllerName(f));
    }
    return own;
};
for (const app of APPS) {
    const own = taken(app);
    const called = app === 'guest' ? guest.controllers.filter((n) => !MEMBER_CONTROLLERS.includes(n)) : app === 'partner' ? [...ctl.apps].filter(([n, a]) => a.has(app) && !NOT_FOR_B2B.includes(n)).map(([n]) => n) : [...ctl.apps].filter(([, a]) => a.has(app)).map(([n]) => n);
    const lost = (called ?? []).filter((n) => !own.has(n));
    if (lost.length) errors.push(`${app}: контроллеры не в его сборке — ${lost.join(', ')}`);
}

// Вес свежей сборки.
const manifest = `${ROOT}public/build/manifest.json`;
const sizes = [];
if (!process.argv.includes('--no-size') && existsSync(manifest)) {
    const m = JSON.parse(readFileSync(manifest, 'utf8'));
    const weigh = (f) => brotliCompressSync(readFileSync(`${ROOT}public/build/${f}`)).length / 1024;
    for (const app of APPS) {
        const seen = new Set();
        const walk = (k) => { if (!m[k] || seen.has(m[k].file)) return; seen.add(m[k].file); (m[k].imports ?? []).forEach(walk); };
        walk(`resources/css/entries/${app}.css`); walk(`resources/js/entries/${app}.js`);
        const kb = Math.round([...seen].reduce((sum, f) => sum + weigh(f), 0));
        sizes.push(`${app} ${kb}`);
        if (kb > LIMIT[app]) errors.push(`${app}: сборка ${kb} КБ, предел ${LIMIT[app]}`);
    }
}

if (errors.length) { console.error(`сборки: ${errors.length} мест\n${errors.join('\n')}`); process.exit(1); }
console.log(`сборки: у каждого приложения всё своё${sizes.length ? `, КБ: ${sizes.join(', ')}` : ''}`);
