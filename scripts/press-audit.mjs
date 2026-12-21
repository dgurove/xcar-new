// Сторож наведения и нажатия кнопок (21.12.2026, владелец по «Сделке», «дырявой» при наведении: «нормальная одна дверь стиля у
// кнопок»). Состояние кнопки — вуаль двери `press-veil` поверх её фона (`background-image`), фон (`background-color`) не меняется.
// Скрипт обходит экраны CRM, сайта, парковки и Tasks на ПК 1440 и телефоне 390, в светлой и тёмной теме, у каждой видимой кнопки
// включает :hover и :active (CDP `CSS.forcePseudoState`) и печатает те, у которых сменился фон, а не легла вуаль; у глухой ещё и
// «просвечивает», если фон стал прозрачнее. Строки списков, таблиц, пункты меню и календарь — подсветкой строки, мимо.
// Запуск при своём сервере: PORT=8047 node scripts/press-audit.mjs [crm|site|park|tasks]. Пусто — всё одной дверью.
const { chromium } = await import(process.env.PLAYWRIGHT || '/home/claude/tools/playwright/node_modules/playwright/index.mjs');
const port = process.env.PORT || '8017';
const only = process.argv[2];
const screens = [
    [3, 'crm', ['/', '/offers', '/offers?preset=deals', '/offers/2611134000', '/work/money', '/work/mail', '/work/chats', '/settings', '/settings/users', '/account/notifications', '/search?q=газель']],
    [6, 'site', ['/offers', '/deals', '/buyers', '/garage', '/account', '/account/money', '/chats', '/search?q=газ']],
    [3, 'park', ['/requests', '/']],
    [3, 'tasks', ['/']],
].filter(([, host]) => !only || host === only);
// Не кнопки, а строки: у них подсветка строки фоном, своя.
const ROWS = '.row, .menu-item, tr, .search-link, .search-all, .chat-row, .inbox-row, .combobox-option, .segment *, .car-field-hint, .bid-line-main, .row-danger, .activity-day, .parsing-pick, .recipients-option, .deal-menu button, .tab, .tabbar *, .card, .card a, .stat, .table *, .list-cap-act, .letters-act, .msg-quote, calendar-month, calendar-date, .date-cal *';
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
const found = new Map();
for (const [user, host, paths] of screens) {
    for (const [w, h] of [[1440, 900], [390, 844]]) {
        for (const theme of ['light', 'dark']) {
            const ctx = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w < 500, serviceWorkers: 'block' });
            await ctx.addCookies([{ name: 'theme', value: theme, domain: '.xcar.localhost', path: '/' }]);
            const page = await ctx.newPage();
            const cdp = await ctx.newCDPSession(page);
            await cdp.send('DOM.enable'); await cdp.send('CSS.enable');
            await page.goto(`http://xcar.localhost:${port}/dev/login/${user}`);
            for (const path of paths) {
                const base = host === 'site' ? `http://xcar.localhost:${port}` : `http://${host}.xcar.localhost:${port}`;
                await page.goto(base + path).catch(() => {});
                await page.waitForTimeout(1200);
                const n = await page.evaluate((rows) => {
                    document.querySelectorAll('[data-pa]').forEach((el) => el.removeAttribute('data-pa'));
                    let i = 0;
                    for (const el of document.querySelectorAll('a[href], button, label, summary, [role="button"]')) {
                        if (el.closest(rows) || el.closest('dialog:not([open]), [hidden]') || el.disabled) continue;
                        const r = el.getBoundingClientRect();
                        if (!r.width || !r.height || r.bottom < 0 || r.top > innerHeight) continue;
                        const s = getComputedStyle(el);
                        // Кнопка — то, у чего есть своя форма: заливка или скругление; ссылки текстом мимо.
                        const filled = s.backgroundColor !== 'rgba(0, 0, 0, 0)' || s.backgroundImage !== 'none' || s.boxShadow !== 'none';
                        if (!filled && parseFloat(s.borderRadius) < 8) continue;
                        el.dataset.pa = String(i++);
                        if (i >= 160) break;
                    }
                    return i;
                }, ROWS);
                if (!n) continue;
                const { root } = await cdp.send('DOM.getDocument', { depth: 0 });
                const { nodeIds } = await cdp.send('DOM.querySelectorAll', { nodeId: root.nodeId, selector: '[data-pa]' });
                const read = () => page.evaluate(() => [...document.querySelectorAll('[data-pa]')].map((el) => {
                    const s = getComputedStyle(el);
                    return [el.dataset.pa, s.backgroundColor, s.backgroundImage];
                }));
                const rest = Object.fromEntries((await read()).map(([k, c, img]) => [k, [c, img]]));
                for (const state of ['hover', 'active']) {
                    for (const nodeId of nodeIds) await cdp.send('CSS.forcePseudoState', { nodeId, forcedPseudoClasses: [state] });
                    // Наведение у нас только за @media (hover: hover): на телефоне смотрим одно нажатие.
                    if (!(state === 'hover' && w < 500)) {
                        for (const [k, c] of await read()) {
                            const [c0] = rest[k];
                            if (c === c0) continue;
                            const info = await page.evaluate((k) => {
                                const el = document.querySelector(`[data-pa="${k}"]`);
                                return `${el.tagName.toLowerCase()}.${[...el.classList].slice(0, 4).join('.')} «${(el.innerText || el.getAttribute('aria-label') || '').trim().slice(0, 24)}»`;
                            }, k);
                            const alpha = (x) => { const m = x.match(/rgba?\(([^)]+)\)/); return m ? (m[1].split(',')[3] === undefined ? 1 : parseFloat(m[1].split(',')[3])) : 1; };
                            const holey = alpha(c0) === 1 && alpha(c) < 1 ? ' ПРОСВЕЧИВАЕТ' : '';
                            const key = `${host} ${info} :${state}${holey}`;
                            if (!found.has(key)) found.set(key, `${theme} ${w} ${path}: ${c0} → ${c}`);
                        }
                    }
                    for (const nodeId of nodeIds) await cdp.send('CSS.forcePseudoState', { nodeId, forcedPseudoClasses: [] });
                }
            }
            await ctx.close();
        }
    }
}
await browser.close();
for (const [k, v] of found) console.log(`${k}\n    ${v}`);
