import { Controller } from '@hotwired/stimulus';
import { setAddress } from '../../lib/address';
import { onMorphAttribute, onMorphElement } from '../../lib/morph-guard';
import { focusField } from '../../keyboard';
import * as overlays from '../../overlays';
import { confirmSheet } from '../../confirm';
import { refreshPage, refreshRows } from '../../live';
import { fling } from '../../lib/fling';
import { ghostFor, ghostKey, rememberGhost } from '../../lib/ghost';
import { icon } from '../../lib/icon';

// Список и карточка строки рядом (x-ui.shell :detail). Строка — ссылка (a[data-detail-link]) в фрейм detail; открывает и
// закрывает контроллер, адрес (?peek=) меняет он же, не Turbo: data-turbo-action у фрейма делал из каждой загрузки визит
// всей страницы (снимок, turbo:load у шапки, кадров, таб-бара — «весь интерфейс моргает», 07.10.2026). Открытие: лист
// выезжает сразу с заготовкой (название строки и полосы), карточка приходит в него. Закрытие без сервера: лист уезжает,
// фрейм пустеет на месте. Здесь же то, чего Turbo не умеет: нажатие мимо ссылки по строке, выделение строки, ↑/↓ и Esc,
// формы карточки — в фрейм, «следующий без цены» (поток advance). Телефон: лист полэкрана или во весь экран — в покое
// коробкой ровно видимой части, в движении — сдвигом transform (kit/detail.css .split-detail, pin), тянут за полосу (grab), тело
// карточки листается внутри само.
const reduce = matchMedia('(prefers-reduced-motion: reduce)');
// Окно «Фильтр» вкладок колеса (`?peek=filter`, `App\Support\Detail::FILTER`, 17.11.2026) — в том же фрейме, без строки.
const FILTER = 'filter';

// Карточки заранее (07.10.2026, владелец: «быстрее и плавнее»): запрос уходит при касании строки (палец стоит 70 мс или
// уже отпущен), при наведении мышью 120 мс и за соседей открытой — к нажатию ответ уже в пути или в руках. Лежит 30 с,
// не больше 8; отправка формы и поток live память сбрасывают — карточка могла измениться.
const cards = new Map();
const KEEP = 30_000;

function fetchCard(href) {
    const url = new URL(href, location.href).href;
    const hit = cards.get(url);
    if (hit && Date.now() - hit.at < KEEP) return hit;
    if (navigator.onLine === false || navigator.connection?.saveData) return null;
    const entry = { at: Date.now() };
    entry.response = fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html, application/xhtml+xml', 'Turbo-Frame': 'detail', 'X-Sec-Purpose': 'prefetch' } });
    // Готова — когда скачана целиком, а не когда пошёл ответ: по мобильной сети тело едет секунды, и всё это время в окне стояла
    // бы прежняя машина (`show`).
    entry.response.then((r) => {
        if (!r.ok || r.redirected) { cards.delete(url); return null; }
        return r.clone().blob().then(() => { entry.ready = true; });
    }).catch(() => cards.delete(url));
    cards.set(url, entry);
    while (cards.size > 8) cards.delete(cards.keys().next().value);
    return entry;
}

const forget = () => cards.clear();
// Поток бейджей, тревоги и чисел строк не меняет — готовые карточки не выбрасываем (раньше каждый бейдж стирал память, и
// карточки качались снова).
const CHROME = /^\[data-(badge|alarm-button)|^meta\[|^\[data-(pill-)?count/;
document.addEventListener('turbo:submit-start', forget);
document.addEventListener('turbo:before-stream-render', (e) => {
    const s = e.detail?.newStream ?? e.target;
    const target = s?.getAttribute?.('targets') || s?.getAttribute?.('target') || '';
    if (['toast', 'count'].includes(s?.getAttribute?.('action')) || CHROME.test(target)) return;
    forget();
});
// Касание, остановившее инерцию прокрутки, — не выбор строки: запроса карточки нет.
let scrolledAt = 0;
addEventListener('scroll', () => { scrolledAt = performance.now(); }, { capture: true, passive: true });
document.addEventListener('lock:freeze', forget);

export default class extends Controller {
    static targets = ['frame', 'close', 'count'];

    connect() {
        this.wide = matchMedia('(min-width: 1024px)');
        this.onAdvance = () => this.advance();
        // Ответ пришёл, а лист ещё выезжает — вставка ждёт конца выезда: тяжёлая раскладка карточки не делит кадры с
        // анимацией.
        this.onRender = (e) => {
            this.rendering = true;
            // Ответ той же карточки (сохранили, оценили с ошибкой, «+15 мин») — прокрутка остаётся, где была: после
            // «Сохранить» лист прыгал в самый верх, и правленое поле внизу терялось (07.10.2026). Другая строка — сверху.
            this.keepScroll = this.swap ? null : this.frameTarget.querySelector('.detail-body')?.scrollTop ?? null;
            this.swap = false;
            // Пока ждали, лист закрыли — карточку не вставлять, иначе лист вернулся бы.
            // И карточку машины, с которой уже ушли («˅» дважды, ответ прежней догнал), — тоже (`passed`).
            const render = e.detail.render, frame = e.detail.newFrame, came = frame?.querySelector('.detail-card')?.dataset.peek;
            e.detail.render = (...args) => {
                if (this.shut) return;
                if (this.passed(came)) { this.skip(frame, came); return; }
                clearTimeout(this.blankTimer);
                render(...args);
                // Место «7 из 125» — сразу с карточкой: `frame-load` у Turbo приходит через кадры, и до него счётчик был пуст.
                this.mark();
            };
            if (!this.opening) return;
            e.preventDefault();
            this.opening.then(() => e.detail.resume());
        };
        // «˄ ˅» нажали, а карточка встала, пока палец на кнопке: кнопку под ним заменили, `click` не приходит, и нажатие
        // пропадало (27.12.2026, «плохо перелистывает»). Листаем сами. `touchend` — у прежнего узла: снятый с экрана, он до
        // документа не всплывает.
        this.onPress = (e) => {
            const btn = e.target.closest?.('[data-action~="detail#next"], [data-action~="detail#prev"]');
            if (!btn || e.button > 0) return;
            const node = e.target, delta = btn.matches('[data-action~="detail#next"]') ? 1 : -1, x = e.clientX, y = e.clientY;
            const off = () => { node.removeEventListener('touchend', up); node.removeEventListener('touchcancel', off); window.removeEventListener('pointerup', up); };
            const up = (ev) => {
                off();
                const at = ev.changedTouches?.[0] ?? ev;
                if (btn.isConnected || Math.hypot(at.clientX - x, at.clientY - y) > 24) return;
                // Chromium на касании шлёт `click` новой кнопке под пальцем — тогда листает он, а не мы (`onPressed`).
                this.pressTimer = setTimeout(() => { if (this.open) this.step(delta); }, 120);
            };
            node.addEventListener('touchend', up);
            node.addEventListener('touchcancel', off);
            window.addEventListener('pointerup', up);
        };
        this.onPressed = () => clearTimeout(this.pressTimer);
        // Фрейм просит карточку — отдаём уже идущий ответ, если он есть.
        this.onFetch = (e) => {
            if (e.target !== this.frameTarget || e.detail.fetchOptions.method !== 'GET') return;
            const hit = cards.get(e.detail.url.href);
            if (!hit || Date.now() - hit.at >= KEEP) return;
            // Готовый ответ — под отменой запроса Turbo: перешли на другую строку — ответ прежней не встаёт поверх
            // неё (без этого медленный ответ строки A рисовался, когда уже выбрана B) и не пишет «Нет связи» в её заготовку.
            const signal = e.detail.fetchOptions.signal;
            e.detail.fetchRequest = { response: new Promise((resolve, reject) => {
                const abort = () => reject(new DOMException('Перешли на другую строку', 'AbortError'));
                if (signal?.aborted) { abort(); return; }
                signal?.addEventListener('abort', abort, { once: true });
                hit.response.then((r) => resolve(r.clone()), reject);
            }) };
        };
        this.frameTarget.addEventListener('turbo:before-fetch-request', this.onFetch);
        this.frameTarget.addEventListener('pointerdown', this.onPress);
        this.frameTarget.addEventListener('click', this.onPressed, true);
        this.prefetching();
        this.onStream = (e) => {
            // Место выделенной строки — до потока: «remove» уберёт её, а «advance» продолжит с этого места.
            this.place(this.current);
            const render = e.detail.render;
            e.detail.render = async (stream) => { await render(stream); this.mark(); };
        };
        this.frameTarget.addEventListener('turbo:before-frame-render', this.onRender);
        // Своя отправка из карточки — только после неё ушедшая строка переключает карточку на следующую (`follow`).
        this.onOwnSubmit = (e) => { if (this.frameTarget.contains(e.target) || e.target.closest?.('dialog')) { this.submittedAt = Date.now(); this.followed = false; } };
        document.addEventListener('turbo:submit-start', this.onOwnSubmit);
        this.onRendered = () => { this.restore(); this.snap(); };
        this.frameTarget.addEventListener('turbo:frame-render', this.onRendered);
        // Нет связи, пока лист ждёт карточку, — вместо вечной заготовки слова и «Повторить».
        this.onFail = (e) => {
            const url = e.detail.request?.url?.href, src = this.frameTarget.getAttribute('src');
            if (e.target === this.frameTarget && (!url || !src || url === new URL(src, location.href).href)) this.failed();
        };
        this.frameTarget.addEventListener('turbo:fetch-request-error', this.onFail);
        // Живое обновление списка (морф страницы, live.js refreshPage) не трогает положение листа: data-full, сдвиг и
        // адрес фрейма знает только браузер, сервер их не рисует — морф снимал их, и лист сам падал на полэкрана.
        // Зовутся на каждый атрибут и элемент страницы (24 тыс. на списке CRM): `this.frameTarget` — поиск по DOM на каждое
        // чтение, и эти две проверки стоили 2,2 с морфа на телефоне (аудит 20.10.2026). Сначала дешёвое — вид узла.
        const SKIP = ['data-full', 'data-moving', 'style', 'src', 'busy', 'aria-busy', 'complete'];
        this.onMorphAttribute = (e) => {
            const t = e.target, name = e.detail.attributeName;
            if (t.localName === 'turbo-frame' ? SKIP.includes(name) && t === this.frameTarget : name === 'data-open' && t === this.element) e.preventDefault();
        };
        this.offMorphAttribute = onMorphAttribute(this.onMorphAttribute);
        // Живой морф страницы не подменяет карточку (16.10.2026, начальник: «Оценить» уходило в прошлую машину). Turbo
        // перечитывает страницу по адресу на начало запроса и с ним же возвращает адрес: ответ, прочитанный ещё со старым
        // ?peek, приходил, когда лист уже на следующей строке (advance, ↓, нажатие), — морф вставлял карточку прежней
        // строки, выделение и адрес уезжали за ней, и «Оценить» сохраняло не ту машину. Какая строка открыта — знает
        // `src` фрейма (его морф не трогает, `chosen`), чья карточка в ответе — `data-peek` у .detail-card (x-ui.detail):
        // чужая или лист ещё грузит свою — фрейм не трогаем, список вокруг обновляется; после морфа адрес — снова на
        // открытой строке (`onMark`). Своя той же строки морфится как раньше.
        this.onMorphElement = (e) => {
            if (e.target.localName !== 'turbo-frame' || e.target !== this.frameTarget) return;
            const incoming = e.detail.newElement?.querySelector?.('.detail-card')?.dataset.peek ?? '';
            // Своё действие окна «Фильтр» (`filter_controller`: «Показать» на ПК, формы «Мои фильтры» — `data-fresh`) — окно
            // перерисовывается тем, что пришло (свежим или пустым); осталось открытым — снова своя запись «Назад».
            if (this.frameTarget.dataset.fresh) { delete this.frameTarget.dataset.fresh; this.reopen = true; return; }
            // Окно «Фильтр» живой морф не трогает никогда: выбор в нём — только в браузере, обновление списка сбросило бы его.
            if (this.frameTarget.hasAttribute('busy') || this.frameTarget.hasAttribute('aria-busy') || incoming !== (this.chosen ?? '') || incoming === FILTER) e.preventDefault();
        };
        this.offMorphElement = onMorphElement(this.onMorphElement);
        // Уход со страницы с несохранённым в карточке (таб-бар, «Открыть страницу», ссылка) — тот же вопрос, что у листа.
        // Ссылку после «Не сохранять» нажимаем заново — Turbo берёт её действие (replace), фрейм и прочее как было;
        // визит из скрипта повторяется тем же адресом.
        // Карточка открыта — её запись «Назад» снимается до перехода, иначе она осталась бы под новой страницей лишним шагом.
        this.onLink = async (e) => {
            if (this.passing || (!this.dirty && !overlays.isOpen('detail'))) return;
            const link = e.target;
            // Отмена turbo:click отменяет только визит Turbo — сам щелчок браузер довёл бы до обычного перехода.
            e.preventDefault();
            e.detail.originalEvent?.preventDefault();
            // Остались — нажатое (is-pending, core/press.js pressFeedback) снимается: экран никуда не едет.
            if (!(await this.leave())) { link.closest('.is-pending')?.classList.remove('is-pending'); return; }
            await overlays.shut('detail');
            this.passing = true;
            link.click();
            this.passing = false;
        };
        document.addEventListener('turbo:click', this.onLink);
        this.onVisit = async (e) => {
            if (this.passing || !this.dirty) return;
            e.preventDefault();
            if (!(await this.leave())) return;
            await overlays.shut('detail');
            window.Turbo?.visit(e.detail.url);
        };
        document.addEventListener('turbo:before-visit', this.onVisit);
        // Нажали поле, пока лист ехал (keyboard.js ставит его во весь экран сам): прежнее движение отменяется —
        // иначе его запасной таймер доехал бы своё и опустил лист на полэкрана или закрыл его под кареткой.
        this.onHold = () => {
            if (this.motion?.closing) this.shut = false;
            this.motion = null;
        };
        this.frameTarget.addEventListener('detail:hold', this.onHold);
        document.addEventListener('detail:advance', this.onAdvance);
        // Окно держит машину, пока открыто письмо (18.11.2026, начальник: «принимаю подтверждение — редактор письма не
        // открывается, всё закрывается и улетает в другую вкладку»): окно письма стоит над окном машины, и переход к
        // следующей строке или своё закрытие (`follow`, `advance`) гасили его (`overlays.shut` закрывает слои выше).
        // Поток `hold` ответа «Принять и написать письмо» — держим; письмо закрылось сделанным (ушло, «без письма») — окно уже
        // сделки и остаётся на машине (`staying`, 22.11.2026), перечитывая шаг; закрыл сам — тоже на машине, письмо ждёт на шаге.
        this.onKeep = () => { this.hold = true; this.submittedAt = 0; clearTimeout(this.followTimer); };
        this.onLetterClosed = (e) => {
            const go = this.pendingAdvance || (this.hold && e.detail?.handled);
            const held = this.hold;
            this.hold = this.pendingAdvance = false;
            if (!this.open || !go) return;
            // Дальше дел нет — окно остаётся на этой машине, уже сделкой: перечитать шаг (письмо ушло).
            if (!this.advance(true) && held) {
                const src = location.pathname + location.search;
                if (this.frameTarget.getAttribute('src') === src) this.frameTarget.reload(); else this.frameTarget.src = src;
            }
        };
        document.addEventListener('detail:keep', this.onKeep);
        window.addEventListener('letters:closed', this.onLetterClosed);
        document.addEventListener('turbo:before-stream-render', this.onStream);
        // Морф, загрузка страницы и свежая строка приносят строки без выделения (его знает только адрес) — вернуть. Свежую
        // строку ловит наблюдатель: поток из карточки, пришедшей со страницей, рисуется раньше, чем подключится контроллер,
        // и turbo:before-stream-render сюда не доходит — после перезагрузки строка стояла невыделенной.
        this.onMark = () => { this.keepAddress(); this.mark(); };
        // `live:rows` — живое обновление строк морфит и окно (`live.js`), события страницы нет: «2 из 46» иначе пустело.
        ['turbo:load', 'turbo:morph', 'live:rows'].forEach((n) => document.addEventListener(n, this.onMark));
        // После морфа раскладка — по тому, что в фрейме на самом деле: карточку убрали с сервера (предложение удалили) —
        // data-open снимается, иначе список оставался бледным с отступом под листом, которого нет.
        this.onMorphed = () => {
            this.settle(this.element.hasAttribute('data-open'));
            if (!this.reopen) return;
            this.reopen = false;
            if (this.open) overlays.open('detail', { close: () => this.close(undefined, true), guard: () => this.dirty && this.leave() });
        };
        document.addEventListener('turbo:morph', this.onMorphed);
        this.rowsSeen = new MutationObserver((records) => {
            if (records.some((r) => [...r.addedNodes].some((n) => n.nodeType === 1 && (n.matches('[data-detail-key]') || n.querySelector('[data-detail-key]'))))) this.mark();
            this.follow(records);
        });
        this.element.querySelectorAll('.split-main').forEach((main) => this.rowsSeen.observe(main, { childList: true, subtree: true }));
        this.settle(false);
    }

    disconnect() {
        clearTimeout(this.snapping);
        document.documentElement.classList.remove('detail-open');
        this.frameTarget.removeEventListener('turbo:before-frame-render', this.onRender);
        this.frameTarget.removeEventListener('turbo:frame-render', this.onRendered);
        this.frameTarget.removeEventListener('turbo:fetch-request-error', this.onFail);
        this.offMorphAttribute?.();
        this.offMorphElement?.();
        document.removeEventListener('turbo:before-visit', this.onVisit);
        document.removeEventListener('turbo:click', this.onLink);
        this.frameTarget.removeEventListener('detail:hold', this.onHold);
        this.frameTarget.removeEventListener('turbo:before-fetch-request', this.onFetch);
        this.frameTarget.removeEventListener('pointerdown', this.onPress);
        this.frameTarget.removeEventListener('click', this.onPressed, true);
        clearTimeout(this.pressTimer);
        clearTimeout(this.blankTimer);
        this.unprefetch?.();
        document.removeEventListener('detail:advance', this.onAdvance);
        document.removeEventListener('detail:keep', this.onKeep);
        window.removeEventListener('letters:closed', this.onLetterClosed);
        document.removeEventListener('turbo:before-stream-render', this.onStream);
        ['turbo:load', 'turbo:morph', 'live:rows'].forEach((n) => document.removeEventListener(n, this.onMark));
        document.removeEventListener('turbo:morph', this.onMorphed);
        this.rowsSeen.disconnect();
        clearTimeout(this.followTimer);
        document.removeEventListener('turbo:submit-start', this.onOwnSubmit);
    }

    get open() { return this.frameTarget.childElementCount > 0; }

    // Вписали в карточке и не сохранили: видна «Сохранить изменения» (поля карточки) или в форме действия сверху
    // (закупочная, цена «Оценить», вывоз, гараж) набрано новое. Формы в шторках внутри карточки не в счёт — шторка
    // спрашивает сама, а брошенная в ней сумма не держала потом каждую смену строки. После «Не сохранять» — чисто до
    // следующей карточки (released).
    get dirty() {
        return !this.released && this.open && ([...this.frameTarget.querySelectorAll('.save-bar')].some((b) => !b.hidden) || this.actionDirty);
    }

    // Набрано в форме действия сверху карточки (вывоз, гараж) — у неё не сохранение, а действие.
    get actionDirty() {
        return [...this.frameTarget.querySelectorAll('form[data-dirty]:not([data-controller~="save-bar"])')].some((form) => !form.closest('dialog')
            && [...form.elements].some((el) => el.matches?.('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]), textarea') && el.value.trim() !== '' && el.value !== el.defaultValue));
    }

    // Уйти с карточки с несохранённым — только переспросив, как у шторок (07.10.2026, начальник вводил данные, нажимал
    // другую строку или «Закрыть» — правки молча пропадали). Как в iOS — три ответа (08.10.2026, владелец: «невозможно
    // выйти без сохранения, приходится закрывать приложение»): «Сохранить» (тихо, той же отправкой, что перед чужой
    // формой; не прошло проверку — остаёмся у поля с ошибкой), «Не сохранять», «Остаться». Набрано и в форме действия
    // сверху (вывоз, гараж) — без «Сохранить»: у неё не сохранение, а действие, и «Сохранить» молча бросило бы набранное.
    // Сохранили — список перечитывается (строка могла уйти во вкладку дальше, числа пилюль). true — можно уходить; запись
    // «Назад» к этому времени снята.
    async leave() {
        if (!this.dirty) return true;
        const bar = this.actionDirty ? null : this.saveBar;
        const answer = await confirmSheet(bar ? 'Сохранить изменения?' : 'Не сохранять?', bar
            ? { label: 'Сохранить', alt: { label: 'Не сохранять', danger: true }, cancel: 'Остаться', danger: false }
            : { label: 'Не сохранять', cancel: 'Остаться', danger: true });
        if (!answer) return false;
        if (answer === 'ok' && bar) {
            // Сохранили строку, с которой уходим, — перечитывается она, а не весь список.
            const key = this.current?.dataset.detailKey;
            const done = await bar.quiet();
            if (done === 'offline') window.toast?.('Нет связи', { kind: 'danger' });
            if (done !== 'ok') return false;
            forget();
            setTimeout(() => (key ? refreshRows([key]) : refreshPage()), 400);
        } else this.released = true;
        return true;
    }

    // Форма карточки с выехавшей «Сохранить изменения» — её контроллер.
    get saveBar() {
        const bar = [...this.frameTarget.querySelectorAll('.save-bar')].find((b) => !b.hidden);
        const form = bar && (bar.dataset.saveBar ? document.getElementById(bar.dataset.saveBar) : bar.closest('form'));
        return form ? this.application.getControllerForElementAndIdentifier(form, 'save-bar') : null;
    }

    // Карточка встала: та же — прокрутка на прежнем месте; вернулась с ошибкой — первое поле с ошибкой посреди листа
    // (прокруткой самого листа: scrollIntoView двигал бы и экран под fixed-листом — на iOS каретка рисовалась мимо).
    restore() {
        const body = this.frameTarget.querySelector('.detail-body');
        if (body) {
            if (this.keepScroll != null) body.scrollTop = this.keepScroll;
            this.keepScroll = null;
            const bad = body.querySelector('.field-invalid, .field-error');
            if (bad) {
                const r = bad.getBoundingClientRect(), b = body.getBoundingClientRect();
                body.scrollTop += r.top - b.top - Math.max(0, (b.height - r.height) / 2);
            }
        }
    }

    // Встала настоящая карточка — снять с неё силуэт для заготовки следующих строк этого списка (lib/ghost.js), когда
    // браузер свободен: через секунду (контроллеры карточки грузятся кусками и успеют показать свои кнопки), лист не едет.
    snap() {
        clearTimeout(this.snapping);
        this.snapping = setTimeout(() => this.snapNow(), 1000);
    }

    snapNow() {
        const run = () => {
            const card = this.frameTarget.querySelector('.detail-card:not(.detail-blank)');
            // Окно «Фильтр» — не карточка строки: заготовкой машин его не снимаем.
            if (card?.isConnected && card.dataset.peek !== FILTER && !this.frameTarget.hasAttribute('data-moving')) rememberGhost(ghostKey(this.wide.matches), card);
        };
        window.requestIdleCallback ? requestIdleCallback(run, { timeout: 1500 }) : setTimeout(run, 300);
    }

    // Карточка не пришла (нет сети): заготовка не мигает вечно — слова и «Повторить» на месте полос.
    failed() {
        const body = this.frameTarget.querySelector('.detail-blank .detail-body');
        if (!body) return;
        body.closest('.detail-blank').removeAttribute('aria-busy');
        body.classList.add('detail-failed');
        body.classList.remove('detail-ghost');
        body.removeAttribute('inert');
        body.innerHTML = '<p class="text-ink-muted">Нет связи, карточка не загрузилась</p><button type="button" class="btn btn-quiet btn-s mt-3" data-action="detail#retry">Повторить</button>';
    }

    retry() {
        const src = this.frameTarget.getAttribute('src');
        const row = this.current;
        if (!src || !row) return;
        this.frameTarget.replaceChildren(this.blank(row));
        this.frameTarget.reload();
    }

    // Адрес карточки строки — ссылка самой строки, если она есть: в ней бывает больше ключа (вкладка «По ссылкам» —
    // `tab=links`, ключи ссылок и счетов там свои; без неё карточка открывалась и тут же закрывалась, 09.10.2026). Нет
    // ссылки — от текущего адреса списка (как show). Сколько строк догружено (`rows=`, таблица порциями) — из адреса
    // страницы: ссылка строки его не знает, и перечитывание с карточкой строки второй сотни рисовало бы одну первую —
    // открытая строка пропадала бы из списка. Номер сотни (`part`) — только у хвоста, в адрес не едет.
    urlFor(row) {
        const link = row.matches('a[data-detail-link]') ? row : row.querySelector('a[data-detail-link]');
        const url = new URL(link?.href || location.href, location.href);
        const rows = new URL(location.href).searchParams.get('rows');
        for (const key of ['q', 'page', 'part', 'rows']) url.searchParams.delete(key);
        if (rows) url.searchParams.set('rows', rows);
        url.searchParams.set('peek', row.dataset.detailKey);
        return url;
    }

    // Касание строки и наведение мышью — запрос карточки заранее. Палец поехал (прокрутка) — не тап, запроса нет.
    prefetching() {
        let touch = null, hover = null;
        const row = (e) => {
            const r = e.target.closest?.('[data-detail-key]');
            return r && this.element.contains(r) && !e.target.closest('button, input, select, textarea, label') ? r : null;
        };
        const go = (r) => { if (r && r !== this.current) fetchCard(this.urlFor(r)); };
        const onTouchStart = (e) => {
            const r = performance.now() - scrolledAt < 150 ? null : row(e), t = e.touches[0];
            clearTimeout(touch?.timer);
            touch = r && e.touches.length === 1 ? { r, x: t.clientX, y: t.clientY, timer: setTimeout(() => { go(r); touch.done = true; }, 70) } : null;
        };
        const onTouchMove = (e) => {
            const t = e.touches[0];
            if (touch && Math.hypot(t.clientX - touch.x, t.clientY - touch.y) > 10) { clearTimeout(touch.timer); touch = null; }
        };
        const onTouchEnd = () => { if (touch && !touch.done) { clearTimeout(touch.timer); go(touch.r); } touch = null; };
        // Под неподвижной мышью едут строки (прокрутка колесом) — это не наведение: карточку заранее не грузим, и таймер,
        // поставленный до прокрутки, тоже не срабатывает (30.10.2026: 5 запросов карточки за секунду прокрутки).
        const onOver = (e) => {
            if (e.pointerType !== 'mouse') return;
            const r = performance.now() - scrolledAt < 250 ? null : row(e);
            if (r === hover?.r) return;
            clearTimeout(hover?.timer);
            const at = performance.now();
            hover = r ? { r, timer: setTimeout(() => { if (scrolledAt < at) go(r); }, 120) } : null;
        };
        const el = this.element, opts = { passive: true };
        el.addEventListener('touchstart', onTouchStart, opts);
        el.addEventListener('touchmove', onTouchMove, opts);
        el.addEventListener('touchend', onTouchEnd, opts);
        el.addEventListener('pointerover', onOver, opts);
        this.unprefetch = () => {
            el.removeEventListener('touchstart', onTouchStart, opts);
            el.removeEventListener('touchmove', onTouchMove, opts);
            el.removeEventListener('touchend', onTouchEnd, opts);
            el.removeEventListener('pointerover', onOver, opts);
        };
    }

    // Сосед открытой строки — заранее, когда всё уже нарисовано: ↑/↓ и «Дальше» открываются без ожидания. Один и в сторону
    // движения (17.11.2026: окно — самый частый тяжёлый запрос, 0,5 с и две сотни запросов к базе на проде, а каждое
    // открытие тянуло следом ещё два таких же — оба соседа, через 0,4 с). Листают вниз — следующий, вверх — предыдущий;
    // и только когда человек задержался на окне: открыл и сразу закрыл или пошёл дальше — соседа не грузим.
    neighbours() {
        clearTimeout(this.nearTimer);
        const rows = this.rows, i = rows.indexOf(this.current);
        if (i < 0) return;
        const back = this.lastIndex !== undefined && i < this.lastIndex;
        this.lastIndex = i;
        this.nearTimer = setTimeout(() => {
            // Окно уже закрыли (выбранной строки нет) — грузить нечего.
            const at = this.rows.indexOf(this.current);
            const next = at < 0 ? null : this.rows[at + (back ? -1 : 1)];
            if (next && document.visibilityState === 'visible') fetchCard(this.urlFor(next));
        }, 1200);
    }
    // Свёрнутые группы (`group_fold_controller`) листанием ↑/↓ пропускаются.
    get rows() { return [...this.element.querySelectorAll('[data-detail-key]')].filter((r) => !r.hidden); }
    get current() { return this.element.querySelector('[data-detail-key][aria-selected="true"]'); }

    // Нажатие по строке мимо её кнопок — её ссылка; по открытой — закрыть.
    async tap(event) {
        const row = event.target.closest('[data-detail-key]');
        if (!row || !this.element.contains(row)) return;
        const link = event.target.closest('a[data-detail-link]');
        if (!link && event.target.closest('a, button, input, select, textarea, label, form')) return;
        event.preventDefault();
        if (row === this.current && this.open) {
            this.close();
            return;
        }
        if (!(await this.leave())) return;
        this.wantFocus = matchMedia('(pointer: fine)').matches;
        this.show(row);
    }

    // Адрес строки — от текущего адреса списка: строки «Наличия» лежат в кэше готовыми, их ссылка могла быть собрана
    // при других чипах. Поиск лупой и номер подгруженной страницы не едут (как App\Support\Detail::url).
    show(row) {
        this.shut = false;
        this.hold = this.pendingAdvance = false;
        this.swap = true;
        this.released = false;
        this.keep();
        this.select(row);
        const url = this.urlFor(row);
        this.address(url);
        const card = this.frameTarget.querySelector('.detail-card');
        if (card) {
            // Лист открыт — лист стоит, меняется содержимое: карточка уже в памяти — встанет сразу, прежняя стоит до неё, но не
            // дольше 0,12 с; нет — сразу заглушка новой строки, а не бледная прежняя. 27.12.2026, жалоба: «пропускает машины» —
            // прежняя стояла, пока телефон рисовал новую, человек жал «˅» ещё раз и перескакивал одну.
            const hit = cards.get(url.href);
            const cover = () => { this.frameTarget.replaceChildren(this.blank(row)); this.mark(); };
            clearTimeout(this.blankTimer);
            if (!(hit?.ready && Date.now() - hit.at < KEEP)) cover();
            else this.blankTimer = setTimeout(() => { if (!this.shut && row === this.current) cover(); }, 120);
            this.mark();
            this.reveal(row);
        } else {
            this.frameTarget.replaceChildren(this.blank(row));
            this.settle(false);
            this.waitOpening();
            // Лист открыт — своя запись «Назад» (overlays.js): «Назад» и свайп от края закрывают карточку, а не список;
            // набранное — с вопросом.
            overlays.open('detail', { close: () => this.close(undefined, true), guard: () => this.dirty && this.leave() });
        }
        this.frameTarget.src = url.pathname + url.search;
    }

    // «Фильтр» (кнопка шапки, чип выбранного параметра): то же окно, что карточка, без строки — лист выезжает с заготовкой,
    // окно грузится во фрейм, своя запись «Назад»; открыт фильтр — нажатие его закрывает, открыта машина — фильтр встаёт
    // на её место (несохранённое — с вопросом).
    async filter(event) {
        event.preventDefault();
        if (this.open && this.chosen === FILTER) { this.close(); return; }
        if (!(await this.leave())) return;
        const url = new URL(location.href);
        for (const key of ['q', 'page', 'part']) url.searchParams.delete(key);
        url.searchParams.set('peek', FILTER);
        this.shut = false;
        this.swap = true;
        this.released = false;
        this.keep();
        this.current?.removeAttribute('aria-selected');
        this.lastKey = null;
        this.address(url);
        const opened = !!this.frameTarget.querySelector('.detail-card');
        this.frameTarget.replaceChildren(this.filterBlank());
        if (!opened) {
            this.settle(false);
            this.waitOpening();
            overlays.open('detail', { close: () => this.close(undefined, true), guard: () => this.dirty && this.leave() });
        }
        this.frameTarget.src = url.pathname + url.search;
    }

    // Заготовка окна «Фильтр»: полоса с «Закрыть» и строки параметров плашкой.
    filterBlank() {
        const card = document.createElement('div');
        card.className = 'detail-card detail-blank';
        card.dataset.peek = FILTER;
        card.setAttribute('aria-busy', 'true');
        const rows = Array.from({ length: 8 }, () => '<div class="blank-row"><i class="blank blank-label"></i><i class="blank blank-value"></i></div>').join('');
        card.innerHTML = '<div class="detail-bar" data-action="pointerdown->detail#grab"><span class="detail-handle" aria-hidden="true"></span>'
            + '<span class="detail-bar-title mr-auto">Фильтр</span>'
            + '<button type="button" class="bar-btn bar-solo" data-action="detail#close" aria-label="Закрыть">' + icon('close') + '</button></div>'
            + `<div class="detail-body"><div class="blank-list">${rows}</div></div>`;
        return card;
    }

    // Адрес страницы без визита Turbo: запись та же, у Turbo — тот же ключ восстановления и снимка (`lib/address.js`).
    address(url) {
        setAddress(url);
    }

    // Заготовка листа, пока карточка в пути, — по форме карточки (x-ui.row-card): полоса как у карточки (‹ ›, «4 из 7»,
    // «Закрыть»), обложки пачек кадров, название из самой строки, метки, кнопки и поля плашкой строк.
    blank(row) {
        const card = document.createElement('div');
        card.className = 'detail-card detail-blank';
        card.setAttribute('aria-busy', 'true');
        const bars = (n, cls) => Array.from({ length: n }, () => `<i class="blank ${cls}"></i>`).join('');
        const rows = Array.from({ length: 6 }, () => '<div class="blank-row"><i class="blank blank-label"></i><i class="blank blank-value"></i></div>').join('');
        // Полоса — та же, что у окна (`x-ui.row-card`): края равной ширины, состояние посередине — иначе при приходе окна счётчик
        // и кнопки прыгали.
        card.innerHTML = '<div class="detail-bar detail-bar--sides" data-action="pointerdown->detail#grab"><span class="detail-handle" aria-hidden="true"></span>'
            + '<div class="detail-side"><span class="bar-group">'
            + `<button type="button" class="bar-btn bar-btn-s" data-action="detail#prev" aria-label="Предыдущая">${icon('up')}</button>`
            + `<button type="button" class="bar-btn bar-btn-s" data-action="detail#next" aria-label="Следующая">${icon('down')}</button>`
            + '</span><span class="detail-count nums" data-detail-target="count"></span></div>'
            + '<span class="detail-status"></span><div class="detail-side detail-side--end"><span class="bar-group bar-group--tools"></span>'
            + `<button type="button" class="bar-btn bar-solo" data-action="detail#close" aria-label="Закрыть">${icon('close')}</button></div></div>`
            // Список без кадров у строк (`data-detail-shape="plain"`) — заготовка без кадров; у остальных — две обложки пачек, как в окне.
            + `<div class="detail-body">${row.closest('[data-detail-shape="plain"]') ? '' : `<div class="blank-packs">${'<div class="blank-pack"><i class="blank blank-pack-cap"></i><i class="blank blank-pack-img"></i><i class="blank blank-pack-sub"></i></div>'.repeat(2)}</div>`}`
            + `<div class="detail-head mt-3"><p class="detail-blank-title"></p><div class="detail-marks blank-marks">${bars(3, 'blank-mark')}</div></div>`
            + `<div class="blank-acts">${bars(2, 'blank-act')}</div><div class="blank-list">${rows}</div></div>`;
        const text = (el) => el?.textContent.trim().split('\n')[0].trim() ?? '';
        // Есть снимок настоящей карточки этого списка — тело по нему, с названием нажатой строки.
        const ghost = ghostFor(ghostKey(this.wide.matches));
        if (ghost) {
            const body = card.querySelector('.detail-body');
            body.classList.add('detail-ghost');
            body.setAttribute('inert', '');
            body.innerHTML = ghost.body;
            card.querySelector('.bar-group--tools').insertAdjacentHTML('afterbegin', '<span class="bar-btn"><i class="blank ghost-tool"></i></span>'.repeat(ghost.tools));
            if (ghost.foot) card.insertAdjacentHTML('beforeend', `<div class="detail-foot detail-ghost" inert>${ghost.foot}</div>`);
            const title = body.querySelector('[data-ghost-title]');
            if (title) title.textContent = text(row.querySelector('.cell-name') ?? row.querySelector('.cell-title, .card-title') ?? row);
            return card;
        }
        card.querySelector('.detail-blank-title').textContent = text(row.querySelector('.cell-name') ?? row.querySelector('.cell-title, .card-title') ?? row);
        return card;
    }

    // Выезд листа: обещание, что сбудется по его концу (не дольше 320 мс). Без анимации — сразу.
    waitOpening() {
        const frame = this.frameTarget;
        if (reduce.matches) { this.opening = null; return; }
        const done = this.opening = new Promise((resolve) => {
            const end = (e) => { if (!e || e.target === frame) { frame.removeEventListener('animationend', end); resolve(); } };
            frame.addEventListener('animationend', end);
            setTimeout(end, 320);
        }).then(() => { if (this.opening === done) this.opening = null; });
    }

    select(row) {
        this.current?.removeAttribute('aria-selected');
        row?.setAttribute('aria-selected', 'true');
        // Чья карточка и на каком месте — чтобы, когда строка уйдёт из списка, открыть вставшую на её место (`follow`).
        if (row) { this.lastKey = row.dataset.detailKey; this.place(row); }
    }

    // Место строки среди видимых. Строка в закрытой стопке задач («Отложено») места не имеет — прежнее остаётся: по нему `follow`
    // откроет вставшую туда.
    place(row) {
        const i = row ? this.rows.indexOf(row) : -1;
        if (i >= 0) this.lastIndex = i;
    }

    // Открытая строка ушла из списка после своего действия в карточке — поправили дату выдачи, и ТС уехала в другой месяц,
    // отдали на оценку, сохранили, и предложение ушло из вкладки (09.11.2026, владелец: «чтобы не закрывалось всё, а
    // переключало на следующую тачку»): карточка переходит на строку, вставшую на её место. Только после своей отправки из
    // карточки (8 с) и только без набранного: в тот же вечер строки уходили живым обновлением чужих правок, карточка сама
    // менялась под рукой, и цену с «Выставить в продажу» Андрей сделал не той машине (Evolute 2611093788). Сменилась —
    // тост с названием новой, чтобы это было видно.
    // Письмо открыто над окном (или вот-вот откроется, `hold`) — окно машины само не закрывается и машину не меняет.
    get keeping() { return !!this.hold || !!document.getElementById('letters-frame')?.closest('dialog')?.open; }

    // Окно сделки или гаража (`data-detail-stay` у `.detail-card`, `admin/car/window`; 22.11.2026, начальник: «пока ты в сделке
    // и сам из неё не вышел — делаешь все операции»): шаг уводит машину из списка, а окно остаётся на ней со следующим шагом — ни
    // `follow`, ни `advance` (и после «Принять» в «Есть подтверждения»: машина уже в сделке). Метка — у окна, а не у списка:
    // ту же сделку открывают из «Горит», «Всех», поиска и «Оплат».
    // Экран задач (`#list[data-tasks]`, 13.12.2026) — наоборот: дело сделано, задача ушла — окно к следующей задаче (план владельца:
    // «сделал — строка ушла, окно перешло к следующей задаче с тостом»).
    get staying() { return !document.querySelector('#list[data-tasks]') && !!this.frameTarget.querySelector('.detail-card[data-detail-stay]'); }

    follow(records) {
        const key = this.lastKey;
        if (!key || this.shut || !this.submittedAt || Date.now() - this.submittedAt > 8000) return;
        if (this.keeping || this.staying) return;
        const sel = `[data-detail-key="${CSS.escape(key)}"]`;
        // На экране задач отложенная не удаляется, а уходит в закрытую стопку «Отложено» (27.12.2026): видимой строки больше нет — тоже ушла.
        const gone = records.some((r) => [...r.removedNodes].some((n) => n.nodeType === 1 && (n.matches(sel) || n.querySelector(sel))))
            || (!!document.querySelector('#list[data-tasks]') && !this.rows.some((r) => r.dataset.detailKey === key));
        if (!gone) return;
        clearTimeout(this.followTimer);
        this.followTimer = setTimeout(() => {
            if (this.shut || this.lastKey !== key || this.dirty || this.keeping || this.staying) return;
            // В том же ответе едет «дальше» (`advance`): перейдёт оно. Потоки ждут кадра, телефон рисует дольше этих 60 мс, и
            // переходили оба — через одну машину (27.12.2026).
            if (this.frameTarget.querySelector('turbo-stream[action="advance"]')) return;
            const rows = this.rows;
            if (rows.some((r) => r.dataset.detailKey === key)) return;
            const next = rows[Math.min(this.lastIndex ?? 0, rows.length - 1)];
            this.submittedAt = 0;
            if (!next) { if (this.open) this.close(); return; }
            this.followed = true;
            this.show(next);
            // Название без госномера, значков и меток — только марка и год.
            const title = (next.querySelector('.cell-title, .row-title, .card-title') ?? next).cloneNode(true);
            title.querySelectorAll('.plate, .tag, .state, svg, button').forEach((el) => el.remove());
            const name = title.textContent.replace(/\s+/g, ' ').trim();
            window.toast?.(`Строка ушла из списка, открыта следующая: ${name.slice(0, 60)}`);
        }, 60);
    }

    // Строка — над листом (scroll-margin под него стоит при data-open); прокрутка одна и плавная, и только если нужна.
    reveal(row) {
        row?.scrollIntoView({ block: 'nearest', behavior: reduce.matches ? 'auto' : 'smooth' });
    }

    // Открытая строка — по адресу карточки во фрейме (`src` ставит show(), морф его не трогает); без него — по адресу
    // страницы (карточка пришла с ней). Закрыт лист — никакой.
    get chosen() {
        if (!this.open) return null;
        const src = this.frameTarget.getAttribute('src');
        return new URL(src || location.href, location.href).searchParams.get('peek');
    }

    // Морф по живому обновлению, прочитанный со старым ?peek, вернул бы адрес на прежнюю строку — возвращаем открытую.
    keepAddress() {
        const key = this.chosen;
        if (!key || new URL(location.href).searchParams.get('peek') === key) return;
        const url = new URL(location.href);
        url.searchParams.set('peek', key);
        this.address(url);
    }
    // Выделение — по ?peek= в адресе (перезагрузка, морф, свежая строка из потока).
    mark() {
        const key = new URL(location.href).searchParams.get('peek');
        const row = key && this.rows.find((r) => r.dataset.detailKey === key);
        if (row && row !== this.current) this.select(row);
        if (!this.open) this.current?.removeAttribute('aria-selected');
        // «3 из 20» — место строки в таблице.
        if (this.hasCountTarget && this.current) this.countTarget.textContent = `${this.rows.indexOf(this.current) + 1} из ${this.rows.length}`;
    }

    // Фрейм перерисован: строка, атрибут раскладки, формы, фокус, точка листа.
    loaded(event) {
        if (event.target !== this.frameTarget) return;
        const was = this.element.hasAttribute('data-open');
        this.settle(was);
        this.neighbours();
        // Фокус ждёт карточку, где есть куда его поставить: ответ на «Оценить» сперва рисует уже оценённую (поля нет),
        // следом приходит следующая без цены.
        const el = this.wantFocus && this.frameTarget.querySelector('[data-detail-focus]');
        if (el) {
            this.wantFocus = false;
            // Карточка пришла без нажатия — клавиатуры не будет: на телефоне поле только в видимую часть листа, без
            // фокуса (поле в фокусе без клавиатуры потом не ловит своё нажатие, и iOS сдвигал лист).
            if (matchMedia('(hover: none)').matches) focusField(el, { keyboard: false });
            else { el.focus({ preventScroll: true }); el.select?.(); }
        }
    }

    settle(was) {
        const open = this.open;
        this.element.toggleAttribute('data-open', open);
        // Плашка действий страницы на ПК отходит от карточки (`html.detail-open` в kit/detail.css; не `body:has(.split[data-open])`:
        // такое правило пересчитывало стили на каждую вставку узла, 29.10.2026).
        document.documentElement.classList.toggle('detail-open', open);
        this.frameTarget.querySelectorAll('form:not([data-turbo-frame])').forEach((f) => { f.dataset.turboFrame = 'detail'; });
        this.mark();
        // Лист только что открылся — под ним появилось место (padding снизу), и выбранная строка встаёт над листом.
        if (open && !was) this.reveal(this.current);
        // Лист открывается на полэкрана; при смене строки остаётся, каким был.
        if (!open || !was) this.frameTarget.removeAttribute('data-full');
        if (!open) this.still();
        // Карточка ушла сама (строка ушла из вкладки, поток убрал фрейм) — её запись «Назад» тоже.
        if (!open && overlays.isOpen('detail')) overlays.shut('detail');
        this.rendering = false;
    }

    // Сдвиг полэкрана в px — из CSS (--sheet-half зарегистрирован длиной, kit/detail.css), чтобы снап кончался ровно там, где
    // лист встанет без сдвига в стиле.
    // До iOS 16.4 `@property` нет: значение приходит формулой («calc(32dvh - 56px)»), его меряем пробником (30.11.2026).
    get half() {
        const raw = getComputedStyle(this.frameTarget).getPropertyValue('--sheet-half').trim();
        if (/^-?[\d.]+px$/.test(raw)) return parseFloat(raw);
        if (!raw) return 0;
        const probe = document.createElement('div');
        probe.style.cssText = 'position:absolute;visibility:hidden;pointer-events:none;height:var(--sheet-half)';
        this.frameTarget.append(probe);
        const h = probe.getBoundingClientRect().height;
        probe.remove();
        return h || 0;
    }

    // Лист трогается с места: из покоя (коробка = видимая часть, без transform) — во весь экран и сдвиг transform на то
    // же место, кадр в кадр (data-moving, kit/detail.css). Выезд при открытии или прежний переход сняты, их место — в стиле:
    // иначе анимация открытия перебивала бы стиль жеста, а новый переход начинался бы не оттуда. y — px вниз от «во весь
    // экран»: место покоя плюс текущий сдвиг — из стиля, без раскладки; раскладка одна, в конце.
    pin() {
        const frame = this.frameTarget;
        const rest = frame.hasAttribute('data-moving') || frame.hasAttribute('data-full') || document.documentElement.classList.contains('kb-open') ? 0 : this.half;
        const y = rest + new DOMMatrixReadOnly(getComputedStyle(frame).transform).m42;
        frame.getAnimations().forEach((a) => a.cancel());
        frame.style.transition = 'none';
        frame.setAttribute('data-moving', '');
        frame.style.transform = `translateY(${y}px)`;
        frame.offsetHeight;
        return y;
    }

    // Лист едет к y (px вниз от «во весь экран») переходом transform за ms; по концу — then. Новое движение отменяет прежнее.
    glide(y, then, ms = 240) {
        const frame = this.frameTarget, token = this.motion = {};
        this.pin();
        frame.style.transition = `transform ${ms}ms var(--ease-sheet)`;
        frame.style.transform = `translateY(${y})`;
        let done = false;
        const end = (e) => {
            if (e && (e.target !== frame || e.propertyName !== 'transform')) return;
            frame.removeEventListener('transitionend', end);
            if (done || this.motion !== token) return;
            done = true;
            this.motion = null;
            then();
        };
        frame.addEventListener('transitionend', end);
        setTimeout(end, ms + 160);
        return token;
    }

    // Движение кончилось: лист снова в покое — коробкой там, где его ставит CSS (data-full или полэкрана), без transform;
    // своего перехода у листа в CSS нет, поэтому встаёт без анимации.
    still() {
        this.motion = null;
        this.frameTarget.removeAttribute('data-moving');
        this.frameTarget.style.transition = '';
        this.frameTarget.style.transform = '';
    }

    // Тянут за полосу: лист едет за пальцем (transform своим слоем, высота не меняется), отпустили — полэкрана, во весь
    // экран или закрыть, с учётом взмаха. 07.10.2026 (владелец: окна «норовят закрыться»): лист трогается после 8 px,
    // скорость — по последним 80 мс, а не по одному замеру, взмах добавляет до 120 px, и с полного экрана жест вниз ведёт
    // на половину — закрыть можно только с половины, вторым жестом.
    grab(event) {
        const frame = this.frameTarget;
        if (this.wide.matches || event.button > 0 || event.target.closest('a, button')) return;
        event.preventDefault();
        // С клавиатурой лист не тянут: жест убирает её, как у шторок.
        if (document.documentElement.classList.contains('kb-open')) { document.activeElement?.blur(); return; }
        const y0 = event.clientY, wasFull = frame.hasAttribute('data-full'), half = this.half;
        let h, off0, off, moving = false;
        const track = fling();
        // Палец лёг на полосу покоящегося листа — лист сразу во весь экран со сдвигом на то же место: раскладка и слой
        // готовы до первого кадра жеста, а не в нём. Не поехал — обратно в покой (still в up). Лист в движении (снап,
        // выезд) не трогаем, пока палец не поехал: нажатие не должно его останавливать.
        const ready = !this.motion && !frame.getAnimations().length;
        const take = () => {
            off0 = off = this.pin();
            // Высота — во весь экран, уже в движении: в покое на полэкрана коробка листа вдвое ниже.
            h = frame.offsetHeight;
        };
        if (ready) take();
        const start = () => {
            moving = true;
            this.motion = null;
            if (!ready) take();
        };
        const move = (e) => {
            if (!moving) { if (Math.abs(e.clientY - y0) < 8) return; start(); }
            off = Math.min(h, Math.max(0, off0 + e.clientY - y0));
            frame.style.transform = `translateY(${off}px)`;
            track.add(e.timeStamp, e.clientY);
        };
        const up = () => {
            removeEventListener('pointermove', move);
            removeEventListener('pointerup', up);
            removeEventListener('pointercancel', up);
            if (!moving) { if (ready) this.still(); return; }
            const speed = track.speed();
            // Куда метили — по видимой высоте листа: весь h, полэкрана h - half.
            const aim = h - off - Math.max(-120, Math.min(120, speed * 120)), mid = h - half;
            let to = aim > (mid + h) / 2 ? 'full' : aim > mid / 2 ? 'half' : 'gone';
            if (to === 'gone' && wasFull) to = 'half';
            // Бросили вниз — лист улетает с той скоростью, с какой бросили, а не доезжает свои 200 мс.
            if (to === 'gone') { this.close(Math.round(Math.max(80, Math.min(200, (h - off) / Math.max(speed, .5))))); return; }
            const full = to === 'full';
            this.glide(`${full ? 0 : half}px`, () => {
                frame.toggleAttribute('data-full', full);
                this.still();
            });
        };
        addEventListener('pointermove', move);
        addEventListener('pointerup', up);
        addEventListener('pointercancel', up);
    }

    // «Закрыть», жест вниз, Esc, нажатие по открытой строке. На телефоне лист сначала уезжает вниз, потом фрейм пустеет;
    // запроса нет — пустой фрейм и так известен, а ждать ответа сервера и было «закрывается рывком».
    async close(ms, viaHistory = false) {
        if (!this.open) { if (!viaHistory) overlays.shut('detail'); return; }
        if (!(await this.leave())) {
            // Отпустили бросок вниз и остались — лист возвращается на место.
            if (this.frameTarget.hasAttribute('data-moving')) this.glide(`${this.frameTarget.hasAttribute('data-full') ? 0 : this.half}px`, () => this.still());
            return;
        }
        this.opening = null;
        this.shut = true;
        clearTimeout(this.blankTimer);
        this.hold = this.pendingAdvance = false;
        // Запись «Назад» листа снимается шагом истории — он асинхронный. Адрес без ?peek пишем после него: на ПК (без
        // выезда листа) он ложился на запись листа, а шаг назад возвращал прежний адрес с ?peek — перезагрузка и «Назад»
        // снова открывали закрытую карточку (04.11.2026).
        const back = viaHistory ? Promise.resolve() : overlays.shut('detail');
        const empty = async () => {
            await back;
            // Пока шёл шаг назад, открыли другую строку — её не трогаем.
            if (!this.shut) return;
            const frame = this.frameTarget, url = new URL(location.href);
            frame.removeAttribute('src');
            frame.replaceChildren();
            url.searchParams.delete('peek');
            this.address(url);
            this.current?.removeAttribute('aria-selected');
            this.settle(true);
        };
        if (this.wide.matches || reduce.matches) { empty(); return; }
        this.glide('100%', empty, typeof ms === 'number' ? ms : 200).closing = true;
    }

    // Пока лист уезжал, открыли строку — он остаётся, едет новая карточка.
    keep() {
        if (this.motion?.closing) this.still();
    }

    key(event) {
        if (!this.open || document.querySelector('dialog:modal')) return;
        if (event.key === 'Escape') { this.close(); return; }
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
        if (event.target.closest?.('input, textarea, select, [contenteditable]')) return;
        event.preventDefault();
        this.step(event.key === 'ArrowDown' ? 1 : -1);
    }

    // Карточка строки, с которой уже ушли: обе в списке, а выбрана другая.
    passed(key) {
        const cur = this.current?.dataset.detailKey;
        return !!key && !!cur && key !== cur && this.rows.some((r) => r.dataset.detailKey === key);
    }

    // Её не вставляем. Был это ответ на «Сохранить» — его тост, ушедшая строка, числа, окно письма и перечитывание списка нужны
    // (второй раз сервер их не пришлёт), а адрес фрейма Turbo уже переставил на неё: вернуть выбранной строке. `advance` и `hold` —
    // про ту машину, эту они бы увели. Не сохранилось — красный тост с ошибкой, нажатие открывает ту машину (28.12.2026).
    skip(frame, key) {
        frame.querySelectorAll('turbo-stream').forEach((s) => { if (['toast', 'drop', 'count', 'rows', 'letters', 'reload'].includes(s.getAttribute('action'))) Turbo.renderStreamMessage(s.outerHTML); });
        const error = [...frame.querySelectorAll('.field-error')].find((n) => !n.hidden && n.textContent.trim())?.textContent.trim();
        const row = error && this.rows.find((r) => r.dataset.detailKey === key);
        if (row) {
            const url = this.urlFor(row), name = (row.querySelector('.cell-name') ?? row.querySelector('.cell-title, .card-title'))?.textContent.replace(/\s+/g, ' ').trim();
            window.toast?.(`${name ? `${name.slice(0, 60)}, не сохранено` : 'Не сохранено'}. ${error}`, { kind: 'danger', href: url.pathname + url.search });
        }
        setTimeout(() => {
            const row = this.current;
            if (!row || this.shut || this.chosen === row.dataset.detailKey) return;
            const url = this.urlFor(row);
            this.frameTarget.src = url.pathname + url.search;
        });
    }

    // Стрелки в полосе карточки и ↑/↓: соседняя строка.
    prev() { this.step(-1); }
    next() { this.step(1); }

    async step(delta) {
        const rows = this.rows, cur = this.current;
        // Открытой строки в списке уже нет (окно сделки осталось на машине, а строка ушла в другую вкладку): соседи — от её
        // прежнего места (`lastIndex`), а не с начала списка: ↓ — строка, вставшая на её место, ↑ — та, что была над ней.
        const at = cur ? rows.indexOf(cur) : (this.lastIndex ?? 0) - (delta > 0 ? 1 : 0);
        const row = rows[Math.min(rows.length - 1, Math.max(0, at + delta))];
        if (row && row !== this.current && await this.leave()) this.show(row);
    }

    // Оценили — следующий черновик без цены: дальше по таблице, иначе с начала; кончились — тост, со следующей
    // страницей списка — ссылкой на неё.
    // Оценённая строка могла уйти из списка («Без цены») — тогда дальше с её места.
    advance(quiet = false) {
        // Открыто письмо — к следующей после него (`onLetterClosed`). Вернуть: перешли ли к строке.
        if (this.keeping) { this.pendingAdvance = true; return true; }
        // Окно сделки или гаража — остаётся на машине (`staying`): после письма перечитается сам шаг (`onLetterClosed`).
        if (this.staying) return false;
        const rows = this.rows, cur = this.current;
        // Строка ушла раньше ответа (живое обновление), и окно уже на следующей (`follow`): второй раз не переходим.
        const moved = this.followed;
        this.followed = false;
        if (moved && cur?.hasAttribute('data-todo')) { this.show(cur); return true; }
        const from = cur ? rows.indexOf(cur) + 1 : (this.lastIndex ?? 0);
        const next = rows.slice(from).find((r) => r.hasAttribute('data-todo')) ?? rows.slice(0, from).find((r) => r.hasAttribute('data-todo') && r !== cur);
        if (next) {
            this.wantFocus = true;
            this.show(next);
            return true;
        }
        // После письма дел дальше нет — молча: окно остаётся на машине (`onLetterClosed`).
        if (quiet === true) return false;
        const more = document.querySelector('a[rel="next"]');
        // Кончились — куда дальше, говорит список (`data-advance-done`: «Без продажной цены» → «Оцененные»; без ссылки —
        // дальше не его шаг).
        const done = document.querySelector('[data-advance-done]');
        if (!more) { window.toast?.(done?.textContent || 'Все оценены', done?.getAttribute('href') ? { href: done.getAttribute('href') } : undefined); return; }
        const url = new URL(more.href);
        url.searchParams.set('peek', 'first');
        window.toast?.('На этой странице все оценены, дальше следующая', { href: url.pathname + url.search });
    }
}
