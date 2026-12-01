import { Controller } from '@hotwired/stimulus';

// Окно «Ваш аккаунт заморожен» (01.12.2026, `x-ice.dialog`, вариант Б): кусок льда падает, по нему трещины и блик, внутри и
// за окном снег, снизу растут сосульки. Само — раз на новый набор заморозок (`print` в localStorage), по flash сервера (`now`)
// и по нажатию на лёд: любая кнопка, ссылка или поле внутри `.ice-zone` и `[data-ice-open]` — кнопка дрогнула, окно.

const reduce = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
const rnd = (a, b) => a + Math.random() * (b - a);
const SEEN = 'ice:seen';
// Хранилище недоступно (частный режим, запрет сайта) — помним в памяти вкладки: Turbo не перезагружает модуль между страницами,
// иначе окно открывалось бы на каждой.
let seenHere = null;
const seen = () => { try { return localStorage.getItem(SEEN) ?? seenHere; } catch { return seenHere; } };
const remember = (print) => { seenHere = print; try { localStorage.setItem(SEEN, print); } catch {} };

class Snow {
    constructor(canvas, o) {
        this.c = canvas;
        this.x = canvas.getContext('2d');
        this.o = Object.assign({ n: 70, min: 0.6, max: 2.8, speed: 1, wind: 0.15, stars: 0.25 }, o);
        this.flakes = [];
        this.run = false;
    }

    resize() {
        const r = this.c.getBoundingClientRect(), d = Math.min(devicePixelRatio || 1, 2);
        this.w = r.width;
        this.h = r.height;
        this.c.width = Math.max(1, r.width * d);
        this.c.height = Math.max(1, r.height * d);
        this.x.setTransform(d, 0, 0, d, 0, 0);
        if (!this.flakes.length) for (let i = 0; i < this.o.n; i++) this.flakes.push(this.make(true));
    }

    make(anywhere) {
        const z = Math.random(), r = this.o.min + (this.o.max - this.o.min) * z * z;
        return { x: rnd(-20, this.w + 20), y: anywhere ? rnd(-this.h, this.h) : rnd(-40, -5), r, z, vy: (0.35 + z * 1.1) * this.o.speed,
            ph: rnd(0, 6.28), sw: rnd(0.4, 1.2), a: 0.45 + z * 0.5, star: r > 2.1 && Math.random() < this.o.stars, rot: rnd(0, 1) };
    }

    frame() {
        const { x } = this;
        x.clearRect(0, 0, this.w, this.h);
        for (const f of this.flakes) {
            f.ph += 0.02 * f.sw;
            f.y += f.vy;
            f.x += Math.sin(f.ph) * 0.35 * f.sw + this.o.wind * (0.6 + f.z * 1.6);
            f.rot += 0.004;
            if (f.y > this.h + 10 || f.x > this.w + 40 || f.x < -40) Object.assign(f, this.make(false));
            x.globalAlpha = f.a;
            if (f.star) {
                x.save();
                x.translate(f.x, f.y);
                x.rotate(f.rot);
                x.strokeStyle = '#fff';
                x.lineWidth = 0.9;
                x.lineCap = 'round';
                x.beginPath();
                for (let k = 0; k < 3; k++) {
                    const a = (k * Math.PI) / 3, l = f.r * 1.6;
                    x.moveTo(-Math.cos(a) * l, -Math.sin(a) * l);
                    x.lineTo(Math.cos(a) * l, Math.sin(a) * l);
                }
                x.stroke();
                x.restore();
            } else {
                x.fillStyle = '#fff';
                x.beginPath();
                x.arc(f.x, f.y, f.r, 0, 6.283);
                x.fill();
            }
        }
        x.globalAlpha = 1;
    }

    start() {
        if (this.run || reduce()) return;
        this.resize();
        this.run = true;
        const loop = () => {
            if (!this.run) return;
            this.frame();
            this.raf = requestAnimationFrame(loop);
        };
        this.raf = requestAnimationFrame(loop);
    }

    stop() {
        this.run = false;
        cancelAnimationFrame(this.raf);
    }
}


// Трещины от краёв льда: ломаные с ответвлениями, рисуются штрихом с задержкой.
function cracks(svg, w, h) {
    svg.setAttribute('viewBox', `0 0 ${w} ${h}`);
    let out = '';
    const line = (x, y, a, len, depth, t) => {
        let d = `M${x.toFixed(1)} ${y.toFixed(1)}`, px = x, py = y;
        const n = 4 + Math.floor(rnd(0, 3));
        for (let i = 0; i < n; i++) {
            a += rnd(-0.5, 0.5);
            px += (Math.cos(a) * len) / n;
            py += (Math.sin(a) * len) / n;
            d += `L${px.toFixed(1)} ${py.toFixed(1)}`;
            if (depth && Math.random() < 0.4) line(px, py, a + (Math.random() < 0.5 ? -1 : 1) * rnd(0.6, 1.1), len * 0.45, depth - 1, t + 0.06 * i);
        }
        out += `<path pathLength="1" d="${d}" style="--w:${t.toFixed(2)}s" opacity="${depth ? 0.95 : 0.7}"/>`;
    };
    line(0, h * 0.18, 0.25, w * 0.42, 1, 0.55);
    line(w, h * 0.62, Math.PI - 0.3, w * 0.38, 1, 0.62);
    line(w * 0.7, 0, Math.PI / 2 + 0.3, h * 0.22, 1, 0.6);
    svg.innerHTML = out;
}

// Сосульки под льдом разной длины, самая длинная капает.
function icicles(svg, w) {
    svg.setAttribute('viewBox', `0 0 ${w} 40`);
    let out = '<defs><linearGradient id="ice-icg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#d6effc"/><stop offset="1" stop-color="#9fd3f0" stop-opacity=".75"/></linearGradient></defs>';
    let x = 6, i = 0, dropX = 0, dropL = 0;
    while (x < w - 10) {
        const iw = rnd(7, 15), il = i % 3 === 1 ? rnd(26, 38) : rnd(9, 22);
        out += `<path class="ice-i" style="--w:${(0.55 + rnd(0, 0.5)).toFixed(2)}s" d="M${x.toFixed(1)} 0L${(x + iw).toFixed(1)} 0L${(x + iw * 0.55).toFixed(1)} ${il.toFixed(1)}Z" fill="url(#ice-icg)"/>`;
        if (il > dropL) { dropL = il; dropX = x + iw * 0.55; }
        x += iw + rnd(4, 16);
        i++;
    }
    out += `<ellipse class="ice-drip" cx="${dropX.toFixed(1)}" cy="${(dropL + 3).toFixed(1)}" rx="2.2" ry="3"/>`;
    svg.innerHTML = out;
}

export default class extends Controller {
    static targets = ['dialog', 'card', 'snow', 'inner', 'cracks', 'icicles'];
    static values = { print: String, now: Boolean };

    connect() {
        this.tap = this.tap.bind(this);
        this.fit = this.fit.bind(this);
        document.addEventListener('click', this.tap, true);
        document.addEventListener('focusin', this.tap, true);
        document.addEventListener('submit', this.tap, true);
        addEventListener('resize', this.fit);
        if (this.nowValue || seen() !== this.printValue) requestAnimationFrame(() => this.open());
    }

    disconnect() {
        document.removeEventListener('click', this.tap, true);
        document.removeEventListener('focusin', this.tap, true);
        document.removeEventListener('submit', this.tap, true);
        removeEventListener('resize', this.fit);
        this.outer?.stop();
        this.inside?.stop();
    }

    // Нажатие на лёд: кнопка, ссылка, поле или форма в `.ice-zone`, строка `[data-ice-open]`.
    tap(e) {
        const t = e.target instanceof Element ? e.target : null;
        if (!t || this.dialogTarget.contains(t)) return;
        // Фокус — только у полей: кнопка получает фокус и при обычном нажатии (его ловит click), и при возврате фокуса после окна.
        if (e.type === 'focusin' && !t.matches('input, textarea, select')) return;
        const own = t.closest('[data-ice-open]');
        const zone = t.closest('.ice-zone');
        const hit = own || (zone && (e.type === 'submit' ? t : t.closest('a, button, input, textarea, select, label')));
        if (!hit) return;
        e.preventDefault();
        e.stopPropagation();
        if (e.type === 'focusin') t.blur?.();
        if (hit !== t || e.type !== 'submit') {
            hit.classList.remove('ice-pulse');
            void hit.offsetWidth;
            hit.classList.add('ice-pulse');
        }
        setTimeout(() => this.open(), 200);
    }

    open() {
        const d = this.dialogTarget;
        if (d.open) return;
        remember(this.printValue);
        d.classList.remove('is-closing');
        d.showModal();
        const r = this.cardTarget.getBoundingClientRect();
        cracks(this.cracksTarget, r.width, r.height);
        icicles(this.iciclesTarget, Math.max(40, r.width - 36));
        navigator.vibrate?.(15);
        if (reduce()) return;
        this.outer ??= new Snow(this.snowTarget, { n: 80, speed: 0.8 });
        this.inside ??= new Snow(this.innerTarget, { n: 26, min: 0.8, max: 2.4, speed: 0.45, stars: 0.3 });
        this.outer.start();
        this.inside.start();
    }

    // Повернули телефон или сменили окно — снег по новому размеру (иначе холст растянут старым).
    fit() {
        if (!this.dialogTarget.open) return;
        if (this.outer?.run) this.outer.resize();
        if (this.inside?.run) this.inside.resize();
    }

    close() {
        const d = this.dialogTarget;
        if (!d.open) return;
        d.classList.add('is-closing');
        const done = () => { d.classList.remove('is-closing'); d.close(); this.outer?.stop(); this.inside?.stop(); };
        if (reduce()) done();
        else setTimeout(done, 200);
    }

    cancel(e) {
        e.preventDefault();
        this.close();
    }
}
