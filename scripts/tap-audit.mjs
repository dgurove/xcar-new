// Сторож зоны касания (16.12.2026, Apple HIG: «a button needs a hit region of at least 44x44 pt», видимое — не меньше 28): телефон 390,
// экраны CRM, сайта, парковки и Tasks; печатает нажимаемое меньше 44 по одной из сторон с учётом невидимой зоны `::after`
// (дверь `tap-target` в base/doors.css) и `::before` с отрицательным полем. Ссылки внутри абзаца и пузыря (телефон, почта в тексте) — мимо.
// Запуск при своём сервере: PORT=8046 node scripts/tap-audit.mjs. Пусто — всё нажимается пальцем.
const { chromium, devices } = await import(process.env.PLAYWRIGHT || '/home/claude/tools/playwright/node_modules/playwright/index.mjs');
const port = process.env.PORT || '8017';
const screens = [
    [3, 'crm', ['/', '/offers', '/offers?preset=deals', '/work/deals/421', '/offers/2611134000', '/work/money', '/work/mail', '/work/chats', '/chats/9', '/settings', '/settings/users', '/account/notifications', '/search', '/search?q=газель']],
    [6, 'site', ['/offers', '/deals', '/deals/401', '/buyers', '/garage', '/account', '/account/money', '/chats', '/search', '/search?q=газ']],
    [3, 'park', ['/requests', '/']],
    [3, 'logistics', ['/']],
    [3, 'tasks', ['/']],
];
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
const found = new Map();
for (const [user, host, paths] of screens) {
    const ctx = await browser.newContext({ ...devices['iPhone 14'], viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    const page = await ctx.newPage();
    await page.goto(`http://xcar.localhost:${port}/dev/login/${user}`);
    for (const path of paths) {
        const base = host === 'site' ? `http://xcar.localhost:${port}` : `http://${host}.xcar.localhost:${port}`;
        await page.goto(base + path).catch(() => {});
        await page.waitForTimeout(1300);
        await page.evaluate(() => document.querySelectorAll('dialog[open]').forEach((d) => { try { d.close(); } catch {} }));
        const small = await page.evaluate(() => {
            const zone = (el, r, pseudo) => {
                const s = getComputedStyle(el, pseudo);
                if (s.content === 'none' || s.position !== 'absolute') return null;
                const w = parseFloat(s.width), h = parseFloat(s.height);
                if (w && h) return [w, h];
                const t = parseFloat(s.top) || 0, l = parseFloat(s.left) || 0, rr = parseFloat(s.right) || 0, b = parseFloat(s.bottom) || 0;
                return t < 0 || l < 0 ? [r.width - l - rr, r.height - t - b] : null;
            };
            const out = [];
            for (const el of document.querySelectorAll('a, button, [role="button"], summary, label:has(input)')) {
                const r = el.getBoundingClientRect(), cs = getComputedStyle(el);
                if (!r.width || !r.height || cs.visibility === 'hidden' || r.top > innerHeight * 3) continue;
                if (el.closest('dialog:not([open]), [hidden], template')) continue;
                if (cs.display === 'inline' && el.closest('p, .msg-bubble, .msg-text, .fact, .row-sub, .cell-sub')) continue;
                // Ссылка-название строки списка — нажимается вся строка (`data-detail-key`, `.row` от 44); текстовые действия (номер,
                // телефон, почта, копирование) — размером текста, как в iOS. Кнопки внутри строки проверяются как все.
                const row = el.closest('[data-detail-key], .row, tr');
                // Логотип вендора в капсуле номера — подсказка, площадка капсулы целиком у копирования номера (16.12.2026).
                if (el.matches('.tel, .mail, .vincode, .copy-text, .pill > .vendor-tip') || (el.matches('.row-link, .cell-title a, .row-title a') && row?.getBoundingClientRect().height >= 44)) continue;
                // Своё поле с отрицательным краем (`tap-row`, заголовки пачек и шагов) — рамка уже с ним.
                const [w, h] = [zone(el, r, '::after'), zone(el, r, '::before')].filter(Boolean).reduce((m, z) => [Math.max(m[0], z[0]), Math.max(m[1], z[1])], [r.width, r.height]);
                if (w >= 44 && h >= 44) continue;
                const cls = (el.className?.baseVal ?? el.className ?? '').toString().split(/\s+/).filter((c) => /^[a-z]+(-[a-z0-9]+)*$/.test(c) && !/^(flex|items|justify|gap|text|font|block|inline|relative|absolute|truncate|shrink|grow|hidden|contents|nums|rounded|border|cursor|select|transition|whitespace|leading|overflow)/.test(c)).slice(0, 3).join('.');
                out.push([el.tagName.toLowerCase() + (cls ? '.' + cls : ''), Math.round(w), Math.round(h), (el.textContent || el.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim().slice(0, 24)]);
            }
            return out;
        });
        for (const [key, w, h, text] of small) {
            const v = found.get(key) ?? { n: 0, w, h, text, where: new Set() };
            v.n++; v.w = Math.min(v.w, w); v.h = Math.min(v.h, h); v.where.add(host + path);
            found.set(key, v);
        }
    }
    await ctx.close();
}
await browser.close();
for (const [key, v] of [...found].sort((a, b) => b[1].n - a[1].n)) console.log(`${v.n}\t${v.w}×${v.h}\t${key}\t«${v.text}»\t${[...v.where].slice(0, 3).join(' ')}`);
console.log(found.size ? `меньше 44: ${found.size} видов` : 'всё нажимаемое — от 44');
