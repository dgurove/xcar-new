import { Controller } from '@hotwired/stimulus';
import { Stage, docItem, resetTurn } from '../docs/stage';
import { icon } from '../lib/icon';
import { dragEdge, paneWidth } from '../lib/side-pane';

// Документ рядом с полями (x-billing.card-files, 30.11.2026, владелец: «кликаю по полю — окно с документом закрывается, и
// перекрывается всё»). Шторка с полями модальная, и прежний просмотр (docs_controller) открывался над ней модально: любое
// нажатие мимо него, в том числе по полю, его закрывало. Теперь файл карточки организации рисуется внутри самой шторки —
// прямым ребёнком `<dialog>` (только так он живой: всё вне модального окна инертно): на ПК колонкой слева во всю высоту окна,
// на телефоне липкой полосой под шапкой шторки (`.sheet--split`, app.css). Рисует тот же ../docs/viewer.js (PDF, фото с
// масштабом, Word). Строка файла переключает документ.
// ПК (01.12.2026, владелец: «кнопка расширить бесполезная»; «обычное меню, которое на ПК смещается чуть левее, когда справа
// шторка документа выходит»): документ — панелью у правого края, как просмотр документов (`position: fixed`, всё ещё ребёнок
// `<dialog>`: иначе инертен), шириной `--docs-w` того же просмотра (`docs:w`, тянут за левый край); шторка с полями своей ширины
// сдвинута левее. «×» прячет панель, строка файла открывает снова. «⤢» нет.
// Блок файлов после загрузки и удаления приходит заново (card_files_controller#replace): полоса живёт на `<dialog>`, новый
// контроллер берёт её и выбранный файл; ушёл последний блок — полоса снимается.
export default class extends Controller {
    connect() {
        this.dialog = this.element.closest('dialog');
        if (!this.dialog) return;
        this.pane = this.dialog.querySelector(':scope > .doc-pane') ?? this.build();
        this.onClick = (e) => this.pick(e);
        this.onChange = () => requestAnimationFrame(() => this.sync());
        this.onDraw = () => this.sync();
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
        this.element.closest('form')?.addEventListener('change', this.onChange);
        // Шторку закрыли — в следующий раз документ снова открыт.
        this.onClose = () => delete this.dialog.dataset.docShut;
        this.dialog.addEventListener('close', this.onClose);
        this.sync();
    }

    disconnect() {
        if (!this.dialog) return;
        this.element.removeEventListener('click', this.onClick);
        this.element.removeEventListener('doc-pane:draw', this.onDraw);
        this.element.removeEventListener('doc-pane:rotate', this.onRotate);
        this.element.removeEventListener('doc-pane:reload', this.onReload);
        this.element.closest('form')?.removeEventListener('change', this.onChange);
        this.dialog.removeEventListener('close', this.onClose);
        const dialog = this.dialog, pane = this.pane;
        // Блок заменили новым (загрузка, удаление) — его контроллер уже подключён или подключится в этой же задаче.
        queueMicrotask(() => {
            if (dialog.querySelector('[data-controller~="doc-pane"]')) return;
            pane.stage.clear();
            pane.watch?.disconnect();
            removeEventListener('resize', pane.onWin);
            pane.remove();
            dialog.classList.remove('sheet--split');
        });
    }

    build() {
        const pane = document.createElement('div');
        pane.className = 'doc-pane';
        pane.hidden = true;
        pane.innerHTML = `<div class="doc-pane-edge" data-edge aria-hidden="true"></div>
            <div class="doc-pane-head">
                <span class="doc-pane-name"></span>
                <span class="doc-pane-tools">
                    <button type="button" class="doc-pane-btn" data-act="rotate" aria-label="Повернуть" title="Повернуть" hidden>${this.icon('rotate')}</button>
                    <button type="button" class="doc-pane-btn doc-pane-close" data-act="close" aria-label="Закрыть документ" title="Закрыть документ">${this.icon('close')}</button>
                </span>
            </div>
            <div class="doc-pane-body"></div>`;
        const bar = this.dialog.querySelector(':scope > .sheet-bar');
        bar ? bar.after(pane) : this.dialog.prepend(pane);
        pane.addEventListener('click', (e) => {
            const act = e.target.closest('[data-act]')?.dataset.act;
            if (act === 'close') return this.shut(true);
            if (act) this.tell(act);
        });
        pane.stage = new Stage(pane.querySelector('.doc-pane-body'));
        // Левый край тянут — ширина, как у просмотра документов; отпустили — нарисовать под неё.
        pane.querySelector('[data-edge]').addEventListener('pointerdown', (e) => {
            if (!this.floating()) return;
            dragEdge(e, this.dialog.docsW, (w) => this.width(w), () => { pane.key = null; this.tell('draw'); });
        });
        // Шторка открылась (у закрытой размеров нет) или ширина сменилась — нарисовать; высота шапки — отступ липкой полосы.
        pane.watch = new ResizeObserver(() => {
            const bar = this.dialog.querySelector(':scope > .sheet-bar');
            this.dialog.style.setProperty('--pane-top', `${bar?.offsetHeight ?? 0}px`);
            this.tell('draw');
        });
        pane.watch.observe(pane);
        if (bar) pane.watch.observe(bar);
        // Окно браузера ужали — панель не съедает шторку.
        pane.onWin = () => this.width(this.dialog.docsW);
        addEventListener('resize', pane.onWin);
        this.width(paneWidth());
        return pane;
    }

    // Полоса переживает замену блока файлов: её нажатия — тому контроллеру, что подключён сейчас.
    tell(what) {
        this.dialog.querySelector('[data-controller~="doc-pane"]')?.dispatchEvent(new CustomEvent(`doc-pane:${what}`));
    }

    // ПК — панель справа; телефон и планшет — полоса сверху (CSS).
    floating() {
        return matchMedia('(min-width: 1024px)').matches;
    }

    // Ширина панели: не уже 20rem, шторке остаётся не меньше 24rem и поля по 2rem. Переменная — на шторке: ей же сдвиг.
    width(w) {
        const rem = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16;
        this.dialog.docsW = Math.round(Math.max(20 * rem, Math.min(w, innerWidth - 28 * rem)));
        this.dialog.style.setProperty('--docs-w', `${this.dialog.docsW}px`);
        return this.dialog.docsW;
    }

    // «×» панели — спрятать документ (шторка остаётся); строка файла открывает снова.
    shut(on) {
        if (on) this.dialog.dataset.docShut = '1';
        else delete this.dialog.dataset.docShut;
        this.sync();
    }

    // Значки по смыслу — той же дверью, что в шаблонах (`lib/icon.js`).
    icon(name) {
        return icon(name, 'size-5');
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
        const on = rows.length > 0 && this.element.checkVisibility?.() !== false && this.element.offsetParent !== null
            && !(this.floating() && (this.dialog.dataset.docShut || !this.dialog.matches(':modal')));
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
        if (e.defaultPrevented) return;
        const row = e.target.closest('[data-doc-pane-row]');
        if (!row || e.target.closest('.file-acts') || !this.link(row)?.contains(e.target.closest('a'))) return;
        // Панель закрыли «×» — строка открывает её снова, а не просмотр поверх шторки.
        if (this.dialog.dataset.docShut) {
            e.preventDefault();
            this.dialog.dataset.docPane = row.dataset.docPaneRow;
            return this.shut(false);
        }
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
        else this.pane.stage.rotate();
    }

    async draw() {
        const pane = this.pane, body = pane.querySelector('.doc-pane-body');
        const a = this.link(this.rows().find((r) => r.dataset.docPaneRow === this.dialog.dataset.docPane));
        if (!a || pane.hidden || !body.clientWidth) return;
        const item = docItem(a, new URL(a.href, location.href).pathname);
        if (pane.key === item.key) return;
        pane.key = item.key;
        const rotate = pane.querySelector('[data-act="rotate"]');
        rotate.hidden = true;
        pane.querySelector('.doc-pane-name').textContent = item.name;
        if (pane.bust) { item.url += `?v=${pane.bust}`; resetTurn(item); }
        await pane.stage.show(item, {
            info: ({ kind } = {}) => { rotate.hidden = !['image', 'pdf'].includes(kind); },
        });
    }
}
