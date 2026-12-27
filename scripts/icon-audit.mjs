// Сторож значков в кнопках (20.12.2026, владелец после перехода на SF Symbols: «иконки в кнопках абсолютно поехавшие, много где
// слишком мелкие и смещённые»): те же экраны, что у tap-audit, телефон 390 и ПК 1440. По каждому значку `.i` в кнопке — рамка
// чернил символа на экране (`use.getBBox()` через `getScreenCTM()`), кнопка-хозяин и её видимая рамка.
// Кнопка из одного значка: чернила к меньшей стороне кнопки (квадратный символ 0,4–0,6, мелкий — ×, шевроны, галка, плюс — от 0,3)
// и сдвиг центра чернил от центра кнопки (не больше 0,75 px). Значок рядом с текстом: большая сторона чернил к кеглю (0,85–1,5,
// мелкий 0,55–1,1). Виды транспорта, таб-бар и аватары — мимо.
// Запуск при своём сервере: PORT=8046 node scripts/icon-audit.mjs [--all] — с --all печатает и ровные двери (сводка по дверям).
const { chromium } = await import(process.env.PLAYWRIGHT || '/home/claude/tools/playwright/node_modules/playwright/index.mjs');
const port = process.env.PORT || '8017';
const all = process.argv.includes('--all');
const screens = [
    [3, 'crm', ['/', '/offers', '/offers?preset=deals', '/offers?peek=first&vid=table', '/work/deals/421', '/offers/2611134000', '/work/money', '/work/mail', '/work/chats', '/chats/9', '/settings', '/settings/users', '/account/notifications', '/search', '/search?q=газель']],
    [6, 'site', ['/offers', '/deals', '/deals/401', '/buyers', '/garage', '/account', '/account/money', '/chats', '/search', '/search?q=газ']],
    [3, 'park', ['/requests', '/']],
    [3, 'logistics', ['/']],
    [3, 'tasks', ['/']],
];
// PART=2/6 — своя доля экранов: доли гоняют рядом, иначе весь обход идёт минуты
const [part, parts] = (process.env.PART || '1/1').split('/').map(Number);
let at = 0;
for (const s of screens) s[2] = s[2].filter(() => at++ % parts === part - 1);
const widths = process.env.WIDTHS ? process.env.WIDTHS.split(',').map(Number) : [390, 1440];
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
const doors = new Map();
for (const width of widths) for (const [user, host, paths] of screens.filter((s) => s[2].length)) {
    const ctx = await browser.newContext({ viewport: { width, height: 844 }, deviceScaleFactor: 2, hasTouch: width < 768, isMobile: width < 768, serviceWorkers: 'block' });
    const page = await ctx.newPage();
    await page.goto(`http://xcar.localhost:${port}/dev/login/${user}`);
    for (const path of paths) {
        const base = host === 'site' ? `http://xcar.localhost:${port}` : `http://${host}.xcar.localhost:${port}`;
        await page.goto(base + path).catch(() => {});
        await page.waitForTimeout(1300);
        const rows = await page.evaluate(() => {
            const SMALL = /^i-(xmark|plus-s|checkmark-(s\d|semibold|checkmark)|chevron|arrow-(up|down|left)-(s\d|semibold|right-(s\d|semibold)|left-(s\d|semibold|and-arrow)|arrow|and-right)|line-3-horizontal-s)/;
            const out = [];
            for (const svg of document.querySelectorAll('svg.i')) {
                const use = svg.querySelector('use');
                const r = svg.getBoundingClientRect();
                if (!use || !r.width || r.top > innerHeight * 3 || r.bottom < 0) continue;
                if (svg.closest('dialog:not([open]), [hidden], template, .detail-blank, .tabbar, .avatar, .header-me, .car-links-btn, .search-field-x')) continue;
                if (svg.matches('.me-card-blank')) continue;
                const cs = getComputedStyle(svg);
                if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) === 0) continue;
                let bb;
                try { bb = use.getBBox(); } catch { continue; }
                if (!bb.width) continue;
                const m = use.getScreenCTM();
                const p1 = new DOMPoint(bb.x, bb.y).matrixTransform(m), p2 = new DOMPoint(bb.x + bb.width, bb.y + bb.height).matrixTransform(m);
                const ink = { x: Math.min(p1.x, p2.x), y: Math.min(p1.y, p2.y), w: Math.abs(p2.x - p1.x), h: Math.abs(p2.y - p1.y) };
                const id = (use.getAttribute('href') || '').replace(/^.*#/, '');
                // виды транспорта — силуэты своего размера (исключение словаря), не символ рядом с текстом
                if (/^i-(car-profile|truck|van|trailer|bulldozer|motorcycle|question-mark)/.test(id)) continue;
                const btn = svg.closest('a, button, [role="button"], summary, label');
                if (!btn) continue;
                if (btn.matches('label') && !btn.matches('[role="button"]') && btn.querySelector('input, textarea')) continue;
                const text = [...btn.childNodes].map((n) => n.nodeType === 3 ? n.textContent : (n.matches?.('.badge, [data-badge], .sr-only, .tab-mark') ? '' : n.textContent)).join('').replace(/\s+/g, '').trim();
                const b = btn.getBoundingClientRect();
                // кнопка из одного значка: без текста и других видимых значков; уже 24 — значок в строке текста (связи у названия)
                const only = text === '' && btn.querySelectorAll('svg.i').length === 1 && Math.min(b.width, b.height) >= 24 && b.width < b.height * 1.6;
                const cls = (btn.className?.baseVal ?? btn.className ?? '').toString().split(/\s+/).filter((c) => /^[a-z]+(-[a-z0-9]+)*$/.test(c) && !/^(flex|items|justify|gap|text|font|block|inline|relative|absolute|truncate|shrink|grow|hidden|contents|nums|rounded|border|cursor|select|transition|whitespace|leading|overflow|size|w|h|p|px|py|m|mx|my|ml|mr|mt|mb|bg|order|min|max|sm|md|lg)$/.test(c.split('-')[0]) && !/^(size|w|h|p[xytblr]?|m[xytblr]?|min|max|order|bg|z)-/.test(c)).slice(0, 2).join('.');
                const door = btn.tagName.toLowerCase() + (cls ? '.' + cls : '');
                const small = SMALL.test(id);
                const row = { door, id, only, small, w: b.width, h: b.height, inkW: ink.w, inkH: ink.h, box: r.width };
                if (only) {
                    // больше 44 значок не растёт (свайп строки, большая карточка): доля — от 44
                    row.ratio = Math.max(ink.w, ink.h) / Math.min(b.width, b.height, 44);
                    row.dx = (ink.x + ink.w / 2) - (b.x + b.width / 2);
                    row.dy = (ink.y + ink.h / 2) - (b.y + b.height / 2);
                    const bs = getComputedStyle(btn);
                    const bg = bs.backgroundColor;
                    row.plate = !(bg === 'rgba(0, 0, 0, 0)' || bg === 'transparent') || bs.boxShadow !== 'none' || !!btn.parentElement?.closest('.bar-group, .header-glass');
                    // плашка с одной кнопкой — ровный круг, как «×» рядом (27.12.2026: поля капсулы делали её овалом 48×44)
                    const pl = btn.closest('.bar-group'), pr = pl?.getBoundingClientRect();
                    if (pl && [...pl.querySelectorAll('.bar-btn')].filter((e) => e.offsetWidth).length === 1 && Math.abs(pr.width - pr.height) > 0.75) row.oval = `${pr.width.toFixed(1)}×${pr.height.toFixed(1)}`;
                } else {
                    row.font = parseFloat(getComputedStyle(svg.parentElement).fontSize);
                    row.ratio = Math.max(ink.w, ink.h) / row.font;
                }
                out.push(row);
            }
            return out;
        });
        for (const row of rows) {
            const key = `${row.only ? 'значок' : 'с текстом'}\t${row.door}`;
            const d = doors.get(key) ?? { n: 0, rows: [], where: new Set(), flags: [] };
            d.n++; d.rows.push(row); d.where.add(`${width} ${host}${path}`);
            const bad = [];
            if (row.only) {
                const lo = row.small ? 0.3 : 0.4, hi = row.small ? 0.45 : 0.62;
                if (row.ratio < lo) bad.push(`мелко ${row.ratio.toFixed(2)}`);
                if (row.ratio > hi) bad.push(`крупно ${row.ratio.toFixed(2)}`);
                if (row.oval) bad.push(`овал ${row.oval}`);
                if (Math.hypot(row.dx, row.dy) > 0.75) bad.push(`сдвиг ${row.dx.toFixed(1)},${row.dy.toFixed(1)}`);
            } else if (row.small ? row.ratio < 0.55 || row.ratio > 1.1 : row.ratio < 0.85 || row.ratio > 1.6) bad.push(`к кеглю ${row.ratio.toFixed(2)}`);
            if (bad.length) d.flags.push(`${row.id} ${bad.join(' ')} (${Math.round(row.w)}×${Math.round(row.h)}, поле ${Math.round(row.box)}) ${width} ${host}${path}`);
            doors.set(key, d);
        }
    }
    await ctx.close();
}
await browser.close();
let flagged = 0;
for (const [key, d] of [...doors].sort((a, b) => b[1].flags.length - a[1].flags.length || b[1].n - a[1].n)) {
    const rs = d.rows.map((r) => r.ratio).sort((a, b) => a - b);
    const sizes = [...new Set(d.rows.map((r) => `${Math.round(r.w)}×${Math.round(r.h)}/${Math.round(r.box)}`))].slice(0, 4).join(' ');
    const plate = d.rows[0].only ? (d.rows.every((r) => r.plate) ? ' плашка' : d.rows.some((r) => r.plate) ? ' плашка не везде' : ' без плашки') : '';
    if (!d.flags.length && !all) continue;
    console.log(`${key}\t${d.n}\tдоля ${rs[0].toFixed(2)}…${rs[rs.length - 1].toFixed(2)}\t${sizes}${plate}`);
    const uniq = [...new Set(d.flags.map((f) => f.replace(/ \d+ \S+$/, '')))];
    for (const f of uniq.slice(0, all ? 3 : 8)) console.log(`    ${f}`);
    if (uniq.length > 8 && !all) console.log(`    … ещё ${uniq.length - 8}`);
    flagged += d.flags.length;
}
console.log(flagged ? `флагов: ${flagged}` : 'значки в кнопках ровные');
