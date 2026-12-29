// Сверка вида «до копейки»: один и тот же экран со старыми и с новыми стилями, у каждого элемента — все вычисленные
// свойства (и у ::before/::after). Снимок так не поймает: закрытые шторки и меню тоже сверяются. Пусто — вид тот же.
//   PORT=8052 node scripts/style-same.mjs <старый.css> <новый.css | папка с crm.css, site.css…> [кусок имени экрана] [--part=1/2]
const { chromium } = await import(process.env.PLAYWRIGHT || '/home/claude/tools/playwright/node_modules/playwright/index.mjs');
import { readFileSync, statSync } from 'node:fs';
import { SCREENS } from './style-screens.mjs';

const args = process.argv.slice(2).filter((a) => !a.startsWith('--'));
const flag = (n) => process.argv.find((a) => a.startsWith(`--${n}=`))?.split('=')[1];
const [oldCss, newCss, only] = args;
const port = process.env.PORT || '8052';
const host = (h) => (h === 'site' ? `http://xcar.localhost:${port}` : `http://${h}.xcar.localhost:${port}`);
const perApp = statSync(newCss).isDirectory();
const [part, parts] = (flag('part') || '1/1').split('/').map(Number);
const list = SCREENS.filter((s) => !only || new RegExp(only).test(s.name)).filter((_, i) => i % parts === part - 1);

const old = readFileSync(oldCss, 'utf8');
const css = new Map();
const cssOf = (app) => css.get(app) ?? css.set(app, readFileSync(perApp ? `${newCss}/${app}.css` : newCss, 'utf8')).get(app);

// Всё, что бывает у элемента, строкой; одинаковые по месту и классам — не больше трёх.
const snap = () => {
    const seen = new Map(); const out = [];
    const sig = (el) => { let s = '', n = el, d = 0; while (n && n.nodeType === 1 && d++ < 7) { s += n.localName + '.' + (n.getAttribute('class') || '') + (n.hidden ? 'H' : '') + (n.hasAttribute('open') ? 'O' : '') + (n.getAttribute('aria-current') || '') + (n.getAttribute('aria-pressed') || '') + (n.dataset.state || '') + '>'; n = n.parentElement; } return s + (el.previousElementSibling?.getAttribute('class') || (el.previousElementSibling ? '-' : 'first')) + (el.nextElementSibling ? '' : 'last'); };
    for (const el of document.querySelectorAll('*')) {
        if (/^(script|style|link|meta|title|head|template|use|path|g|symbol|br|source|option)$/.test(el.localName)) continue;
        const k = sig(el); const c = seen.get(k) || 0; if (c >= 2) continue; seen.set(k, c + 1);
        out.push(el);
    }
    return out;
};
const launch = () => chromium.launch({ executablePath: process.env.CHROME_PATH, args: ['--js-flags=--max-old-space-size=512'] });
let browser = await launch();
for (const sig of ['SIGTERM', 'SIGINT']) process.on(sig, () => { report(); process.exit(1); });
const found = new Map(); let elements = 0, failed = 0; const noted = [];
for (const phone of [false, true]) {
    let now = 'crm', ctx, page, user = null, opened = 0;
    // Браузер — новый каждые 12 экранов: страницы тяжёлые, а память сервера общая.
    const fresh = async () => {
        await browser.close().catch(() => {}); browser = await launch(); user = null; opened = 0;
        ctx = await browser.newContext({ viewport: phone ? { width: 390, height: 844 } : { width: 1440, height: 900 }, hasTouch: phone, isMobile: phone, serviceWorkers: 'block' });
        await ctx.route('**/build/assets/__old.css', (r) => r.fulfill({ contentType: 'text/css', body: old }));
        await ctx.route('**/build/assets/__new.css', (r) => r.fulfill({ contentType: 'text/css', body: cssOf(now) }));
        await ctx.route(/\.(jpe?g|webp|avif)(\?|$)|\/hot\//, (r) => r.abort());
        page = await ctx.newPage();
    };
    await fresh();
    for (const s of list) {
        if (opened++ >= 12) await fresh();
        now = s.app;
        const began = Date.now(); let loaded = began;
        try {
            if (s.user !== user || opened === 1) {
                await ctx.clearCookies(); user = s.user;
                if (typeof user === 'number') await page.goto(`${host('site')}/dev/login/${user}`, { waitUntil: 'commit' });
                if (user === 'supplier') { await page.goto(`${host('b2b')}/login`); await page.fill('input[name=login]', 'alfa'); await page.fill('input[name=password]', 'secret-b2b'); await Promise.all([page.waitForURL(/offers/), page.press('input[name=password]', 'Enter')]); }
            }
            await page.goto(host(s.host) + s.path, { waitUntil: 'load', timeout: 20000 });
            await page.waitForTimeout(900);
            loaded = Date.now();
            if (s.act) await s.act(page).catch(() => noted.push(`${s.name}: действие не вышло`));
        } catch (e) { failed++; noted.push(`${s.name}: ${e.message.split('\n')[0]}`); await fresh(); continue; }
                const res = await page.evaluate(async ({ snapSrc }) => {
            const PM = /^(transition|animation)/; const t0 = performance.now();
            const els = (0, eval)(`(${snapSrc})`)();
            const cs0 = getComputedStyle(document.body); // Логические и вендорные близнецы (margin-inline-start, -webkit-…) повторяют обычные — без них вдвое быстрее.
            window.__props = [...cs0].filter((n) => !n.startsWith('--') && !/-(block|inline)(-|$)|^(block|inline)-size|^(min|max)-(block|inline)|^(scroll|view|timeline|page|orphans|widows|speak|ruby|math|column-rule|offset|cx|cy|r|rx|ry|d|marker|stop|flood|lighting|dominant|alignment-b|baseline|text-anchor|shape|color-interp|vector|mask-type|buffered|x|y)(-|$)|^-webkit-(?!line-clamp|mask|box-orient|text-fill|user-select)|^(perspective|transform)-origin$/.test(n));
            // Переменные, что решают вид у соседей и детей, в списке свойств браузера не числятся.
            const vars = ['--row-bleed', '--aside-pad', '--side', '--badge-bg', '--badge-ink', '--control-bg', '--tag-bg']; window.__props.push(...vars);
            // Тёмная тема меняет только краски: там — цветные свойства, время анимаций — отдельно и без «покоя».
            const PAINT = /color|shadow|image|fill|stroke|filter|opacity|^--/;
            const sets = [window.__props.filter((n) => !PM.test(n)), window.__props.filter((n) => PAINT.test(n) && !PM.test(n)), window.__props.filter((n) => PM.test(n) && !/delay|play|fill|iteration|direction|timeline|range|composition|behavior/.test(n))];
            const read = (set, some = null) => els.map((el, i) => some && !some.has(i) ? null : ['', '::before', '::after', '::backdrop'].map((p) => {
                if (p === '::backdrop' && !(el.localName === 'dialog' || el.popover)) return null;
                const cs = getComputedStyle(el, p || null);
                if ((p === '::before' || p === '::after') && (cs.content === 'none' || cs.content === 'normal')) return null;
                let o = ''; for (const n of sets[set]) o += cs.getPropertyValue(n) + '\u0001'; return o;
            }));
            const link = [...document.querySelectorAll('link[rel=stylesheet][href*="/build/assets/"]')].filter((l) => !/trix|photoswipe|pdf|lightbox/.test(l.href));
            const slot = link[0]; link.slice(1).forEach((l) => l.remove());
            const use = (name) => new Promise((ok) => { const l = document.createElement('link'); l.rel = 'stylesheet'; l.href = `/build/assets/${name}`; l.onload = () => { slot.isConnected ? slot.remove() : window.__cur.remove(); window.__cur = l; ok(); }; (window.__cur ?? slot).after(l); });
            const fonts = async () => { for (let n = 0; n < 3; n++) { void document.body.offsetHeight; await document.fonts.ready; await new Promise((r) => setTimeout(r, 20)); } };
            const calm = document.createElement('style'); calm.textContent = '*,*::before,*::after,*::backdrop{animation:none!important;transition:none!important}';
            const dark = document.documentElement.classList.contains('dark');
            const round = async (some) => {
                document.head.append(calm); await fonts(); const o = [];
                for (const d of [false, true]) { document.documentElement.classList.toggle('dark', d); await new Promise((r) => setTimeout(r, 30)); o.push(read(d ? 1 : 0, some)); }
                calm.remove(); await new Promise((r) => setTimeout(r, 30)); o.push(read(2, some)); document.documentElement.classList.toggle('dark', dark); return o;
            };
            await use('__old.css'); const A = await round(); await use('__new.css'); const B = await round();
            const name = (el) => { const f = (n) => n.localName + (n.id ? '#' + n.id : '') + [...n.classList].slice(0, 6).map((c) => '.' + c).join(''); return (el.parentElement ? f(el.parentElement) + ' > ' : '') + f(el); };
            const diffs = [];
            let again = null;
            for (const [m, a] of A.entries()) a.forEach((x, i) => x.forEach((v, p) => {
                const w = B[m][i][p]; if (v === w) return;
                const P = sets[m]; const l = v?.split('\u0001') ?? [], r = w?.split('\u0001') ?? [];
                const ch = v === null || w === null ? [['псевдоэлемент', v === null ? 'нет' : 'есть', w === null ? 'нет' : 'есть']] : P.map((n, q) => [n, l[q], r[q]]).filter(([, y, z]) => y !== z);
                diffs.push({ i, p, m, el: name(els[i]) + ['', '::before', '::after', '::backdrop'][p], ch, dead: !els[i].isConnected });
            }));
            // Шум (таймер, догрузка) — вернуть старые стили и снять ещё раз: что разошлось и само с собой, не в счёт.
            if (diffs.length) { await use('__old.css'); const C = await round(new Set(diffs.map((d) => d.i))); again = diffs.filter((d) => C[d.m][d.i][d.p] === A[d.m][d.i][d.p]); }
            return { n: els.length, diffs: again ?? [], ms: Math.round(performance.now() - t0) };
        }, { snapSrc: snap.toString() }).catch((e) => { failed++; noted.push(`${s.name}: ${e.message.split('\n')[0]}`); return null; });
        if (!res) continue;
        elements += res.n;
        for (const d of res.diffs) {
            const own = d.ch.filter(([n]) => !/^(width|height|block-size|inline-size|perspective-origin|transform-origin|inset|top|left|right|bottom|x|y|d)/.test(n));
            const key = d.el + ' | ' + (own.length ? own : d.ch).slice(0, 6).map(([n, a, b]) => `${n}: ${String(a).slice(0, 60)} → ${String(b).slice(0, 60)}`).join('; ');
            const f = found.get(key) ?? found.set(key, { own: own.length > 0, on: new Set() }).get(key); f.on.add(`${s.name}${phone ? '-ph' : '-pc'}`);
        }
        if (process.env.V) console.error(s.name, phone ? 'ph' : 'pc', res.n, res.diffs.length, `загрузка ${loaded - began} сверка ${res.ms}`);
    }
    await ctx.close().catch(() => {});
}
report(); await browser.close();
function report() {
const rows = [...found].sort((a, b) => b[1].own - a[1].own || b[1].on.size - a[1].on.size);
for (const [k, v] of rows.slice(0, +(process.env.N || 60))) console.log(`${v.own ? '' : '(размер) '}${k}\n      ${[...v.on].slice(0, 5).join(', ')}${v.on.size > 5 ? ` и ещё ${v.on.size - 5}` : ''}`);
noted.forEach((n) => console.log('!', n));
console.log(`экранов ${list.length} × 2, элементов ${elements}, отличий ${rows.length}, не открылось ${failed}`);
process.exitCode = rows.length || failed ? 1 : 0;
}
