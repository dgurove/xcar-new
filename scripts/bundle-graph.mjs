// Кому что нужно: по шаблонам, контроллерам PHP и скриптам — какие классы и контроллеры Stimulus видит каждое приложение
// (гость, сайт, CRM, парковка, логистика, B2B). Читают `bundle-lint.mjs` (сторож папок перед выкладкой).
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';

export const ROOT = new URL('..', import.meta.url).pathname;
export const APPS = ['guest', 'site', 'crm', 'park', 'logistics', 'partner'];

export const files = (dir, re, out = []) => {
    for (const f of readdirSync(dir, { withFileTypes: true })) {
        const path = join(dir, f.name);
        if (f.isDirectory()) files(path, re, out); else if (re.test(f.name)) out.push(path);
    }
    return out;
};
const read = (f) => readFileSync(f, 'utf8');
const tokens = (s) => s.match(/-?[a-zA-Z_][\w-]*/g) ?? [];
/** Места, где в шаблоне пишут классы: слово «card» в тексте страницы стиля не требует. */
const PLACES = [/[\w-]*class="([^"]*)"/g, /@class\(([\s\S]*?\])\)/g, /'class'\s*=>\s*([^\n]*)/g, /->(?:class|merge)\(([\s\S]*?)\)\s*\}\}/g, /@props\((\[[\s\S]*?\])\)/g];
const BLOCKS = [/@php([\s\S]*?)@endphp/g];
const inClass = (s, places = PLACES) => places.flatMap((re) => [...s.matchAll(re)].map((m) => m[1])).join('\n');
const inScript = (s) => [...noCode(s).matchAll(/class(?:Name\s*[:=]|List\.\w+\(|=")([^;\n]{0,160})/g)].map((m) => m[1]).join('\n');
/** Начала классов, что собирают по кусочкам: `state-{{ $tone }}`, `'card--'.$kind`, `tone-${name}`. */
const headsOf = (s) => [...s.matchAll(/(?<![\w-])([a-zA-Z][\w-]*-)(?=\{\{|\{!!|\$\{|['"]\s*\.(?!\.)|\{\$)/g)].map((m) => m[1]);
/** Из кода PHP — только эти: там `'pay-'.$id` чаще номер, а не класс. */
const PHP_HEADS = /^(row-icon|state|pill|timeline|file-icon|avatar-hue|cat|col|flash|card-|arrive-|tone|plan|tag|text|bg)-$/;
const noBlade = (s) => s.replace(/\{\{--[\s\S]*?--\}\}/g, '');
const noCode = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*(\/\/|\*).*$/gm, '').replace(/\s\/\/ .*$/gm, '');

// Чьи экраны рисует папка контроллеров и папка шаблонов. Чат, почта, оплаты и задачи своими хостами — сборкой CRM сотруднику
// и сборкой сайта остальным (`App\Support\Bundle`), поэтому общие им.
const HTTP = [
    [/^Http\/(Admin|Mail)\//, ['crm']], [/^Http\/Park\//, ['park']], [/^Http\/Logistics\//, ['logistics']], [/^Http\/Partner\//, ['partner']],
    [/^Http\/Auth\//, ['guest', 'site']], [/^Http\/(Site|Cabinet|Garage)\//, ['site']], [/^Http\/(Billing|Chat|Tasks)\//, ['site', 'crm']],
];
// Файл маршрутов → чьи это экраны; общие куски (`mail-shared.php`) берут приложения тех, кто их подключает.
const ROUTES = { crm: ['crm'], park: ['park'], logistics: ['logistics'], partner: ['partner'], web: ['site'], auth: ['guest', 'site'], chat: ['site', 'crm'], mail: ['crm'], pay: ['site', 'crm'], tasks: ['site', 'crm'] };
// Пути, открытые на каждом хосте (`ResolveSurface::SHARED`): профиль и уведомления — экраны кабинета в любом приложении.
const EVERYWHERE = { 'Http/Cabinet/ProfileController.php': ['crm', 'park', 'logistics', 'partner'], 'Http/Cabinet/NotificationController.php': ['crm', 'park', 'logistics'] };

/** Контроллер PHP → приложения: по маршрутам, где он назван, и по наследникам (почта парковки — та же почта CRM). */
function httpApps(php) {
    const dir = `${ROOT}routes/`;
    const text = new Map(readdirSync(dir).filter((f) => f.endsWith('.php')).map((f) => [f.replace('.php', ''), noCode(read(dir + f))]));
    const apps = new Map([...text.keys()].map((n) => [n, new Set(ROUTES[n] ?? [])]));
    for (let i = 0; i < 3; i++) for (const [n, s] of text) for (const m of s.matchAll(/require __DIR__\.'\/([\w-]+)\.php'/g)) apps.get(n).forEach((a) => apps.get(m[1]).add(a));
    const out = new Map();
    const add = (f, list) => { const s = out.get(f) ?? out.set(f, new Set()).get(f); list.forEach((a) => s.add(a)); };
    for (const [n, s] of text) for (const m of s.matchAll(/App\\(Http\\[\w\\]+)/g)) add(`${m[1].replaceAll('\\', '/')}.php`, apps.get(n));
    for (const [f, list] of Object.entries(EVERYWHERE)) add(f, list);
    for (let i = 0; i < 2; i++) for (const [f, s] of php) {
        const parent = s.match(/class \w+ extends \\?([\w\\]+)/)?.[1]; if (!parent || !out.has(f)) continue;
        const use = s.match(new RegExp(`use App\\\\([\\w\\\\]+)(?: as ${parent.replaceAll('\\', '')})?;`, 'g')) ?? [];
        const full = parent.includes('\\') ? parent.replace(/^App\\/, '') : use.map((u) => u.match(/App\\([\w\\]+)(?: as (\w+))?/)).find((u) => (u[2] ?? u[1].split('\\').pop()) === parent)?.[1];
        const file = full && `${full.replaceAll('\\', '/')}.php`; if (file && php.has(file)) add(file, out.get(f));
    }
    return (f) => (out.has(f) ? [...out.get(f)] : HTTP.find(([re]) => re.test(f))?.[1] ?? null);
}
const DIRS = [
    [/^(auth|errors|site\.pages|site\.pickup)\./, ['guest']], [/^(site\.offline)$/, ['guest']],
    [/^(cabinet|site|garage|auth|errors|invites|deals|search)\./, ['site']], [/^(admin|search)\./, ['crm']], [/^park\./, ['park']],
    [/^logistics\./, ['logistics']], [/^partner\./, ['partner']], [/^(billing|chat|tasks|live|ui)\./, ['site', 'crm']],
];
// Гость видит из общих папок только это: страницы без входа. Остальное в замыкании — ветки для вошедшего.
const GUEST = /^(auth\.(?!lock|waiting|rejected|impersonate)|errors\.|site\.(pages\.(?!voprosy)|pickup|pay|offline))/;
// Обёртки рисуют гостю малую часть себя (шапка без разделов, без поиска и замка) — дальше них замыкание не идёт.
const GUEST_STOP = /^components\.(ui\.(header|tabbar|me-menu|me-sheet|docs|row-card|toolbar|more|deal-sheet|share-link|share-link-buttons)$|users\.|park\.|chat\.box|lock\.panel|search\.|push\.|purchase\.|migtorg\.|ice\.|mail\.unhandled|task\.|alarm\.|telegram\.connect|deal\.|offer\.|reach\.)/;

// Общая оболочка называет их всем, а рисует не каждому: условие стоит внутри (`Surface::current()`, роль), графу его не видно.
const SITE_ONLY = 'purchase\\.intro|ice\\.dialog|deal\\.ask-sheet';
const NEVER = {
    crm: /^components\.(purchase\.intro|ice\.dialog)$/,
    park: new RegExp(`^components\\.(${SITE_ONLY}|task\\.capsule|ui\\.deal-sheet)$`),
    logistics: new RegExp(`^components\\.(${SITE_ONLY}|task\\.capsule|ui\\.deal-sheet)$`),
    partner: new RegExp(`^components\\.((${SITE_ONLY}|task\\.capsule|ui\\.(deal-sheet|tabbar)|users\\.credentials)$|(telegram|offers-feed|whatsapp|push|migtorg|alarm|lock|search)\\.|mail\\.unhandled)`),
};

export function graph() {
    const V = `${ROOT}resources/views/`;
    const views = new Map(files(V, /\.blade\.php$/).map((f) => [f.slice(V.length).replace('.blade.php', '').replaceAll('/', '.'), noBlade(read(f))]));
    const find = (n) => (views.has(n) ? n : views.has(`${n}.index`) ? `${n}.index` : null);
    const named = (s) => [...s.matchAll(/['"]([a-z][\w-]*(?:[./][\w-]+)+)['"]/g)].flatMap((m) => {
        const n = m[1].replaceAll('/', '.');
        return [find(n), find(`components.${n}`)].filter(Boolean);
    });
    const deps = new Map([...views].map(([n, s]) => [n, new Set([...[...s.matchAll(/<x-([\w.-]+)/g)].map((m) => find(`components.${m[1]}`)).filter(Boolean), ...named(s)])]));
    const php = new Map(files(`${ROOT}app`, /\.php$/).map((f) => [f.slice(`${ROOT}app/`.length), noCode(read(f))]));

    const http = httpApps(php);

    const seeds = Object.fromEntries(APPS.map((a) => [a, new Set()]));
    for (const n of views.keys()) {
        if (GUEST.test(n)) seeds.guest.add(n);
        for (const [re, apps] of DIRS) if (re.test(n)) apps.filter((a) => a !== 'guest').forEach((a) => seeds[a].add(n));
    }
    for (const [f, s] of php) if (f.startsWith('Http/')) named(s).forEach((v) => (http(f) ?? []).filter((a) => a !== 'guest').forEach((a) => seeds[a].add(v)));

    const close = (from, never) => {
        const seen = new Set();
        const queue = [...from];
        while (queue.length) {
            const n = queue.pop();
            if (seen.has(n) || never?.test(n)) continue;
            seen.add(n);
            queue.push(...(deps.get(n) ?? []));
        }
        return seen;
    };
    const uses = Object.fromEntries(APPS.map((a) => [a, close(seeds[a], NEVER[a])]));
    return { views, php, uses, http, deps };
}

/** Имя контроллера Stimulus по файлу: `controllers/crm/pay_existing_controller.js` → `pay-existing`. */
export const controllerName = (f) => f.match(/([\w-]+)_controller\.js$/)?.[1].replaceAll('_', '-');

/** Контроллер → приложения, на чьих экранах он назван (`data-controller`, действие `имя#метод`). */
export function controllerApps({ views, uses, php, http }) {
    const names = new Map(files(`${ROOT}resources/js`, /_controller\.js$/).map((f) => [controllerName(f), f]));
    const called = (s, view) => {
        const out = new Set();
        for (const m of s.matchAll(/data-controller['"]?\s*(?:=>|=)?([^>]{0,260})/g)) for (const t of tokens(m[1])) if (names.has(t)) out.add(t);
        for (const m of s.matchAll(/([a-z][\w-]*)#[a-zA-Z]/g)) if (names.has(m[1])) out.add(m[1]);
        // Список, собранный в PHP компонента: `$controllers = collect(['table-scroll', $portion ? 'endless' : null])`, `$controllers[] = 'digits'`.
        for (const m of s.matchAll(/^.*\$controllers?\b.*=.*$/gm)) for (const q of m[0].matchAll(/'([a-z][\w-]*)'/g)) if (names.has(q[1])) out.add(q[1]);
        // Имя из двух слов узнаём и просто строкой: `collect(['table-scroll', …])` в `x-ui.table`. Из одного — нет, это любое слово.
        if (view) for (const m of s.matchAll(/['"]([a-z]\w*(?:-\w+)+)['"]/g)) if (names.has(m[1])) out.add(m[1]);
        return out;
    };
    const byView = new Map([...views].map(([n, s]) => [n, called(s, true)]));
    const out = new Map([...names.keys()].map((n) => [n, new Set()]));
    for (const a of APPS) for (const v of uses[a]) for (const c of byView.get(v)) out.get(c).add(a);
    for (const [f, s] of php) for (const c of called(s)) (http(f) ?? ['site', 'crm']).forEach((a) => out.get(c).add(a));
    return { apps: out, files: names };
}

/**
 * Класс → приложения: из шаблонов, из контроллеров этого приложения, из общих скриптов и PHP — всем. Собранный по кусочкам
 * (`'state-'.$tone`, `card--{{ $kind }}`) — по началу: `get('state-ok')` знает и того, кто пишет `state-`.
 */
export function classApps(g, ctl) {
    const out = new Map();
    const exact = out.get.bind(out);
    const heads = new Map();
    out.get = (c) => {
        const own = [...heads].filter(([h]) => c.startsWith(h));
        if (!own.length) return exact(c);
        return new Set([...(exact(c) ?? []), ...own.flatMap(([, apps]) => [...apps])]);
    };
    const head = (text, apps, only) => headsOf(text).filter((h) => !only || only.test(h)).forEach((h) => { const s = heads.get(h) ?? heads.set(h, new Set()).get(h); apps.forEach((a) => s.add(a)); });
    const add = (t, apps) => { const s = exact(t) ?? out.set(t, new Set()).get(t); apps.forEach((a) => s.add(a)); };
    const seen = new Map([...g.views].map(([n, s]) => [n, new Set(tokens(s))]));
    for (const a of APPS) for (const v of g.uses[a]) { for (const t of seen.get(v)) add(t, [a]); head(inClass(g.views.get(v)), [a]); head(inClass(g.views.get(v), BLOCKS), [a], PHP_HEADS); }
    const inViews = new Set(out.keys());
    for (const f of files(`${ROOT}resources/js`, /\.js$/)) {
        const c = controllerName(f);
        const apps = c ? [...ctl.apps.get(c)] : null;
        head(inScript(read(f)), apps ?? APPS);
        // Класс, что ставит скрипт: контроллер — своим приложениям; общий скрипт — всем, если шаблоны класса не знают.
        for (const t of new Set(tokens(noCode(read(f))))) { if (apps) add(t, apps); else if (!inViews.has(t)) add(t, APPS); }
    }
    for (const [f, s] of g.php) {
        const apps = g.http(f);
        head(s, apps ?? APPS, PHP_HEADS);
        for (const m of s.matchAll(/'([^'\n]*)'|"([^"\n]*)"/g)) for (const t of tokens(m[1] ?? m[2])) { if (apps) add(t, apps); else if (!inViews.has(t)) add(t, APPS); }
    }
    return out;
}

/** Что видит гость: классы и контроллеры страниц без входа — без веток для вошедшего внутри общих обёрток. */
export function guestViews({ views, deps }) {
    const seen = new Set();
    const queue = [...views.keys()].filter((n) => GUEST.test(n));
    while (queue.length) {
        const n = queue.pop();
        if (seen.has(n) || GUEST_STOP.test(n)) continue;
        seen.add(n);
        queue.push(...deps.get(n));
    }
    const text = [...seen].map((n) => views.get(n)).join('\n');
    const all = new Set(tokens(inClass(text, [...PLACES, ...BLOCKS])));
    const js = reach('entries/guest.js');
    for (const f of js) tokens(inScript(read(f))).forEach((t) => all.add(t));
    const heads = headsOf(inClass(text));
    const names = files(`${ROOT}resources/js`, /_controller\.js$/).map(controllerName);
    const named = [...text.matchAll(/data-controller=(?:"([^"]*)"|'([^']*)')|'data-controller'\s*=>\s*([^\n,]*)|([a-z][\w-]*)#[a-z]/g)].flatMap((m) => tokens(m[1] ?? m[2] ?? m[3] ?? m[4]));
    // Имя из двух слов — и просто строкой, как в `controllerApps`.
    const quoted = [...text.matchAll(/['"]([a-z][\w-]*-[\w-]+)['"]/g)].map((m) => m[1]);
    const controllers = names.filter((n) => named.includes(n) || quoted.includes(n));
    return { views: seen, controllers, classes: (c) => all.has(c) || heads.some((h) => c.startsWith(h)) };
}

/** Скрипты, что приходят с точкой входа сразу: статические импорты и `import.meta.glob(…, { eager: true })`. */
export function reach(entry) {
    const base = `${ROOT}resources/js/`;
    const all = files(base, /\.js$/);
    const seen = new Set();
    const queue = [base + entry];
    while (queue.length) {
        const f = queue.pop();
        if (seen.has(f)) continue;
        seen.add(f);
        const s = noCode(read(f));
        const dir = f.slice(0, f.lastIndexOf('/') + 1);
        const full = (p) => new URL(p, `file://${dir}`).pathname;
        for (const m of s.matchAll(/^(?:import|export)\s[^;]*?['"](\.[^'"]+)['"]/gm)) { const p = full(m[1]); const hit = [p, `${p}.js`].find((x) => all.includes(x)); if (hit) queue.push(hit); }
        for (const m of s.matchAll(/import\.meta\.glob\(([\s\S]*?),\s*\{\s*eager: true\s*\}\)/g)) for (const q of m[1].matchAll(/'([^']+)'/g)) {
            const re = new RegExp(`^${full(q[1]).replace(/[.]/g, '\\.').replace(/%7B|\{/g, '(?:').replace(/%7D|\}/g, ')').replace(/,/g, '|').replace(/\*/g, '[^/]*')}$`);
            queue.push(...all.filter((x) => re.test(x)));
        }
    }
    return seen;
}
