// Оболочка: Turbo делает из серверных страниц приложение, Stimulus отвечает за
// поведение на месте. Контроллеры лежат в ./controllers/<имя>_controller.js
// и подключаются по имени файла: photos_controller.js → data-controller="photos".
// Popover (меню, «⋯», подсказки полей, календарь на ПК) — только с iOS 17: на iOS 16 меню висели открытыми, а нажатие падало
// (30.11.2026). Полифил сам ничего не делает, где popover есть; копии правил `:popover-open` для него — `popoverClass` в vite.config.js.
import '@oddbird/popover-polyfill';
import { why as reloadWhy, reloadForBuild } from './reload-guard';
import * as Turbo from '@hotwired/turbo';
import { Application } from '@hotwired/stimulus';
import { touchPrefetch, prefetch } from './touch-prefetch';
import { confirmSheet } from './confirm';
import { closeSheet } from './sheet';
import { deferredSheets } from './lib/deferred-sheets';
import { netGuards } from './net';
import { netProbe } from './lib/net-probe';
import { shareWatch } from './lib/share-watch';
import { priceGuard, schemeGuard, vatGuard } from './price-guard';
import { live, dropKey, refreshOwn, refreshPage, refreshRows } from './live';
import { onMorphAttribute, onMorphElement } from './lib/morph-guard';
import { bump } from './lib/bump';
import './flip';
import { longPressMenu } from './longpress';
import { telSheet } from './tel';
import { setTheme, paintBar, chosenTheme } from './theme';
import { keyboardInset, focusField } from './keyboard';
import { actionRoom } from './lib/action-room';
import { watchTopTone } from './lib/top-tone';
import { onHide, onResume, RESUME } from './lib/resume';
import { scrollBehavior } from './lib/motion';
import { pullToRefresh } from './lib/pull';
import { loadLine } from './lib/load-line';
import { keepPosition, onScroll as onPageScroll, quietHover, scrollTop, scrollToY } from './lib/scroller';
import { keepPush } from './push-sync';
import { csrf } from './lib/http';
import { formReady } from './lib/form-ready';
import { loadTrix } from './lib/trix';
import avatarFallback from './lib/avatar-fallback';
import photoFallback from './lib/photo-fallback';
import { perf, watchDetailLayout } from './lib/perf';
import { sections } from './lib/sections';
import { visitGuard } from './lib/visit-guard';
import { setAddress } from './lib/address';
import { shape } from './lib/shape';
import { updating } from './lib/updating';
import { focusRing } from './lib/focus-ring';

// Потоки из ответа карточки строки (x-ui.row-card): тост flash-сообщения и «следующий без цены» (detail_controller).
Turbo.StreamActions.toast = function () {
    window.toast?.(this.dataset.message, window.flashOptions?.(this, document.getElementById('detail') ?? document) ?? this.dataset.kind);
};
Turbo.StreamActions.advance = function () {
    document.dispatchEvent(new CustomEvent('detail:advance'));
};
// Окно машины держит свою машину, пока открыто письмо (приняли «и написать письмо»): `detail_controller` `hold`.
Turbo.StreamActions.hold = function () {
    document.dispatchEvent(new CustomEvent('detail:keep'));
};
// Окно писем с черновиком из ответа карточки (x-ui.row-card, session letters — письмо вендору после «Принять»).
// Открываем, когда карточка встала: поток advance перед этим меняет адрес страницы (detail_controller#address
// переписывает верхнюю запись истории) — открытое раньше окно потеряло бы свою запись, и «Назад» увёл бы со списка.
// Карточка не грузится (дальше строк нет) — сразу; ответ не пришёл за 1,5 с — всё равно открываем (18.10.2026: окно ждали
// по 4 с, и казалось, что его нет).
Turbo.StreamActions.letters = function () {
    const url = this.getAttribute('url');
    const open = () => window.dispatchEvent(new CustomEvent('letters:open', { detail: { url } }));
    requestAnimationFrame(() => {
        const frame = document.getElementById('detail');
        if (!frame?.hasAttribute('busy')) { open(); return; }
        let done = false;
        const once = () => { if (!done) { done = true; requestAnimationFrame(open); } };
        frame.addEventListener('turbo:frame-load', once, { once: true });
        setTimeout(once, 1500);
    });
};
// Письмо из черновика ушло (MailController::send с then=close) — окно писем закрывается без перечитывания страницы.
Turbo.StreamActions['letters-close'] = function () {
    window.dispatchEvent(new CustomEvent('letters:close'));
};
// Окно действия парковки сделало своё (x-park.act-window, шаг done): окно закрывается, карточка строки перечитывается
// (из «Заявок» её ответ ведёт к следующей заявке — flash detail-advance), без карточки — страница. url — письмо вендору
// окном писем: в карточке — когда она встанет, в деле — адресом ?window=.
Turbo.StreamActions['act-done'] = function () {
    window.dispatchEvent(new CustomEvent('act:close'));
    const url = this.getAttribute('url');
    const frame = document.getElementById('detail');
    if (frame?.childElementCount) {
        const src = location.pathname + location.search;
        if (frame.getAttribute('src') === src) frame.reload(); else frame.src = src;
        if (url) Turbo.StreamActions.letters.call(this);
        return;
    }
    if (url) {
        const to = new URL(location.href);
        to.searchParams.set('window', url);
        Turbo.visit(to.pathname + to.search, { action: 'replace' });
        return;
    }
    Turbo.StreamActions.reload.call(this);
};
// Дело в карточке поменяло весь список (лента «Оплат»: строка уходит из «Надо сделать» в «Историю») — страница
// перечитывается морфом с той же карточкой. Штатный refresh Turbo молча пропускает, пока идёт визит фрейма карточки
// (у фрейма turbo-action="replace"), поэтому ждём его конца, но не дольше секунды.
Turbo.StreamActions.reload = function () {
    const go = (n) => (Turbo.session.navigator.currentVisit && n < 60 ? requestAnimationFrame(() => go(n + 1)) : Turbo.session.refresh(document.baseURI));
    go(0);
};
// Число у пилюли вкладки после дела в карточке: выросло — пилюля коротко вспыхивает, видно, куда уехала строка.
// Строка ушла из вкладки (ответ карточки, `detail-gone`): убрать её и вычесть из числа группы и итога экрана — как
// ушедшую при живом обновлении; голый `remove` оставлял числа старыми и пустую группу с заголовком.
Turbo.StreamActions.drop = function () {
    dropKey(this.getAttribute('key'));
};
// Окно денег и «Кому платит» сохранили (`DealController::moneyDone`, 20.12.2026): своя шторка закрывается, а её поля принимают
// сохранённое как исходное — морф «Продажи» следом рисует их по серверу (сторож морфа держит только набранное и не сохранённое).
// Окно денег под «Кому платит» не закрывается: набранное в нём остаётся, остальное встаёт по новой схеме.
Turbo.StreamActions['sheet-done'] = function () {
    const dialog = document.getElementById(this.getAttribute('target'));
    if (!(dialog instanceof HTMLDialogElement)) return;
    dialog.querySelectorAll('input, textarea').forEach((el) => { el.defaultValue = el.value; });
    dialog.querySelectorAll('form').forEach((f) => delete f.dataset.dirty);
    if (dialog.open) closeSheet(dialog);
};
// Ход сделки и прочее вокруг «Продажи» — тихо, когда человек отпустит экран: в окне машины — строка и окно (`refreshRows`), на
// странице — сама страница. Своё живое событие автор пропускает (запрос Turbo), поэтому зовём здесь.
Turbo.StreamActions['deal-fresh'] = function () {
    const key = this.getAttribute('key');
    if (key && document.querySelector('turbo-frame#detail [data-sale]')) refreshRows([key]);
    else refreshPage();
};

// Действие тронуло и другие строки (пачка из карточки, «Ответ по списку»): перечитать их, как свои.
Turbo.StreamActions.rows = function () {
    refreshOwn((this.getAttribute('keys') || '').split(','));
};

Turbo.StreamActions.count = function () {
    const n = Number(this.getAttribute('count')) || 0;
    this.targetElements.forEach((el) => {
        const was = Number(el.textContent.replace(/\D/g, '')) || 0;
        el.textContent = n ? String(n) : '';
        if (n > was) bump(el);
    });
};

const application = Application.start();
window.Stimulus = application;

// Outlets в проекте нет ни у одного контроллера, а Stimulus на каждое подключение контроллера перебирает все модули
// (их полтораста) и все подключённые контексты — дважды (18.11.2026, профиль «назад» в список плиток: 143 мс на телефоне).
// Пока outlets никто не объявил, наблюдатель за ними не заводится; объявит — работает как в библиотеке. Класса
// наблюдателя Stimulus наружу не отдаёт — прототип берётся у первого подключённого контроллера.
(function quietOutlets() {
    let modules = -1;
    let used = false;
    const anyOutlets = () => {
        const all = application.router.modules;
        if (all.length !== modules) { modules = all.length; used = all.some((m) => (m.definition.controllerConstructor.outlets ?? []).length > 0); }
        return used;
    };
    const patch = () => {
        const proto = Object.getPrototypeOf(application.router.contexts[0]?.outletObserver ?? null);
        if (!proto?.start) return false;
        const { start, refresh } = proto;
        proto.start = function () { if (anyOutlets()) start.call(this); else this.started = true; };
        proto.refresh = function () { if (anyOutlets()) refresh.call(this); };
        return true;
    };
    const tryPatch = () => { if (patch()) document.removeEventListener('turbo:load', tryPatch); };
    document.addEventListener('turbo:load', tryPatch);
})();

// Контроллеры, нужные только на своих экранах (чат, фото, сканер QR, подпись, редактор…), — отдельными кусками:
// грузятся, когда на странице появился их data-controller. Остальные — в основной сборке, сразу. «Кому показывать»
// (audience) — сразу (19.10.2026): шторка открывалась раньше куска и была пустой, правка из неё до формы не доходила.
// Галерея — сразу (22.10.2026): пока её кусок не пришёл, нажатие на кадр было ссылкой на картинку, и в приложении с экрана
// «Домой» она открывалась во весь экран без выхода. Не пришёл кусок — окно берёт новую сборку (reloadForBuild).
// Внутреннее CRM (лот, двойники, подсветка) — тоже кусками (07.11.2026): в сборке, которую получает partner.xcar.ru, их нет
// (сторож — `scripts/partner-lint.mjs`). Чат и черновик его поля — сразу (21.12.2026, Митрофанов на плохой связи: кусок чата не
// пришёл, iOS повторно его не просит, перезагрузку держал сторож петли — скрепка и «Отправить» молчали до закрытия приложения).
// Кусок не пришёл, а окно не перезагрузилось (раз в 30 с, петля) — тостом, раз на сеанс: молча мёртвые кнопки хуже.
const controllerName = (path) => path.match(/\/([\w-]+)_controller\.js$/)[1].replace(/_/g, '-');
const controllers = import.meta.glob(['./controllers/*_controller.js', '!./controllers/{photos,qr_release,share,passkey,vin,editor,combobox,login,tariff_form,car_text,drop_empty,valuation,date,export,yard_editor,lot_field,lots_island,twins,glow,ice,purchase_intro,stepper}_controller.js'], { eager: true });
for (const [path, module] of Object.entries(controllers)) application.register(controllerName(path), module.default);
const lazy = new Map(Object.entries(import.meta.glob('./controllers/{photos,qr_release,share,passkey,vin,editor,combobox,login,tariff_form,car_text,drop_empty,valuation,date,export,yard_editor,lot_field,lots_island,twins,glow,ice,purchase_intro,stepper}_controller.js')).map(([path, load]) => [controllerName(path), load]));
const loadLazy = (root) => {
    for (const [name, load] of lazy) {
        const selector = `[data-controller~="${name}"]`;
        if (!root.matches?.(selector) && !root.querySelector?.(selector)) continue;
        lazy.delete(name);
        // Редактор письма без своего куска не ломается — пишут в запасное поле (`x-ui.editor`); перезагрузка стёрла бы набранное.
        load().then((module) => application.register(name, module.default)).catch(() => {
            lazy.set(name, load);
            if (name !== 'editor' && !reloadForBuild()) chunkLost();
        });
    }
};
let chunkWarned = false;
const chunkLost = () => {
    if (chunkWarned) return;
    chunkWarned = true;
    window.toast?.('Не загрузилось, нужно закрыть приложение и открыть снова', 'danger');
};
loadLazy(document.documentElement);
new MutationObserver((records) => {
    if (!lazy.size) return;
    for (const r of records) {
        if (r.type === 'attributes') loadLazy(r.target);
        else r.addedNodes.forEach((node) => node.nodeType === 1 && loadLazy(node));
    }
}).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-controller'] });

// Полоса — только у долгих визитов: с префетчем на touchstart быстрые укладываются в 400 мс.
Turbo.config.drive.progressBarDelay = 400;
// Сама полоса — линией по нижнему краю капсулы таб-бара, на ПК — текущей капсулы раздела (`lib/load-line.js`).
loadLine();
// data-turbo-confirm — своей шторкой, не системным диалогом.
// Пустой data-turbo-confirm у кнопки — «без подтверждения», даже если оно стоит на форме (сохранить поля ТС в форме шага).
Turbo.config.forms.confirm = (message, form, submitter) => (message === '' ? Promise.resolve(true) : confirmSheet(message, { form, submitter }));

// Морф бережёт то, что живёт на клиенте и серверному HTML неизвестно:
// open у диалогов (блок в потоке, открытая шторка), точки и подгрузка кадров,
// поле с фокусом или набранным текстом (тосты — постоянный узел, морф их обходит).
// Зовётся на каждый атрибут каждого элемента — сначала имя атрибута, `matches` только для своих.
onMorphAttribute((event) => {
    const el = event.target;
    let keep = false;
    switch (event.detail.attributeName) {
        case 'open': keep = el instanceof HTMLDialogElement; break;
        case 'loading': keep = el.dataset.framesTarget === 'frame'; break;
        case 'class': keep = el.classList.contains('card-dot'); break;
        // Блок ключа открывает JS; серверный `hidden` при морфе его бы снова спрятал.
        case 'hidden': keep = el.matches('[data-controller~="passkey"]'); break;
        // Режим поиска лупой ставит JS; морф по live-обновлению его бы снял.
        case 'data-searching': keep = el.matches('[data-controller~="live-search"]'); break;
        // Своя проверка формы (formCheck): без novalidate вернулся бы пузырь Safari.
        case 'novalidate': case 'data-check': keep = el instanceof HTMLFormElement; break;
    }
    if (keep) event.preventDefault();
});
onMorphElement((event) => {
    const el = event.target;
    // Фрейм в открытой модальной шторке (окно письма после «Принять», окно приёма парковки) грузит то, что поставил
    // клиент: морф страницы снимал ему src — запрос обрывался, окно оставалось заготовкой (18.10.2026).
    if (el instanceof HTMLElement && el.matches('turbo-frame') && el.closest('dialog')?.matches(':modal')) event.preventDefault();
    // Открытый ответ на письмо (фрейм `reply*` без src, редактор грузит нажатие «Ответить»): живое обновление окна приходило с
    // пустым фреймом и стирало редактор — «жму, поле прыгает и всё встаёт на свои места» (30.11.2026, Лиза).
    if (el.matches('turbo-frame[id^="reply"]') && el.childElementCount && !el.dataset.replySent && !event.detail.newElement?.childElementCount && !event.detail.newElement?.getAttribute('src')) event.preventDefault();
    if (el === document.activeElement && el.matches('input, textarea, select')) event.preventDefault();
    if (el.matches('input, textarea') && el.value !== el.defaultValue) event.preventDefault();
});
// Письмо из фрейма ответа ушло — дальше морф снова властен над фреймом (сторож выше его больше не держит).
addEventListener('turbo:submit-end', (e) => {
    const frame = e.target.closest?.('turbo-frame[id^="reply"]');
    if (frame && e.detail.success) frame.dataset.replySent = '1';
});
touchPrefetch();
perf();
watchDetailLayout();
visitGuard();
sections({ onStale: () => refreshPage() });
cleanLaunchAddress();
shape();
pressFeedback();
inPageAnchors();
netGuards();
netProbe();
shareWatch();
priceGuard();
vatGuard();
schemeGuard();
live();
updating();
focusRing();
imageFade();
freshness();
keepSideScroll();
lazyInSnapshot();
keepPush();
focusInvalid();
formCheck();
// Кнопка неактивна, пока форма не готова (`form[data-ready]`, 21.12.2026).
formReady();
formFree();
plainEditor();
warmEditor();
enterNext();
relaunchScroll();
keepPosition();
quietHover();
stalePage();
keyboardInset();
avatarFallback();
photoFallback();
actionRoom();
deferredSheets();
watchTopTone();
// Экран приложения (`x-ui.shell`) — классом у `<html>` (`has-shell`, ставит и сервер в `x-ui.layout`): `:has()` у корня пересчитывал бы
// стили страницы на каждую вставку узла. Turbo меняет только `<body>` — класс переставляется до отрисовки нового.
document.addEventListener('turbo:before-render', (e) => document.documentElement.classList.toggle('has-shell', e.detail.newBody.classList.contains('app-shell')));
systemTheme();
headerState();
activePillIntoView();
haptics();
neighbourDirection();
noticeSeen();
offerRead();
longPressMenu();
// Номер телефона — окошко «Скопировать / Позвонить» вместо звонка сразу (11.11.2026, `tel.js`).
telSheet();
timerDone();
transitionsWhenAnimated();
noZoom();

// View Transitions роняют промис, когда вкладка скрыта или переход перебит
// следующим: страница при этом в порядке, в консоли этому не место.
window.addEventListener('unhandledrejection', (event) => {
    if (['InvalidStateError', 'AbortError'].includes(event.reason?.name) && /transition/i.test(event.reason?.message || '')) {
        event.preventDefault();
    }
});

// Нажатое держится, пока не приедет экран: класс is-pending на карточке, строке,
// кнопке или табе с момента turbo:click до рендера (стили — блок «нажатие» в app.css).
// Кнопка отправки получает aria-busy — кольцо вместо текста. Ссылка или GET-форма
// из открытой шторки закрывает её сама: при morph-визите Turbo диалог не трогает.
function pressFeedback() {
    const clear = () => document.querySelectorAll('.is-pending').forEach((el) => el.classList.remove('is-pending'));
    document.addEventListener('turbo:click', (event) => {
        event.target.closest('.card, .row, .chat-row, .search-link, .stat, .pill, .btn, .tab, .header-btn')?.classList.add('is-pending');
        const dialog = event.target.closest('dialog[open]');
        if (!dialog?.matches(':modal')) return;
        const link = event.target.closest('a[href]');
        // Ссылка во фрейм внутри той же шторки (окно писем: «Ответить», шаблон) — фрейм и грузится, шторка живёт.
        const frame = link?.closest('turbo-frame');
        const into = link?.dataset.turboFrame ?? frame?.getAttribute('target') ?? frame?.id;
        if (frame && dialog.contains(frame) && into && into !== '_top' && dialog.querySelector(`#${CSS.escape(into)}`)) return;
        // Запись шторки в истории снимается до визита, иначе «назад» вернёт на шторку.
        event.preventDefault();
        event.detail.originalEvent.preventDefault();
        closeSheet(dialog).then(() => Turbo.visit(event.detail.url, { action: link?.dataset.turboAction || 'advance' }));
    });
    // press:clear — запрос остановлен без отрисовки (429 в net.js): нажатое иначе так и висело бы бледным.
    for (const name of ['turbo:before-render', 'turbo:load', 'turbo:fetch-request-error', 'turbo:before-cache', 'press:clear']) document.addEventListener(name, clear);
    // Нажатие на плитку или строку-ссылку — класс is-pressed под пальцем, вместо .card:has(a:active): тот WebKit
    // пересчитывал у всех плиток на каждое касание. Палец поехал (прокрутка) — нажатия нет.
    let pressed = null;
    const release = () => { pressed?.classList.remove('is-pressed'); pressed = null; };
    document.addEventListener('pointerdown', (event) => {
        release();
        const link = event.target.closest?.('a[href]');
        const host = link?.closest('.card, .row');
        if (!host) return;
        if (host.matches('.card') ? (link.parentElement === host || link.closest('.card-media, .card-title')) : link.parentElement === host) {
            pressed = host;
            host.classList.add('is-pressed');
        }
    }, { passive: true });
    for (const name of ['pointerup', 'pointercancel']) document.addEventListener(name, release, { passive: true });
    addEventListener('scroll', release, { capture: true, passive: true });
    // Форма, что уже отправляется, второй раз не уходит: двойной тап, Enter, отправка из скрипта (меню, autosubmit,
    // дата, «Сохранить изменения») — Turbo на повторе отменил бы первый запрос, а тот к серверу уже мог дойти.
    // GET (фильтр, поиск) — как прежде, новый заменяет старый. Минута без ответа — замок снимается сам.
    document.addEventListener('turbo:submit-start', (event) => {
        event.detail.formSubmission.submitter?.setAttribute('aria-busy', 'true');
        if (event.detail.formSubmission.method.toLowerCase() !== 'get') event.target.dataset.sending = String(Date.now());
    });
    document.addEventListener('turbo:submit-end', (event) => { delete event.target.dataset.sending; });
    // Ответа нет дольше мгновения — видно, что идёт (07.12.2026, Андрей: «жму „Взять“ — нихера не происходит»; ответ шёл 5 с,
    // экран стоял как был, он уходил к следующей машине): окно машины бледнеет и не нажимается, сверху «Сохраняем…» до ответа.
    // Письмо («Отправить», `compose_send_controller`) показывает своё.
    // Снимается слушателем на самой форме, а не на document (08.12.2026, Андрей: окно Haval бледное, ничего не нажать): живое
    // обновление успевало заменить форму до ответа, `turbo:submit-end` уходил с оторванного узла и до document не всплывал —
    // окно оставалось «Сохраняем…» навсегда, на всех машинах. Подстраховка — новая страница или минута без ответа.
    const sending = new Set();
    const settle = (wait) => {
        if (!sending.delete(wait)) return;
        clearTimeout(wait.timer);
        clearTimeout(wait.limit);
        wait.toast?.close();
        if (![...sending].some((other) => other.frame === wait.frame)) wait.frame?.classList.remove('is-sending');
    };
    document.addEventListener('turbo:submit-start', (event) => {
        const form = event.target;
        if (event.detail.formSubmission.method.toLowerCase() === 'get' || form.matches?.('[data-controller~="compose-send"]')) return;
        const frame = form.closest('turbo-frame#detail');
        const wait = { frame };
        wait.timer = setTimeout(() => {
            frame?.classList.add('is-sending');
            wait.toast = window.toast?.('Сохраняем…', { sticky: true });
        }, 400);
        wait.limit = setTimeout(() => settle(wait), 60_000);
        sending.add(wait);
        form.addEventListener('turbo:submit-end', () => settle(wait), { once: true });
    });
    document.addEventListener('turbo:load', () => [...sending].forEach(settle));
    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form?.dataset?.sending || Date.now() - Number(form.dataset.sending) > 60_000) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, { capture: true });
    // GET-форма (фильтры, поиск) из открытой шторки: запись шторки снимается из истории
    // до отправки, иначе «назад» после фильтра вернёт адрес без содержимого.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        const dialog = form.closest?.('dialog[open]');
        if (!dialog?.matches(':modal') || (form.method || 'get').toLowerCase() !== 'get') return;
        event.preventDefault();
        event.stopPropagation();
        const submitter = event.submitter;
        closeSheet(dialog).then(() => form.requestSubmit(submitter ?? undefined));
    }, true);
    document.addEventListener('turbo:submit-end', (event) => event.detail.formSubmission.submitter?.removeAttribute('aria-busy'));

    // POST из шторки: ответ — редирект на тот же адрес, Turbo делает morph, а
    // open у диалога морф бережёт — шторка оставалась висеть. Успешная отправка
    // закрывает её, кроме случая, когда сервер снова просит её открыть (ошибки формы).
    let submittedSheet = null;
    document.addEventListener('turbo:submit-end', (event) => {
        const form = event.target;
        const dialog = form.closest?.('dialog[open]');
        // Ответ потоком закрывает свою шторку сам (`sheet-done`): иначе первая же отрисовка потом закрыла бы чужую открытую.
        if (event.detail.fetchResponse?.contentType?.startsWith('text/vnd.turbo-stream')) return;
        if (event.detail.success && dialog?.matches(':modal') && (form.method || 'get').toLowerCase() !== 'get') submittedSheet = dialog;
    });
    document.addEventListener('turbo:before-render', (event) => {
        const dialog = submittedSheet;
        submittedSheet = null;
        if (!dialog?.open) return;
        const fresh = dialog.id ? event.detail.newBody?.querySelector(`#${CSS.escape(dialog.id)}`) : null;
        if (fresh?.dataset.sheetOpenValue !== 'true') closeSheet(dialog);
    });
}

// Android: долгое нажатие по фото и хрому не открывает меню Chrome «Открыть в новой вкладке».
document.addEventListener('contextmenu', (event) => {
    if (event.target.closest('.tabbar, .header, .action-bar, .photo-strip, .pack-strip, [data-gallery-target="strip"]')) event.preventDefault();
});

// Якорь на той же странице: плавно и без записи в историю («Смотреть предложения»).
function inPageAnchors() {
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href^="#"]');
        const target = link && link.hash.length > 1 && document.getElementById(decodeURIComponent(link.hash.slice(1)));
        if (!target) return;
        event.preventDefault();
        target.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
    });
}

// Кадры появляются плавно: незагруженным img — is-loading до load, из кэша — сразу.
function imageFade() {
    const mark = () => document.querySelectorAll('.card-media img, .photo-cell img, [data-gallery-target="strip"] img').forEach((img) => {
        if (!img.complete) img.classList.add('is-loading');
    });
    document.addEventListener('turbo:load', mark);
    document.addEventListener('turbo:render', mark);
    const done = (event) => event.target.classList?.remove('is-loading');
    document.addEventListener('load', done, true);
    document.addEventListener('error', done, true);
}

// Снимок «назад» старше 2 мин и возврат из фона дольше минуты — тихий replace:
// морф на месте с сохранением прокрутки, заодно свежие csrf-token и темы live.
// 2 мин, а не 10 с: карточки и так живут по Mercure, а открыть ТС, почитать и вернуться — не повод
// перерисовывать весь список заново («Назад» должен быть мгновенным).
// Только на списках и не под руками: открытая шторка или правка формы — не трогаем. Догруженная лента — тоже (ответ
// принёс бы одну первую порцию). Другой экран, оставленный надолго (больше 10 мин, на ночь), — тоже перечитывается.
// Ими же «потянуть вниз» (lib/pull.js): тянуть можно везде, где не под руками.
// Снимок страницы для «Назад» Turbo делает копией (`cloneNode`), а Chrome у отсоединённой копии качает все ленивые
// картинки сразу: уход из каталога тянул 550 кадров, которых никто не увидит (аудит 20.10.2026). Перед снимком у ещё не
// загруженных ленивых картинок адрес уходит в data-, на показе снимка возвращается — дальше они ленивые, как были.
function lazyInSnapshot() {
    document.addEventListener('turbo:before-cache', () => {
        for (const img of document.querySelectorAll('img[loading="lazy"]')) {
            if (img.complete && img.naturalWidth) continue;
            if (img.hasAttribute('srcset')) { img.dataset.lazySrcset = img.getAttribute('srcset'); img.removeAttribute('srcset'); }
            if (img.hasAttribute('src')) { img.dataset.lazySrc = img.getAttribute('src'); img.removeAttribute('src'); }
        }
    });
    const back = () => {
        for (const img of document.querySelectorAll('img[data-lazy-src], img[data-lazy-srcset]')) {
            if (img.dataset.lazySrcset) img.setAttribute('srcset', img.dataset.lazySrcset);
            if (img.dataset.lazySrc) img.setAttribute('src', img.dataset.lazySrc);
            delete img.dataset.lazySrc; delete img.dataset.lazySrcset;
        }
    };
    document.addEventListener('turbo:render', back);
    document.addEventListener('turbo:load', back);
}

// «Назад» возвращает и прокрутку вбок: снимок Turbo копирует разметку, а scrollLeft лент плиток, широких таблиц, пилюль
// и кадров плитки в копию не переходит — полки сайта вставали к началу. Порядок лент на странице — ключ.
function keepSideScroll() {
    const SIDE = '.cards-shelf, .table-box, .pills, .card-strip';
    const saved = new Map();
    let restore = false;
    // Адрес снимка — свой: на «Назад» location уже новый, когда Turbo снимает уходящую страницу.
    let shown = location.href;
    // Где стоит лента — пишется, когда её листают (18.11.2026): чтение `scrollLeft` у всех лент перед снимком было
    // принудительной раскладкой уходящей страницы — около 100 мс на телефоне на каждом переходе.
    const moved = new WeakMap();
    addEventListener('scroll', (e) => { if (e.target.nodeType === 1 && e.target.matches(SIDE)) moved.set(e.target, e.target.scrollLeft); }, { capture: true, passive: true });
    document.addEventListener('turbo:before-cache', () => {
        const at = [...document.querySelectorAll(SIDE)].map((el) => moved.get(el) ?? 0);
        if (at.some(Boolean)) saved.set(shown, at); else saved.delete(shown);
    });
    document.addEventListener('turbo:visit', (e) => { restore = e.detail.action === 'restore'; });
    document.addEventListener('turbo:load', () => {
        shown = location.href;
        const at = restore ? saved.get(location.href) : null;
        restore = false;
        if (!at) return;
        document.querySelectorAll(SIDE).forEach((el, i) => { if (at[i]) el.scrollTo({ left: at[i], behavior: 'instant' }); });
    });
}

// Запуск с иконки: адрес из манифеста несёт метку `app=1` (сервер по ней ставит cookie «установлено» и рисует страницу
// сразу, без редиректа — `MarkInstalled`). В адресе она не нужна: память раздела и «Назад» живут под чистым адресом.
function cleanLaunchAddress() {
    const clean = () => {
        const url = new URL(location.href);
        if (url.searchParams.get('app') !== '1') return;
        url.searchParams.delete('app');
        setAddress(url);
    };
    document.addEventListener('turbo:load', clean);
}

function freshness() {
    const cachedAt = new Map();
    let action = null;
    const calm = () => !document.querySelector('form[data-dirty], dialog:modal, [data-controller~="endless"][data-extended]')
        && !document.activeElement?.matches('input, textarea, select, [contenteditable]');
    const quiet = () => document.querySelector('.cards, [data-list], [data-fresh-on-back]') && calm();
    // Метка — чтобы net.js не перечитывал токен отдельным запросом: его принесёт этот же ответ.
    // Следующим тактом, а не прямо в обработчике `turbo:load`: визит, начатый в нём, Turbo тут же забывает (навигатор,
    // закончив прежний, стирает ссылку на текущий), и следующий переход не мог его отменить — перечитывание доезжало
    // и рисовало покинутый раздел поверх нового (18.11.2026, «застревает в разделе», `lib/visit-guard.js`). За такт человек
    // мог уйти — перечитываем только тот экран, для которого решили.
    const refresh = () => {
        const url = location.href;
        setTimeout(() => {
            if (location.href !== url || Turbo.navigator.currentVisit) return;
            window.xcarRefreshedAt = Date.now();
            Turbo.visit(url, { action: 'replace' });
        }, 0);
    };
    // Адрес снимка — свой: на «Назад» location уже прежний, когда Turbo снимает уходящую страницу, и время ложилось
    // не той странице (возвращённый список всегда казался свежим).
    let shown = location.href;
    // Окно строки и догруженные строки меняют адрес без визита (`lib/address.js`) — снимок ляжет под новым.
    document.addEventListener('address:change', (event) => { shown = event.detail.url; });
    document.addEventListener('turbo:before-cache', () => cachedAt.set(shown, Date.now()));
    document.addEventListener('turbo:visit', (event) => { action = event.detail.action; });
    document.addEventListener('turbo:load', () => {
        shown = location.href;
        // Лента уведомлений и список чатов — сразу: точки «не прочитано» в снимке остались от времени до прочтения.
        const stale = document.querySelector('[data-fresh-on-back]') || Date.now() - (cachedAt.get(location.href) ?? Date.now()) > 120_000;
        if (action === 'restore' && stale && quiet()) refresh();
        action = null;
    });
    onResume((away) => { if ((away > 60_000 && quiet()) || (away > 600_000 && calm())) refresh(); }, RESUME.page);
    pullToRefresh(refresh, () => !document.querySelector('form[data-dirty], dialog:modal')
        && !document.activeElement?.matches('input, textarea, select, [contenteditable]'));
}

// Ошибка валидации приводит к полю: после морфа с preserve-scroll человек стоит у
// «Сохранить», а красное поле — вне экрана.
// Ошибка сервера бывает у x-ui.field (.field-invalid), у строки анкеты (.form-row.is-invalid) и голой подписью
// .field-error под своим полем — поле тогда ближайшее перед ней. Фрейм (кроме карточки строки — у неё своё) — так же.
const typed = 'input:not([type=hidden]), select, textarea';
function firstInvalid(root) {
    const bad = root.querySelector('.field-invalid .field-input, .form-row.is-invalid input, .form-row.is-invalid select');
    if (bad) return bad;
    // Скрытая подпись — место под ошибку, а не ошибка (диапазоны наценки, 08.11.2026: редактор партнёра на телефоне
    // открывался прокрученным к ним).
    const note = [...root.querySelectorAll('.field-error')].find((n) => !n.hidden && n.textContent.trim() !== '');
    for (let el = note?.previousElementSibling; el; el = el.previousElementSibling) {
        const field = el.matches(typed) ? el : el.querySelector(typed);
        if (field) return field;
    }
    return null;
}

function focusInvalid() {
    // В шторке на телефоне — без фокуса: клавиатуры без нажатия нет, а поле в фокусе потом уже не ловит своё нажатие.
    const show = (root) => { const bad = firstInvalid(root); if (bad) focusField(bad, { keyboard: false }); };
    document.addEventListener('turbo:load', () => show(document));
    document.addEventListener('turbo:frame-load', (e) => { if (e.target.id !== 'detail') show(e.target); });
}

// Запасное поле письма (`x-ui.editor`, 04.12.2026): пока Trix не пришёл, пишут в обычный textarea без имени — ввод кладёт текст в
// скрытое поле редактора строками, как Trix (`Template::html`: абзац — `<div>`, строка — `<br>`), сервер не отличает. Начали писать
// (или встали в поле) — `editor-kept`: Trix его уже не подменит. Здесь, в основной сборке: кусок редактора может и не прийти.
function plainEditor() {
    const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    const html = (text) => text.trim().split(/\n{2,}/).map((p) => `<div>${p.split('\n').map(esc).join('<br>')}</div>`).join('<div><br></div>');
    const keep = (e) => {
        const area = e.target;
        if (!(area instanceof HTMLTextAreaElement) || !('editorPlain' in area.dataset)) return;
        const box = area.closest('.editor-wait, .editor-kept');
        box?.classList.replace('editor-wait', 'editor-kept');
        if (e.type !== 'input') return;
        const input = box?.querySelector('input[type="hidden"]');
        if (!input) return;
        input.value = html(area.value);
        input.dispatchEvent(new Event('change', { bubbles: true }));
    };
    document.addEventListener('focusin', keep);
    document.addEventListener('input', keep);
    // Trix объявил свои элементы — новые окна письма сразу с ним, без вспышки запасного поля (`.editor-wait` в app.css).
    customElements.whenDefined('trix-editor').then(() => document.documentElement.classList.add('trix-ready'));
}

// Прогрев редактора там, где пишут письма (CRM, XCAR Mail, парковка; 04.12.2026: кусок редактора пришёл через 16 с после
// «Ответить»): в простое после загрузки — кусок `editor` и Trix, чтобы к нажатию они уже были.
function warmEditor() {
    if (!document.body.matches('.surface-crm, .surface-park')) return;
    const go = () => {
        const load = lazy.get('editor');
        if (load) {
            lazy.delete('editor');
            load().then((module) => application.register('editor', module.default)).catch(() => lazy.set('editor', load));
        }
        loadTrix().catch(() => {});
    };
    if ('requestIdleCallback' in window) requestIdleCallback(go, { timeout: 4000 }); else setTimeout(go, 1500);
}

// Поля, что стоят внутри чужой формы, но не её данные (28.10.2026, разбор «Заполните поле» у письма): панель
// форматирования Trix (её диалог ссылки — `required` поле «Адрес»: открыли ссылку и спрятали панель «Aa» — пустое
// невидимое поле держало отправку письма, а `href` уходил вместе с письмом) и шторка выбора человека `x-people.pick`
// внутри формы вывоза, договора, исполнителя (`data-form-free`: её «+ Новый …» с почтой и телефоном собирает свои поля
// сам и шлёт JSON — неверная почта там держала форму-хозяина, а `_person[…]` уходили с ней мусором). Атрибут `form` на
// несуществующий id отвязывает поле от формы: форма его не проверяет и не отправляет, сам он работает как прежде.
// Новое такое место — `data-form-free` у обёртки, а не обход в проверке форм.
function formFree() {
    const FREE = ':is(trix-toolbar, [data-form-free]) :is(input, select, textarea, button)';
    const detach = (el) => { if (!el.hasAttribute('form')) el.setAttribute('form', 'form-free'); };
    const free = (root) => {
        if (root.matches?.(FREE)) detach(root);
        root.querySelectorAll?.(FREE).forEach(detach);
    };
    free(document);
    // Trix строит панель уже после вставки редактора, шторки приходят потоками и фреймами.
    new MutationObserver((records) => {
        for (const r of records) for (const node of r.addedNodes) if (node.nodeType === 1) free(node);
    }).observe(document.documentElement, { childList: true, subtree: true });
}

// Своя проверка форм вместо пузыря Safari «Заполните это поле»: формам noValidate (при загрузке, новым из потоков и
// фреймов, при касании), на отправке — checkValidity(). Первое неверное поле получает фокус и ошибку словами там же,
// где её рисует сервер: в x-ui.field — .field-invalid и .field-error в конце поля, в строке .form-row — is-invalid и
// .form-row-error, у голого поля — строкой под ним (под рядом, если поле стоит в ряду с кнопкой). Текст — из
// data-check-text поля, иначе общий. Ввод снимает ошибку. novalidate в разметке и formnovalidate у кнопки — без проверки.
function formCheck() {
    const own = (form) => form instanceof HTMLFormElement && 'check' in form.dataset;
    const mark = (form) => {
        if (!(form instanceof HTMLFormElement) || own(form) || form.hasAttribute('novalidate')) return;
        form.dataset.check = '';
        form.noValidate = true;
    };
    const markAll = (root) => root?.querySelectorAll?.('form').forEach(mark);
    markAll(document);
    document.addEventListener('turbo:load', () => markAll(document));
    new MutationObserver((records) => {
        for (const r of records) r.addedNodes.forEach((node) => {
            if (node.nodeType !== 1) return;
            if (node.tagName === 'FORM') mark(node);
            else if (node.firstElementChild) markAll(node);
        });
    }).observe(document.documentElement, { childList: true, subtree: true });
    const touched = (event) => mark(event.target.closest?.('button, input, select, textarea')?.form ?? event.target.closest?.('form'));
    document.addEventListener('focusin', touched, true);
    document.addEventListener('pointerdown', touched, true);

    const signs = (n) => (n % 10 === 1 && n % 100 !== 11 ? 'знака' : 'знаков');
    const day = (value) => (/^\d{4}-\d{2}-\d{2}/.test(value) ? value.slice(0, 10).split('-').reverse().join('.') : value);
    const text = (el) => {
        const v = el.validity, dated = ['date', 'datetime-local', 'month', 'time'].includes(el.type);
        if (v.valueMissing) {
            if (el.dataset.checkText) return el.dataset.checkText;
            if (el.type === 'checkbox') return 'Нужна галка';
            if (el.type === 'radio' || el.tagName === 'SELECT') return 'Вариант не выбран';
            if (el.type === 'file') return 'Нужен файл';
            return 'Нужно заполнить';
        }
        if (v.typeMismatch) return el.type === 'email' ? 'Почта с ошибкой' : el.type === 'url' ? 'Ссылка с ошибкой' : 'Значение с ошибкой';
        if (v.tooShort) return `Не короче ${el.minLength} ${signs(el.minLength)}`;
        if (v.tooLong) return `Не длиннее ${el.maxLength} ${signs(el.maxLength)}`;
        if (v.rangeUnderflow) return `${dated ? 'Не раньше' : 'Не меньше'} ${day(el.min)}`;
        if (v.rangeOverflow) return `${dated ? 'Не позже' : 'Не больше'} ${day(el.max)}`;
        if (v.badInput) return dated ? 'Дата с ошибкой' : 'Нужно число';
        if (v.customError) return el.validationMessage;
        return el.title || 'Значение с ошибкой';
    };

    // Поле → как снять его ошибку.
    const shown = new Map();
    const clear = (el) => { shown.get(el)?.(); shown.delete(el); };
    const row = (node) => { const s = getComputedStyle(node); return s.display.includes('flex') && !s.flexDirection.startsWith('column'); };
    const show = (el) => {
        for (let d = el.closest('details:not([open])'); d; d = d.parentElement?.closest('details:not([open])')) d.open = true;
        const message = text(el);
        // Поле не видно — тостом, и с его названием: «Заполните поле» без него не говорило, какое.
        if (!el.getClientRects().length) {
            const name = el.labels?.[0]?.textContent?.trim() || el.getAttribute('aria-label') || el.placeholder || '';
            window.toast?.(name ? `${message}: ${name}` : message, 'danger');
            return;
        }
        const undo = [];
        const flag = (node, cls) => { if (node.classList.contains(cls)) return; node.classList.add(cls); undo.push(() => node.classList.remove(cls)); };
        const say = (box, selector, make) => {
            let note = box.querySelector(selector);
            if (note) { const was = note.textContent; undo.push(() => { note.textContent = was; }); }
            else { note = make(); box.append(note); undo.push(() => note.remove()); }
            note.textContent = message;
        };
        const box = el.closest('.field, .form-row');
        if (box?.matches('.form-row')) {
            flag(box, 'is-invalid');
            say(box, '.form-row-error', () => Object.assign(document.createElement('span'), { className: 'form-row-error' }));
        } else if (box) {
            flag(box, 'field-invalid');
            say(box, ':scope > .field-error', () => Object.assign(document.createElement('p'), { className: 'field-error' }));
        } else {
            // Голое поле: под ним, галка — под своей подписью, переключатели — под всей группой, поле в ряду — под рядом
            // (форма-ряд «поле и кнопка» — под формой).
            let anchor = ['checkbox', 'radio'].includes(el.type) ? el.closest('label') ?? el : el;
            if (el.type === 'radio' && el.name) {
                const group = [...document.getElementsByName(el.name)].filter((r) => r.form === el.form);
                while (anchor.parentElement && !group.every((r) => anchor.contains(r))) anchor = anchor.parentElement;
            }
            while (anchor !== el.form && anchor.parentElement && row(anchor.parentElement)) anchor = anchor.parentElement;
            const note = Object.assign(document.createElement('p'), { className: 'field-error', textContent: message });
            // Под подписью галки или рядом — с их отступом слева, как серверная ошибка.
            if (anchor !== el) note.style.paddingInlineStart = getComputedStyle(anchor).paddingInlineStart;
            anchor.after(note);
            // Вплотную к полю, как серверная ошибка (6 px), каким бы ни был зазор между строками формы.
            const parent = getComputedStyle(anchor.parentElement);
            const gap = /flex|grid/.test(parent.display) ? parseFloat(parent.rowGap) || 0 : 0;
            const below = parseFloat(getComputedStyle(anchor).marginBottom) || 0;
            note.style.marginTop = `${6 - gap - below}px`;
            // Отступ поля снизу (mb-3 у заметки) переходит к ошибке: следующая строка не прилипает к ней.
            if (below) note.style.marginBottom = `${below}px`;
            undo.push(() => note.remove());
        }
        el.setAttribute('aria-invalid', 'true');
        undo.push(() => el.removeAttribute('aria-invalid'));
        shown.set(el, () => undo.forEach((fn) => fn()));
        focusField(el);
    };

    // Раньше Turbo и обработчиков формы: неверная форма не отправляется вовсе, как с проверкой браузера.
    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (!own(form) || event.submitter?.formNoValidate) return;
        for (const el of [...shown.keys()]) if (el.form === form || !el.isConnected) clear(el);
        // Чужие поля внутри формы (панель Trix, «+ Новый …») к ней не относятся вовсе — `formFree`.
        const bad = [...form.elements].find((el) => el.willValidate && !el.validity.valid);
        if (!bad) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        show(bad);
    }, true);
    const fix = (event) => {
        const el = event.target;
        if (shown.has(el)) clear(el);
        else if (el.type === 'radio') for (const k of [...shown.keys()]) if (k.name === el.name && k.form === el.form) clear(k);
    };
    document.addEventListener('input', fix, true);
    document.addEventListener('change', fix, true);
}

// Enter в поле с enterkeyhint="next" из разметки (логин) переводит к следующему пустому полю формы (паролю), а не
// отправляет её; следующее заполнено (пароль подставил менеджер паролей) — отправляет. У форм с next_controller свои правила.
function enterNext() {
    const SKIP = ['hidden', 'checkbox', 'radio', 'submit', 'button', 'file', 'image', 'reset'];
    document.addEventListener('keydown', (event) => {
        const el = event.target;
        if (event.key !== 'Enter' || event.defaultPrevented || event.isComposing || el.tagName !== 'INPUT' || el.getAttribute('enterkeyhint') !== 'next') return;
        const form = el.form;
        if (!form || form.matches('[data-controller~="next"]')) return;
        const fields = [...form.elements];
        const next = fields.slice(fields.indexOf(el) + 1).find((f) => f.matches('input, select, textarea') && !SKIP.includes(f.type) && !f.disabled && f.getClientRects().length);
        if (!next || next.value !== '') return;
        event.preventDefault();
        focusField(next);
    });
}

// Приложение выгрузили из фона и открыли заново — страница грузится с нуля, а
// человек стоял на тридцатой карточке. Позиция пишется при уходе в фон и
// возвращается только на полной загрузке того же адреса, если ей меньше получаса.
function relaunchScroll() {
    const key = () => 'scroll:' + location.href;
    const save = () => { try { localStorage.setItem(key(), JSON.stringify({ y: scrollTop(), at: Date.now() })); } catch {} };
    onHide(save);
    window.addEventListener('pagehide', save);
    const nav = performance.getEntriesByType('navigation')[0];
    // back_forward — «Назад» браузера на страницу, загруженную целиком (пришли в чат по пушу и вернулись): окно браузер
    // вернул бы сам, а листается у нас #scroller.
    if (!['navigate', 'reload', 'back_forward'].includes(nav?.type)) return;
    try {
        const saved = JSON.parse(localStorage.getItem(key()) || 'null');
        if (saved && Date.now() - saved.at < 30 * 60 * 1000 && saved.y > 0) requestAnimationFrame(() => scrollToY(saved.y));
        for (const k of Object.keys(localStorage)) {
            if (!k.startsWith('scroll:') && !k.startsWith('draft:')) continue;
            const at = JSON.parse(localStorage.getItem(k) || '{}').at ?? 0;
            if (Date.now() - at > 24 * 3600 * 1000) localStorage.removeItem(k);
        }
    } catch {}
}

// Turbo оборачивает в view transition каждый визит, хотя едут только соседи по списку (data-nav-dir). Перетекание фото
// плитки в кадр галереи (hero) снято 18.11.2026: пара не складывалась никогда (`data-offer-page` стоял не на body), а
// кадр плитки с именем включал переход вида на каждом «плитка → страница» — снимок всего экрана впустую и принудительная
// раскладка на клике (`offsetLeft`). Снимок без анимации не нужен, а в установленном приложении iOS 26–27 вредит: viewport там
// короче экрана на верхний вырез, и снимок таб-бара встаёт по другой высоте — бар подпрыгивает на каждом
// переходе. Turbo спрашивает мету текущей страницы до рендера; новая страница приносит её обратно.
function transitionsWhenAnimated() {
    document.addEventListener('turbo:visit', () => {
        const animated = 'navDir' in document.documentElement.dataset;
        document.querySelector('meta[name="view-transition"]')?.setAttribute('content', animated ? 'same-origin' : 'none');
    });
}

// Зума в интерфейсе нет (15.10.2026, владелец: «в приложениях не бывает зума»): viewport его запрещает, а touch-action —
// щипок и двойное касание (app.css), но вкладка Safari viewport-запрет не слушает. Жест WebKit отменяется у всей страницы;
// просмотр фото (PhotoSwipe) и документа (docs/zoom.js) масштабируют своё по касаниям, жест им не нужен. Ключ прежней
// плашки замера ?vp=1 стирается: она висела у тех, кто её однажды включил.
function noZoom() {
    for (const type of ['gesturestart', 'gesturechange', 'gestureend']) document.addEventListener(type, (e) => e.preventDefault(), { passive: false });
    try { localStorage.removeItem('vp'); } catch {}
}

// Таймер дошёл до нуля: всё, что помечено data-closes-with-timer, гаснет сразу
// (форма цены, кнопка «Подтвердить»), а через три секунды перечитывается — сервер решает по времени (bidsOpen),
// состояния «закрыт» нет. Таймер в строке списка — только его строки (`refreshRows`): у списка CRM часы в каждой строке,
// и весь список (28 тыс. узлов) перерисовывался на каждом истёкшем сроке (аудит 20.10.2026). Вне строк — страница.
function timerDone() {
    let planned = null;
    const keys = new Set();
    let page = false;
    document.addEventListener('timer:done', (e) => {
        const row = e.target.closest?.('[data-detail-key]');
        if (row && !row.closest('turbo-frame#detail, dialog')) keys.add(row.dataset.detailKey);
        else page = true;
        // Мягкий срок («только вам» эксклюзива) приём не закрывает: только перечитать.
        if (!e.target.hasAttribute?.('data-timer-soft')) document.querySelectorAll('[data-closes-with-timer]').forEach((el) => {
            if (el.matches('button, a')) { el.classList.add('btn-quiet'); el.classList.remove('btn-accent'); el.setAttribute('aria-disabled', 'true'); el.style.pointerEvents = 'none'; }
            else el.hidden = true;
        });
        if (!e.target.hasAttribute?.('data-timer-soft')) document.querySelectorAll('[data-shows-when-closed]').forEach((el) => { el.hidden = false; });
        clearTimeout(planned);
        planned = setTimeout(() => {
            if (document.querySelector('form[data-dirty], dialog:modal')) return;
            if (page) Turbo.visit(location.href, { action: 'replace' });
            else if (keys.size) refreshRows([...keys]);
            keys.clear();
            page = false;
        }, 3000);
    });
}

// Пока тема не выбрана руками (cookie нет) — следуем за системой, в том числе на лету; после переходов Turbo сверяем
// цвет строки состояния с классом на <html>.
function systemTheme() {
    // Выбор, сделанный до cookie, жил в localStorage: переносим его в cookie один раз.
    let saved = null;
    try { saved = localStorage.getItem('theme'); localStorage.removeItem('theme'); } catch {}
    // Экран мог прийти из кэша воркера с прежней темой — cookie важнее.
    const chosen = chosenTheme();
    if (chosen) setTheme(chosen === 'dark', false);
    else if (saved === 'dark' || saved === 'light') setTheme(saved === 'dark');
    else paintBar();
    matchMedia('(prefers-color-scheme: dark)').addEventListener('change', (e) => { if (!chosenTheme()) setTheme(e.matches, false); });
    // Turbo подменяет мету ответом сервера — без cookie там светлая; render идёт и у визита, и у морфа.
    document.addEventListener('turbo:render', paintBar);
}

// Шапка знает, что под ней: is-scrolled — страница сдвинута (волосяная линия). Заголовка экрана в шапке нет — там всегда
// логотип (22.10.2026, владелец).
function headerState() {
    // Та же метка у стекла под часами: в покое оно не размывает (классом, а не `:has()` по соседу).
    const onScroll = () => {
        const scrolled = scrollTop() > 4;
        document.getElementById('header')?.classList.toggle('is-scrolled', scrolled);
        document.querySelector('body > .top-glass')?.classList.toggle('is-scrolled', scrolled);
    };
    onPageScroll(onScroll);
    // После отрисовки — следующим кадром: чтение прокрутки прямо в обработчике заставляло браузер разложить новую
    // страницу раньше времени (и ещё раз после остальных обработчиков).
    let frame = 0;
    const later = () => { if (!frame) frame = requestAnimationFrame(() => { frame = 0; onScroll(); }); };
    document.addEventListener('turbo:load', later);
    document.addEventListener('turbo:render', later);
}

// Активная пилюля ленты — в кадре, а не за краем экрана.
function activePillIntoView() {
    const show = () => document.querySelectorAll('.pills [aria-current], .segment-row [aria-current]').forEach((el) => {
        const row = el.closest('.pills, .segment-row');
        if (!row || row.scrollWidth <= row.clientWidth) return;
        // Уже целиком в кадре (с полем ленты) — не трогаем: иначе первая пилюля прилипает к краю экрана.
        const pad = parseFloat(getComputedStyle(row).paddingLeft) || 0;
        const left = el.offsetLeft - row.offsetLeft, right = left + el.offsetWidth;
        if (left - pad >= row.scrollLeft && right + pad <= row.scrollLeft + row.clientWidth) return;
        row.scrollLeft = left - (row.clientWidth - el.offsetWidth) / 2;
    });
    // Следующим кадром: замер ширины ленты прямо в обработчике загрузки заставлял браузер разложить новую страницу
    // раньше времени (18.11.2026); в кадре раскладка всё равно считается, и пилюля встаёт до отрисовки.
    document.addEventListener('turbo:load', () => requestAnimationFrame(show));
}

// Экран из кэша воркера (запуск с иконки) старше 5 с — тихий replace-morph:
// свежие карточки, csrf-token, темы live; выход — воркер забывает экраны.
// Экран из кэша — прошлой сборки, а свежий уже другой (21.10.2026, Макаров и Тужиков: после выкладки «Предложения» на
// iPhone перезагружались по кругу, а брошенные запросы по 1 МБ висели на сервере до 500): Turbo сам перезагрузил бы
// страницу, но воркер снова отдал бы ту же старую копию — запись свежей не успевала. Копия этой страницы стирается из
// кэша воркера до перезагрузки, и она приходит из сети.
function freshBuild() {
    const mine = document.querySelector('meta[name="build"]')?.content;
    const here = location.pathname + location.search;
    const check = async (event) => {
        const response = event.detail.fetchResponse?.response;
        const url = response ? new URL(response.url) : null;
        if (!url || url.pathname + url.search !== here) return;
        document.removeEventListener('turbo:before-fetch-response', check);
        const build = response.headers.get('X-Build');
        if (!mine || !build || build === mine) return;
        event.preventDefault();
        try {
            for (const key of await caches.keys()) if (key.startsWith('pages-')) await (await caches.open(key)).delete(location.href);
        } catch {}
        reloadWhy('build');
        location.reload();
    };
    document.addEventListener('turbo:before-fetch-response', check);
}

function stalePage() {
    const nav = performance.getEntriesByType('navigation')[0];
    if (['navigate', 'reload'].includes(nav?.type) && !window.reloadStorm) {
        const at = Number(document.querySelector('meta[name="rendered-at"]')?.content || 0) * 1000;
        if (at && Date.now() - at > 5_000 && navigator.onLine !== false) {
            setTimeout(() => { window.xcarRefreshedAt = Date.now(); freshBuild(); Turbo.visit(location.href, { action: 'replace' }); }, 300);
        }
    }
    document.addEventListener('turbo:submit-start', (event) => {
        if (new URL(event.target.action, location.href).pathname === '/logout') navigator.serviceWorker?.controller?.postMessage({ forgetPages: true });
    });
    // На одном телефоне сменился человек (вошёл другой без явного выхода, истекла
    // сессия) — экраны прежнего из кэша воркера не должны всплыть первым кадром.
    const watchUser = () => {
        const id = document.querySelector('meta[name="user-id"]')?.content || '';
        let last = null;
        try { last = localStorage.getItem('xcar.user'); localStorage.setItem('xcar.user', id); } catch { return; }
        if (last !== null && last !== id) navigator.serviceWorker?.controller?.postMessage({ forgetPages: true });
    };
    document.addEventListener('turbo:load', watchUser);
}

// Тактильный отклик: настоящее касание по невидимому switch (.haptic) в табе и
// закладке даёт тик на iPhone; его клик наружу не идёт, а change становится
// кликом по хозяину — таб-бар и Turbo видят обычный тап. Android — короткая вибрация.
// Чипы (.choice) и галочки — сами switch, им ничего пробрасывать не надо.
function haptics() {
    document.addEventListener('click', (event) => {
        if (event.target.matches?.('input.haptic')) event.stopPropagation();
    }, true);
    document.addEventListener('change', (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.hasAttribute('switch')) return;
        if (!/iphone|ipad/i.test(navigator.userAgent)) navigator.vibrate?.(8);
        if (!input.classList.contains('haptic')) return;
        event.stopPropagation();
        input.checked = false;
        // Фокус на невидимой галке не держим (Chromium и Android ставят его нажатием, а таб-бар постоянный — фокус переживал
        // переход): «человек в поле ввода» — и живое обновление страницы ждало следующего касания (`live.js` busy).
        input.blur();
        const host = input.parentElement;
        host?.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, view: window }));
    }, true);
}

// Соседи по списку: «предыдущее» уезжает вправо (как назад), «следующее» — влево;
// data-nav-dir читает CSS переходов, снимается после рендера.
function neighbourDirection() {
    document.addEventListener('turbo:click', (event) => {
        const rel = event.target.closest('a[rel="prev"], a[rel="next"]')?.rel;
        if (rel) document.documentElement.dataset.navDir = rel;
    });
    document.addEventListener('turbo:load', () => delete document.documentElement.dataset.navDir);
}

// «Просмотрено» на карточках сайта (`ReadOffer`): открыли предложение с карточки или строки списка — метка встаёт сразу
// (снимок Turbo для «Назад» уже с ней), а сервер узнаёт маячком: страницу и окно строки Turbo часто берёт из предзагрузки,
// и настоящий запрос до сервера не доходит. Закладка, «Подтвердить», стрелки кадров — не открытие.
function offerRead() {
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        const card = link?.closest('[data-viewed-key]');
        if (!card || card.hasAttribute('data-viewed')) return;
        const n = card.dataset.viewedKey;
        const href = link.getAttribute('href');
        if (!new RegExp(`(/offers/${n}|[?&]peek=${n})([?#&]|$)`).test(href)) return;
        card.setAttribute('data-viewed', '');
        const body = new FormData();
        body.append('_token', csrf());
        navigator.sendBeacon(`/offers/${n}/read`, body);
    }, true);
}

// Уведомление открывает объект сразу (без промежуточной страницы); прочитанность
// уходит маячком, чтобы переход не ждал.
function noticeSeen() {
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[data-notice]');
        if (!link) return;
        const body = new FormData();
        body.append('_token', csrf());
        if (link.dataset.noticeVia) body.append('via', link.dataset.noticeVia);
        navigator.sendBeacon(`/account/notifications/${link.dataset.notice}/opened`, body);
        // Прочитано сразу: точка гаснет (в ленте — прозрачной, чтобы текст не съехал), заголовок — обычным.
        link.querySelectorAll('.rounded-full.bg-accent').forEach((dot) => dot.classList.replace('bg-accent', 'bg-transparent'));
        link.querySelector('.flex-1.font-medium')?.classList.remove('font-medium');
    }, true);
}
