// Страховка вида при правке стилей: снимки экранов всех приложений (две темы, ПК 1440 и телефон 390) в папку и сравнение
// с эталоном попиксельно. Анимации и каретка выключены, время на экране может сдвинуть пару пикселей — смотреть картинку разницы.
//   PORT=8052 node scripts/style-shots.mjs shoot <папка>            — снять
//   node scripts/style-shots.mjs diff <эталон> <новое> [<разница>]   — сравнить: процент и картинки разницы
// Пусто в выводе diff — всё совпало.
const { chromium } = await import(process.env.PLAYWRIGHT || '/home/claude/tools/playwright/node_modules/playwright/index.mjs');
import { mkdirSync, readdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';

const [mode, a, b, c] = process.argv.slice(2);
const port = process.env.PORT || '8052';
const site = `http://xcar.localhost:${port}`;
const host = (h) => (h === 'site' ? site : `http://${h}.xcar.localhost:${port}`);

// [пользователь, хост, адрес, имя, действие перед снимком]
const SCREENS = [
    [3, 'crm', '/', 'crm-tasks'],
    [3, 'crm', '/offers', 'crm-offers'],
    [3, 'crm', '/offers?peek=filter', 'crm-filter'],
    [3, 'crm', '/offers?preset=deals', 'crm-deals'],
    [3, 'crm', '/offers?preset=deals&vid=grid', 'crm-deals-grid'],
    [3, 'crm', '/offers/2611134000', 'crm-deal-page'],
    [3, 'crm', '/offers/2611134000', 'crm-deal-sheet', async (p) => p.locator('.action-bar button:has-text("Сделка")').first().click({ timeout: 3000 })],
    [3, 'crm', '/offers/2611144072', 'crm-draft'],
    [3, 'crm', '/offers/2611144059', 'crm-open'],
    [3, 'crm', '/offers?peek=2611134000', 'crm-window'],
    [3, 'crm', '/work/mail', 'crm-mail'],
    [3, 'crm', '/work/chats', 'crm-chats'],
    [3, 'crm', '/work/chats/133', 'crm-chat'],
    [3, 'crm', '/work/money', 'crm-money'],
    [3, 'crm', '/settings', 'crm-settings'],
    [3, 'crm', '/settings/users', 'crm-users'],
    [3, 'crm', '/account/notifications', 'crm-notices'],
    [3, 'crm', '/search?q=газель', 'crm-search'],
    [6, 'site', '/offers', 'site-catalog'],
    [6, 'site', '/offers?vid=grid', 'site-catalog-grid'],
    [6, 'site', '/deals', 'site-deals'],
    [6, 'site', '/deals/398', 'site-deal'],
    [6, 'site', '/buyers', 'site-buyers'],
    [6, 'site', '/garage', 'site-garage'],
    [6, 'site', '/account', 'site-account'],
    [6, 'site', '/account/money', 'site-money'],
    [6, 'site', '/chats', 'site-chats'],
    [6, 'site', '/search?q=газ', 'site-search'],
    [3, 'park', '/', 'park-home'],
    [3, 'park', '/requests', 'park-requests'],
    [3, 'park', '/vehicles/757', 'park-vehicle'],
    [3, 'logistics', '/', 'logistics-home'],
    [3, 'logistics', '/transports/412', 'logistics-transport'],
    [3, 'tasks', '/', 'tasks-home'],
    [3, 'pay', '/', 'pay-home'],
];
const SIZES = [['pc', 1440, 900], ['ph', 390, 844]];
const THEMES = ['light', 'dark'];
const CALM = `*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important}`;

async function shoot(dir) {
    mkdirSync(dir, { recursive: true });
    const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
    for (const [size, w, h] of SIZES) for (const theme of THEMES) {
        const ctx = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: w < 500, isMobile: w < 500, deviceScaleFactor: 1, serviceWorkers: 'block' });
        await ctx.addCookies([{ name: 'theme', value: theme, domain: '.xcar.localhost', path: '/' }]);
        const page = await ctx.newPage();
        let user = 0;
        for (const [u, hst, path, name, act] of SCREENS) {
            if (u !== user) { await page.goto(`${site}/dev/login/${u}`); user = u; }
            try {
                await page.goto(host(hst) + path, { waitUntil: 'networkidle', timeout: 20000 });
            } catch { /* живые соединения — снимаем как есть */ }
            await page.addStyleTag({ content: CALM }).catch(() => {});
            await page.waitForTimeout(700);
            // Окна, что всплывают сами (вопрос «Ждут ответа» раз в день, вводные), — не вид, а случай: закрыть.
            await page.evaluate(() => document.querySelectorAll('dialog[open]').forEach((d) => { try { d.close(); } catch {} })).catch(() => {});
            if (act) { try { await act(page); await page.waitForTimeout(900); } catch { /* нет кнопки — снимок без действия */ } }
            await page.screenshot({ path: `${dir}/${name}-${size}-${theme}.png` }).catch((e) => console.log('ошибка', name, e.message));
        }
        await ctx.close();
    }
    await browser.close();
}

async function diff(base, next, out) {
    out = out || `${next}-diff`;
    mkdirSync(out, { recursive: true });
    const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
    const page = await browser.newPage();
    await page.setContent('<canvas id=a></canvas>');
    const rows = [];
    for (const f of readdirSync(base).filter((x) => x.endsWith('.png'))) {
        if (!existsSync(`${next}/${f}`)) { rows.push([f, 'нет нового']); continue; }
        const A = readFileSync(`${base}/${f}`).toString('base64'), B = readFileSync(`${next}/${f}`).toString('base64');
        if (A === B) continue;
        const r = await page.evaluate(async ([A, B]) => {
            const load = (s) => new Promise((ok) => { const i = new Image(); i.onload = () => ok(i); i.src = 'data:image/png;base64,' + s; });
            const [ia, ib] = await Promise.all([load(A), load(B)]);
            const w = Math.max(ia.width, ib.width), h = Math.max(ia.height, ib.height);
            const cv = (img) => { const c = new OffscreenCanvas(w, h); const x = c.getContext('2d'); x.drawImage(img, 0, 0); return x.getImageData(0, 0, w, h); };
            const da = cv(ia), db = cv(ib);
            const o = new OffscreenCanvas(w, h), ox = o.getContext('2d'); ox.drawImage(ib, 0, 0); ox.fillStyle = 'rgba(255,255,255,.75)'; ox.fillRect(0, 0, w, h);
            const od = ox.getImageData(0, 0, w, h);
            let n = 0;
            for (let i = 0; i < da.data.length; i += 4) {
                const d = Math.abs(da.data[i] - db.data[i]) + Math.abs(da.data[i + 1] - db.data[i + 1]) + Math.abs(da.data[i + 2] - db.data[i + 2]);
                if (d > 24) { n++; od.data[i] = 255; od.data[i + 1] = 0; od.data[i + 2] = 0; od.data[i + 3] = 255; }
            }
            if (!n) return [0, null];
            ox.putImageData(od, 0, 0);
            const blob = await o.convertToBlob();
            const buf = new Uint8Array(await blob.arrayBuffer());
            let s = ''; for (let i = 0; i < buf.length; i += 0x8000) s += String.fromCharCode(...buf.subarray(i, i + 0x8000));
            return [n / (w * h), btoa(s)];
        }, [A, B]);
        if (!r[0]) continue;
        writeFileSync(`${out}/${f}`, Buffer.from(r[1], 'base64'));
        rows.push([f, (r[0] * 100).toFixed(2) + ' %']);
    }
    await browser.close();
    rows.sort((x, y) => parseFloat(y[1]) - parseFloat(x[1]));
    for (const [f, v] of rows) console.log(v.padStart(8), f);
}

if (mode === 'shoot') await shoot(a);
else if (mode === 'diff') await diff(a, b, c);
else console.log('shoot <папка> | diff <эталон> <новое> [<разница>]');
