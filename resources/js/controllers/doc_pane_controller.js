import { Controller } from '@hotwired/stimulus';

// Документ рядом с полями (x-billing.card-files, 30.11.2026, владелец: «кликаю по полю — окно с документом закрывается, и
// перекрывается всё»). Шторка с полями модальная, и прежний просмотр (docs_controller) открывался над ней модально: любое
// нажатие мимо него, в том числе по полю, его закрывало. Теперь файл карточки организации рисуется внутри самой шторки —
// прямым ребёнком `<dialog>` (только так он живой: всё вне модального окна инертно): на ПК колонкой слева во всю высоту окна,
// на телефоне липкой полосой под шапкой шторки (`.sheet--split`, app.css). Рисует тот же ../docs/viewer.js (PDF, фото с
// масштабом, Word). Строка файла переключает документ, «⤢» — прежний просмотр во весь экран.
// Блок файлов после загрузки и удаления приходит заново (card_files_controller#replace): полоса живёт на `<dialog>`, новый
// контроллер берёт её и выбранный файл; ушёл последний блок — полоса снимается.
const store = {
    get(k) { try { return localStorage.getItem(k); } catch { return null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch {} },
};

export default class extends Controller {
    connect() {
        this.dialog = this.element.closest('dialog');
        if (!this.dialog) return;
        this.pane = this.dialog.querySelector(':scope > .doc-pane') ?? this.build();
        this.onClick = (e) => this.pick(e);
        this.onChange = () => requestAnimationFrame(() => this.sync());
        this.onDraw = () => this.sync();
        this.onFull = () => this.full();
        this.onRotate = () => this.rotate();
        // Фото повернули на сервере (card_files_controller) — нарисовать заново, мимо кэша браузера.
        this.onReload = (e) => {
            if (e.detail?.id !== this.dialog.dataset.docPane) return;
            this.pane.key = null;
            this.pane.bust = Date.now();
            this.draw();
        };
        this.element.addEventListener('click', this.onClick);
        this.element.addEventListener('doc-pane:rotate', this.onRotate);
        this.element.addEventListener('doc-pane:reload', this.onReload);
        this.element.addEventListener('doc-pane:draw', this.onDraw);
        this.element.addEventListener('doc-pane:full', this.onFull);
        this.element.closest('form')?.addEventListener('change', this.onChange);
        this.sync();
    }

    disconnect() {
        if (!this.dialog) return;
        this.element.removeEventListener('click', this.onClick);
        this.element.removeEventListener('doc-pane:draw', this.onDraw);
        this.element.removeEventListener('doc-pane:full', this.onFull);
        this.element.removeEventListener('doc-pane:rotate', this.onRotate);
        this.element.removeEventListener('doc-pane:reload', this.onReload);
        this.element.closest('form')?.removeEventListener('change', this.onChange);
        const dialog = this.dialog, pane = this.pane;
        // Блок заменили новым (загрузка, удаление) — его контроллер уже подключён или подключится в этой же задаче.
        queueMicrotask(() => {
            if (dialog.querySelector('[data-controller~="doc-pane"]')) return;
            pane.view?.destroy();
            pane.watch?.disconnect();
            pane.remove();
            dialog.classList.remove('sheet--split');
        });
    }

    build() {
        const pane = document.createElement('div');
        pane.className = 'doc-pane';
        pane.hidden = true;
        pane.innerHTML = `<div class="doc-pane-body"></div>
            <div class="doc-pane-tools">
                <button type="button" class="doc-pane-btn" data-act="rotate" aria-label="Повернуть" title="Повернуть" hidden>${this.icon('rotate')}</button>
                <button type="button" class="doc-pane-btn" data-act="full" aria-label="Во весь экран" title="Во весь экран">${this.icon('full')}</button>
            </div>`;
        const bar = this.dialog.querySelector(':scope > .sheet-bar');
        bar ? bar.after(pane) : this.dialog.prepend(pane);
        pane.addEventListener('click', (e) => {
            const act = e.target.closest('[data-act]')?.dataset.act;
            if (act) this.dialog.querySelector('[data-controller~="doc-pane"]')?.dispatchEvent(new CustomEvent(`doc-pane:${act}`));
        });
        // Шторка открылась (у закрытой размеров нет) или ширина сменилась — нарисовать; высота шапки — отступ липкой полосы.
        pane.watch = new ResizeObserver(() => {
            const bar = this.dialog.querySelector(':scope > .sheet-bar');
            this.dialog.style.setProperty('--pane-top', `${bar?.offsetHeight ?? 0}px`);
            this.dialog.querySelector('[data-controller~="doc-pane"]')?.dispatchEvent(new CustomEvent('doc-pane:draw'));
        });
        pane.watch.observe(pane);
        if (bar) pane.watch.observe(bar);
        return pane;
    }

    // Свои значки: в JS шаблонов Blade нет (rotate — как у просмотра, full — две стрелки наружу).
    icon(name) {
        const d = name === 'rotate'
            ? 'M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7'
            : 'M14 4h6v6M10 20H4v-6M20 4l-7 7M4 20l7-7';
        return `<svg viewBox="0 0 24 24" class="size-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${d}"/></svg>`;
    }

    rows() {
        return [...this.element.querySelectorAll('[data-doc-pane-row]')];
    }

    link(row) {
        return row?.querySelector('a[data-doc]');
    }

    // Видно, когда есть файлы и блок не спрятан (вид «Физ. лицо» прячет карточку организации).
    sync() {
        const rows = this.rows();
        const on = rows.length > 0 && this.element.checkVisibility?.() !== false && this.element.offsetParent !== null;
        this.dialog.classList.toggle('sheet--split', on);
        this.pane.hidden = !on;
        if (!on) return;
        const id = this.dialog.dataset.docPane;
        if (!rows.some((r) => r.dataset.docPaneRow === id)) this.dialog.dataset.docPane = rows[0].dataset.docPaneRow;
        this.mark();
        this.draw();
    }

    mark() {
        const id = this.dialog.dataset.docPane;
        this.rows().forEach((r) => { if (r.dataset.docPaneRow === id) r.setAttribute('aria-selected', 'true'); else r.removeAttribute('aria-selected'); });
    }

    // Нажатие по строке файла — документ в полосе, а не просмотр поверх шторки; кнопки строки (×) — как были.
    pick(e) {
        if (this.passing || e.defaultPrevented) return;
        const row = e.target.closest('[data-doc-pane-row]');
        if (!row || e.target.closest('.file-acts') || !this.link(row)?.contains(e.target.closest('a'))) return;
        if (this.pane.hidden) return;
        e.preventDefault();
        this.dialog.dataset.docPane = row.dataset.docPaneRow;
        this.mark();
        this.draw();
    }

    // Поворот: фото крутит сервер и читает карточку заново (card_files_controller#turn); PDF — только вид на экране.
    rotate() {
        const row = this.rows().find((r) => r.dataset.docPaneRow === this.dialog.dataset.docPane);
        if (row?.querySelector('.card-rotate')) this.element.dispatchEvent(new CustomEvent('card-files:rotate', { detail: { id: row.dataset.docPaneRow } }));
        else this.pane.view?.rotate?.();
    }

    // «Во весь экран» — прежний просмотр (docs_controller ловит нажатие по ссылке файла).
    full() {
        const a = this.link(this.rows().find((r) => r.dataset.docPaneRow === this.dialog.dataset.docPane));
        if (!a) return;
        this.passing = true;
        try { a.click(); } finally { this.passing = false; }
    }

    async draw() {
        const pane = this.pane, body = pane.querySelector('.doc-pane-body');
        const a = this.link(this.rows().find((r) => r.dataset.docPaneRow === this.dialog.dataset.docPane));
        if (!a || pane.hidden || !body.clientWidth) return;
        const url = new URL(a.href, location.href);
        const key = url.pathname;
        if (pane.key === key) return;
        pane.key = key;
        const token = pane.token = (pane.token ?? 0) + 1;
        pane.view?.destroy();
        pane.view = null;
        const box = document.createElement('div');
        box.className = 'docs-view';
        body.replaceChildren(box);
        const rotate = pane.querySelector('[data-act="rotate"]');
        rotate.hidden = true;
        const { render } = await import('../docs/viewer.js');
        if (token !== pane.token) return;
        const turn = `docs:rot:${key}`;
        if (pane.bust) store.set(turn, '0');
        const view = await render(box, {
            key, url: pane.bust ? `${a.href}?v=${pane.bust}` : a.href, type: a.dataset.doc || '', name: a.dataset.docName || a.title || 'Файл', file: a.title || '',
            src: a.dataset.docSrc || null, photos: null, thread: null,
        }, {
            info: ({ kind } = {}) => { if (token === pane.token) rotate.hidden = !['image', 'pdf'].includes(kind); },
            retry: () => { pane.key = null; this.draw(); },
            rotation: Number(store.get(turn)) || 0,
            rotated: (deg) => store.set(turn, String(deg)),
        });
        if (token !== pane.token) { view?.destroy(); return; }
        pane.view = view;
    }
}
