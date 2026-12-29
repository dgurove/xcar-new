// Потоки Turbo из ответов сервера: тост, следующая строка, окно писем, числа пилюль.
import * as Turbo from '@hotwired/turbo';
import { closeSheet } from '../sheet';
import { dropKey, refreshOwn, refreshPage, refreshRows } from '../live';
import { bump } from '../lib/bump';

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
