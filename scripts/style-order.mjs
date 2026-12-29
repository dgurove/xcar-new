// Порядок правил после перестановок и слияний: два готовых CSS, старый и новый. Каждое правило раскладывается на «селектор +
// свойство», и печатается:
// - что пропало, появилось или сменило значение (то же свойство того же селектора ниже по файлу — прежнее не в счёт);
// - пары равной силы с общим свойством, которые могут встретиться на одном элементе и поменялись местами: выигрывает теперь другое.
// Пусто — браузер решит то же самое на любом экране и в любом состоянии, даже где `style-same.mjs` не был.
//   node scripts/style-order.mjs <старый.css | папка> <новый.css | папка>
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';

const postcss = createRequire(import.meta.url)('postcss');
const ROOT = new URL('..', import.meta.url).pathname;
const [from, to] = process.argv.slice(2);
const list = postcss.list.comma;

const walk = (dir, re, out = []) => { for (const f of readdirSync(dir, { withFileTypes: true })) { const p = join(dir, f.name); if (f.isDirectory()) walk(p, re, out); else if (re.test(f.name)) out.push(p); } return out; };
const read = (f) => readFileSync(f, 'utf8');

/** Первое свойство целиком задаёт второе: то же самое или краткая запись. */
const whole = (a, b) => a === b || (/^(padding|margin|inset|overflow|background|gap|border|flex|outline|transition|animation|grid-area)$/.test(a) && b.startsWith(`${a}-`) && !/^(border-(radius|image|collapse|spacing)|border-.*-radius|background-blend|flex-(wrap|direction|flow))/.test(b)) || (a === 'inset' && /^(top|right|bottom|left)$/.test(b));

/** Готовый CSS строками «слой, условие, селектор, свойство»; `at` — место. Одно и то же дважды — остаётся нижнее. */
function atoms(css) {
    const last = new Map(); let at = 0;
    const go = (node, layer, ctx, parent) => {
        for (const c of node.nodes ?? []) {
            if (c.type === 'atrule' && c.nodes) {
                if (c.name === 'layer') go(c, c.params, ctx, parent);
                else if (/^(media|supports|container)$/.test(c.name)) go(c, layer, [...ctx, `${c.name} ${c.params.replace(/\s+/g, '')}`], parent);
                else if (/keyframes|font-face|property/.test(c.name)) { const k = `@${c.name} ${c.params}`; last.set(k, { k, value: c.toString().replace(/\s+/g, ''), at: at++ }); }
            }
            if (c.type !== 'rule') continue;
            const own = list(c.selector).flatMap((s) => parent ? parent.map((p) => (s.includes('&') ? s.replaceAll('&', p) : `${p} ${s}`)) : [s]).map((s) => s.replace(/\s+/g, ' ').replace(/ ?([>+~]) ?/g, '$1').replace(/(?<!:):(before|after)\b/g, '::$1'));
            const values = new Map(); // запасное значение в том же правиле — вместе с основным
            for (const d of c.nodes) if (d.type === 'decl') { const k = d.prop + (d.important ? '!' : ''); values.set(k, [values.get(k), d.value.replace(/\s+/g, ' ')].filter(Boolean).join(' | ')); }
            for (const [prop, value] of values) { at++; for (const sel of own) { const k = [layer, ctx.join(' '), sel, prop].join(' § '); last.set(k, { k, layer, ctx: ctx.join(' '), conds: ctx, sel, prop, value, at }); } }
            go(c, layer, ctx, own);
        }
    };
    go(postcss.parse(css), '', [], null);
    // Перебитое ниже тем же селектором без условия (или с частью его условий) не выигрывает никогда — это не свойство, а мусор
    const same = Map.groupBy([...last.values()].filter((x) => x.sel), (x) => `${x.layer} § ${x.sel}`);
    for (const xs of same.values()) for (const x of xs) {
        if (xs.some((y) => y !== x && y.at > x.at && y.prop.endsWith('!') >= x.prop.endsWith('!') && y.conds.every((c) => x.conds.includes(c)) && whole(y.prop.replace('!', ''), x.prop.replace('!', '')))) last.delete(x.k);
    }
    return last;
}

// Сила селектора числом
const inner = String.raw`((?:[^()]|\((?:[^()]|\([^()]*\))*\))*)`;
const powers = new Map();
function power(sel) {
    if (powers.has(sel)) return powers.get(sel);
    let s = sel.replace(new RegExp(`:where\\(${inner}\\)`, 'g'), '');
    for (let i = 0; i < 4; i++) s = s.replace(new RegExp(`:(?:is|not|has)\\(${inner}\\)`, 'g'), (_, q) => ` ${list(q).sort((a, b) => power(b) - power(a))[0] ?? ''} `);
    s = s.replace(/\\./g, '_');
    const n = (re) => (s.match(re) ?? []).length;
    const p = n(/#[\w-]+/g) * 1e4 + n(/\.[\w-]+|\[[^\]]*\]|(?<!:):(?!:)(?!before|after)[\w-]+(\([^)]*\))?/g) * 100 + n(/(^|[\s>+~(])[a-z][\w-]*|::[\w-]+/g);
    powers.set(sel, p);
    return p;
}
/** Последний кусок селектора — сам элемент. */
function subject(s) {
    let depth = 0, i = s.length - 1;
    for (; i >= 0; i--) { const c = s[i]; if (c === ')' || c === ']') depth++; else if (c === '(' || c === '[') depth--; else if (!depth && /[\s>+~]/.test(c)) break; }
    let e = s.slice(i + 1), was;
    do { was = e; e = e.replace(/:(not|has|is|where)\([^()]*\)/g, ''); } while (was !== e);
    return e;
}

/** `tr:not(.a)` и `tr.a` — разные элементы. */
const denied = (s) => { let i = s.length - 1, d = 0; for (; i >= 0; i--) { if (s[i] === ')') d++; else if (s[i] === '(') d--; else if (!d && /[\s>+~]/.test(s[i])) break; } return [...s.slice(i + 1).matchAll(/:not\(([^()]*)\)/g)].flatMap((m) => list(m[1])).filter((x) => /^\.[\w-]+$/.test(x)); };
const wears = (s, c) => new RegExp(`\\${c}(?![\\w-])`).test(subject(s));
const apart = (a, b) => denied(a).some((c) => wears(b, c)) || denied(b).some((c) => wears(a, c));

const PARTS = {
    inset: ['top', 'left', 'right', 'bottom', 'inset-inline', 'inset-block'], 'inset-inline': ['left', 'right', 'inset-inline-start', 'inset-inline-end'], 'inset-block': ['top', 'bottom'], font: ['line-height'], flex: ['flex-grow'],
    'place-items': ['align-items', 'justify-items'], gap: ['row-gap', 'column-gap'], 'padding-inline': ['padding-left', 'padding-right'], 'padding-block': ['padding-top', 'padding-bottom'],
    'margin-inline': ['margin-left', 'margin-right'], 'margin-block': ['margin-top', 'margin-bottom'], 'grid-area': ['grid-row', 'grid-column'], 'border-inline': ['border-left', 'border-right'],
    'inset-inline-end': ['right'], 'inset-inline-start': ['left'],
};
const covers = (a, b) => a === b || (!a.startsWith('--') && !b.startsWith('--') && (a.startsWith(`${b}-`) || b.startsWith(`${a}-`) || PARTS[a]?.includes(b) || PARTS[b]?.includes(a)));

/** Какие классы бывают на одном элементе: шаблоны (и `class=`, переданный компоненту), скрипты, PHP. */
function neighbours(known) {
    const sets = [], tags = new Map(), views = `${ROOT}resources/views`;
    const tokens = (s) => [...s.matchAll(/(?<![\w-])-?[a-zA-Z_][\w-]*/g)].filter((m) => known.has(m[0]) || (m[0].endsWith('-') && /^(\{\{|'\s*\.|"\s*\.|\$\{|\{\$)/.test(s.slice(m.index + m[0].length)))).map((m) => m[0]);
    const onlyClasses = (s) => s.trim().split(/\s+/).every((x) => known.has(x) || /^[a-z-]+[:[(/!-]|^(flex|grid|block|hidden|inline|relative|absolute|truncate|contents|grow|w-|h-|shrink)/.test(x));
    const literals = (s) => [...s.matchAll(/'([^'\n]*)'|"([^"\n]*)"/g)].map((m) => m[1] ?? m[2]).filter(onlyClasses).flatMap(tokens);
    const attr = (s) => [/(?:^|\s):?[\w:-]*class="([^"]*)"/g, /@class\(([\s\S]*?\])\)/g, /'class'\s*=>\s*([^\]]*)/g, /->class\(([\s\S]*?)\)\s*\}\}/g].flatMap((re) => [...s.matchAll(re)].map((m) => m[1])).join(' ');
    const tag = /<([a-zA-Z][\w.:-]*)((?:(?![=-]>)[^<>"']|"[^"]*"|'[^']*'|->|=>|@class\([\s\S]*?\]\))*)>/g;
    for (const f of walk(views, /\.php$/)) {
        const s = read(f).replace(/\{\{--[\s\S]*?--\}\}/g, ''); const own = [];
        const php = literals((s.match(/@php[\s\S]*?@endphp/g) ?? []).join('\n') + (s.match(/@props\(\[[\s\S]*?\]\)/)?.[0] ?? ''));
        for (const m of s.matchAll(tag)) {
            const c = attr(m[2]); const set = new Set(tokens(c));
            if (/\$(?!attributes)\w+/.test(c)) php.forEach((t) => set.add(t));
            own.push([m[1], set, m[2].includes('$attributes')]);
        }
        tags.set(f.slice(views.length + 1).replace('.blade.php', '').replaceAll('/', '.'), own);
    }
    const roots = (n) => (tags.get(`components.${n}`) ?? tags.get(`components.${n}.index`) ?? []).filter((t) => t[2]);
    for (const own of tags.values()) for (const [name, set] of own) {
        const all = new Set(set);
        if (name.startsWith('x-')) for (const queue = [name.slice(2)], seen = new Set(); queue.length;) {
            const n = queue.pop(); if (seen.has(n)) continue; seen.add(n);
            for (const [t, s] of roots(n)) { s.forEach((x) => all.add(x)); if (t.startsWith('x-')) queue.push(t.slice(2)); }
        }
        sets.push(all);
    }
    for (const f of [...walk(`${ROOT}resources/js`, /\.js$/), ...walk(`${ROOT}app`, /\.php$/)]) {
        const s = read(f);
        for (const m of s.matchAll(/'([^'\n]{2,300})'|"([^"\n]{2,300})"/g)) { const t = m[1] ?? m[2]; if (onlyClasses(t)) sets.push(new Set(tokens(t))); }
        if (f.endsWith('.js')) for (const m of s.matchAll(/class="([^"]*)"/g)) sets.push(new Set(tokens(m[1])));
    }
    const at = new Map(); sets.forEach((s, i) => s.forEach((t) => (at.get(t) ?? at.set(t, new Set()).get(t)).add(i)));
    const heads = [...at.keys()].filter((k) => k.endsWith('-') && k.length > 2), full = new Map(), memo = new Map();
    const places = (c) => full.get(c) ?? full.set(c, new Set([...(at.get(c) ?? []), ...heads.filter((h) => c.startsWith(h)).flatMap((h) => [...at.get(h)])])).get(c);
    const classes = (s) => [...s.matchAll(/\.((?:\\.|[\w-])+)/g)].map((m) => m[1]).filter((c) => !/^(is-|has-|dark$)/.test(c));
    // Состояния (`is-`, `has-`) ставят скрипты кому угодно — по ним не судим. Класс, которого нигде не видно, — «может быть».
    return (a, b) => {
        const key = `${a}|${b}`; if (memo.has(key)) return memo.get(key);
        const ta = a.match(/^[a-z][\w-]*/)?.[0], tb = b.match(/^[a-z][\w-]*/)?.[0];
        let ok = !(ta && tb && ta !== tb);
        if (ok) { let s = null; for (const c of new Set([...classes(a), ...classes(b)])) { const p = places(c); if (!p.size) continue; s = s ? new Set([...p].filter((x) => s.has(x))) : p; if (!s.size) { ok = false; break; } } }
        memo.set(key, ok); return ok;
    };
}

let bad = 0;
const files = statSync(from).isDirectory() ? readdirSync(from).filter((f) => f.endsWith('.css') && existsSync(join(to, f))).map((f) => [f, join(from, f), join(to, f)]) : [['', from, to]];
const loaded = files.map(([n, a, b]) => [n, atoms(read(a)), atoms(read(b))]);
const known = new Set(loaded.flatMap(([, a, b]) => [...a.values(), ...b.values()]).flatMap((x) => [...(x.sel ?? '').matchAll(/\.([\w-]+)/g)].map((m) => m[1])));
const meet = neighbours(known);
const told = new Set();
for (const [name, A, B] of loaded) {
    const lines = [];
    const say = (s) => { bad++; if (!told.has(s)) { told.add(s); lines.push(s); } };
    for (const [k, x] of A) if (!B.has(k)) say(`− ${k}: ${x.value.slice(0, 60)}`); else if (B.get(k).value !== x.value) say(`≠ ${k}: ${x.value.slice(0, 60)} → ${B.get(k).value.slice(0, 60)}`);
    for (const [k, x] of B) if (!A.has(k)) say(`+ ${k}: ${x.value.slice(0, 60)}`);
    // Перевёрнутые пары: только внутри слоя, важности и силы
    const groups = new Map();
    for (const [k, x] of A) if (B.has(k) && x.sel) { const g = `${x.layer}|${x.prop.endsWith('!')}|${power(x.sel)}`; (groups.get(g) ?? groups.set(g, []).get(g)).push({ ...x, now: B.get(k).at, p: x.prop.replace('!', '') }); }
    for (const group of groups.values()) {
        group.sort((x, y) => x.at - y.at);
        const kin = new Map(); // свойство → с кем пересекается
        const props = [...new Set(group.map((x) => x.p))]; for (const p of props) kin.set(p, new Set(props.filter((q) => covers(p, q))));
        const by = Map.groupBy(group, (x) => x.p);
        for (const [p, xs] of by) for (const q of kin.get(p)) for (const x of xs) for (const y of by.get(q)) {
            if (x.at >= y.at || x.now < y.now || (p === q && x.value === y.value)) continue;
            const pseudo = (s) => (s.match(/::[\w-]+/) ?? [''])[0];
            if (pseudo(x.sel) !== pseudo(y.sel) || apart(x.sel, y.sel) || !meet(subject(x.sel), subject(y.sel))) continue;
            say(`⇅ ${x.sel}${x.ctx && ` (${x.ctx})`} ⇄ ${y.sel}${y.ctx && ` (${y.ctx})`} {${p === q ? p : `${p}/${q}`}}: ${x.value.slice(0, 30)} / ${y.value.slice(0, 30)}`);
        }
    }
    console.log(`${name || 'файл'}: свойств ${A.size} → ${B.size}, замечаний ${lines.length}`);
    lines.slice(0, +(process.env.N || 60)).forEach((l) => console.log('  ' + l.slice(0, 260)));
}
process.exitCode = bad ? 1 : 0;
