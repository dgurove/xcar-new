import { confirmSheet } from './confirm';
import { post } from './lib/http';
import { plural } from './lib/plural';
import { startSending } from './lib/sending';

// «Точно?» перед ценой продажи под вопросом (02.11.2026, владелец: Lexus RX 2610142042 — закупочная 3 200 000, вписали
// продажу 1 200 000 и опубликовали). Форма с `data-price-guard` до отправки спрашивает сервер (`/offers/price-check`,
// правило одно — `Margin::check`): `edit` — цены из формы против нынешних, `whole` — цены целиком (снова в продажу,
// переоценка), `publish` — публикация (номера галок `offers[]` или `data-price-guard-offer`; у формы состояния — только
// «Опубликовать»). Под вопросом — лист с «Да» и «Исправить»; «Да» — `price_ok=1` и та же отправка. Ответа нет — форма
// уходит как есть: сервер без согласия не пишет и сам ставит `price_ok` на повтор (ошибка `price_check`).
//
// «Установить метку „Уценка“?» (28.12.2026, владелец; `Offers\Markdown`) — тот же запрос отвечает и строкой `markdown`, если новая цена
// ниже прежней: второй лист после «Точно?». «Да, установить» | «Нет, без метки» уходят полем `markdown`; закрыли лист — цена не
// сохраняется. Режим `markdown` — только этот вопрос («Новая цена продажи»: «Точно?» у неё свой).
export function priceGuard() {
    window.addEventListener('submit', (event) => {
        const form = event.target;
        const mode = form?.dataset?.priceGuard;
        if (!mode || form.dataset.priceChecked || event.defaultPrevented) return;
        const data = new FormData(form, event.submitter ?? undefined);
        // Согласие на цену уже есть (ошибка `price_check`) — остаётся вопрос про метку; публикации и продаже из гаража спросить нечего.
        const agreed = data.get('price_ok') === '1';
        if (agreed && (mode === 'publish' || mode === 'sold')) return;
        if (mode === 'publish' && data.has('state') && data.get('state') !== 'open') return;
        // `data-price-guard-changed` — спрашивать, только когда цену продажи поправили (идущая публикация сделки: правят «Кому»).
        if ('priceGuardChanged' in form.dataset) {
            const asking = form.elements.namedItem('asking_price');
            if (asking && asking.value === asking.defaultValue) return;
        }
        // У формы галок другие кнопки (`formaction`: «Убрать из слота», «Удалить навсегда») — не публикация.
        const action = new URL(event.submitter?.hasAttribute('formaction') ? event.submitter.formAction : form.action, location.href).pathname;
        if (mode === 'publish' && !/\/(schedule|state)$/.test(action)) return;
        const body = priceBody(form, data, mode);
        if (!body) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const submitter = event.submitter;
        const checked = startSending(form.closest('turbo-frame#detail'));
        ask(body, mode, form.dataset.priceGuardUrl, agreed, checked).then((answer) => {
            if (!answer) return;
            // Согласие и ответ про метку — на эту отправку: Turbo собирает данные формы синхронно, дальше поля не нужны.
            const inputs = [put(form, 'price_ok', '1'), ...(answer.markdown === undefined ? [] : [put(form, 'markdown', answer.markdown)])];
            form.dataset.priceChecked = '1';
            try { form.requestSubmit(submitter?.form === form ? submitter : undefined); } finally { delete form.dataset.priceChecked; inputs.forEach((i) => i.remove()); }
        });
    }, { capture: true });
}

// Что спросить у сервера про цены формы; null — спрашивать нечего.
function priceBody(form, data, mode) {
    const body = new FormData();
    if (mode === 'sold') {
        // Продажа из гаража (12.11.2026): цена против закупочной сделки — адрес у формы (`data-price-guard-url`).
        if (!data.get('sold_price')) return null;
        body.append('sold_price', data.get('sold_price'));
    } else if (mode === 'publish') {
        const ids = form.dataset.priceGuardOffer ? [form.dataset.priceGuardOffer] : data.getAll('offers[]');
        if (!ids.length) return null;
        ids.forEach((id) => body.append('offers[]', id));
    } else {
        // Цена продажи — из поля, «Взять» оценку — суммой оценки; закупочная переоценки зовётся `price`.
        const floorKey = form.dataset.priceGuardFloor || 'floor_price';
        const whole = mode === 'whole' || data.get('then') === 'open';
        // Форма шлёт только тронутое (окно машины, страница опубликованной, `save_bar` partial) — и спрашиваем только про
        // тронутые цены (22.12.2026: сохранение пробега спрашивало «Наценка всего 1 %?» по нетронутой цене, которую тем временем
        // поменяли в базе, — сервер её и не получил бы).
        const partial = mode === 'edit' && !whole && form.dataset.saveBarPartialValue === 'true';
        const touched = (name) => { const el = form.elements.namedItem(name); return !partial || !el || !('defaultValue' in el) || el.value !== el.defaultValue; };
        const asking = form.dataset.priceGuardAsking ?? (touched('asking_price') ? data.get('asking_price') : null);
        const floor = data.has(floorKey) && touched(floorKey) ? data.get(floorKey) : null;
        if (partial && asking === null && floor === null) return null;
        body.append('offer', form.dataset.priceGuardOffer);
        if (asking !== null) body.append('asking_price', asking);
        if (floor !== null) body.append('floor_price', floor);
        // «Сохранить и опубликовать» редактора — цены целиком: публикуют и с прежней ценой под вопросом.
        if (whole) body.append('whole', '1');
    }
    return body;
}

// false — не сохранять; иначе ответ: `markdown` — '1' | '0', если про метку спросили.
async function ask(body, mode, url = '/offers/price-check', agreed = false, checked = null) {
    let reply = null;
    try {
        const r = await post(url, body, { quiet: true, timeout: 8000 });
        reply = r?.ok ? await r.json() : null;
    } catch { reply = null; }
    // Отправка формы идёт следом в том же такте — ожидание ей и достаётся.
    if (checked) setTimeout(checked);
    if (!agreed && mode !== 'markdown' && reply?.warnings?.length && !await sure(reply.warnings, mode)) return false;
    if (!reply?.markdown) return {};
    const markdown = await askMarkdown(reply.markdown);
    return markdown === null ? false : { markdown };
}

// Лист «Установить метку „Уценка“?»: '1' — да, '0' — без метки, null — закрыли. Им же пачка «Оценить из текста» (`valuation_controller`).
export async function askMarkdown(text) {
    const answer = await confirmSheet('Установить метку «Уценка»?', {
        text, label: 'Да, установить', alt: { label: 'Нет, без метки' }, only: true, danger: false,
    });
    return answer === 'ok' ? '1' : answer === 'alt' ? '0' : null;
}

// Тихое сохранение формы (`save_bar_controller.quiet`) идёт мимо `submit`: тот же вопрос про метку. undefined — не спрашивали, null — закрыли.
export async function markdownOf(form) {
    const mode = form.dataset.priceGuard;
    const body = mode === 'edit' ? priceBody(form, new FormData(form), mode) : null;
    if (!body) return undefined;
    const answer = await ask(body, 'markdown');
    return answer ? answer.markdown : null;
}

async function sure(warnings, mode) {
    const one = warnings.length === 1;
    const publish = mode === 'publish';
    // Ниже закупочной (20.12.2026, «железное правило», `Margin::asking`): не вопрос — лист только с «Исправить», сервер не пишет и с согласием.
    const blocked = warnings.filter((w) => w.block);
    if (blocked.length) {
        await confirmSheet(blocked.length === 1 ? blocked[0].title : `Цена продажи ниже закупочной у ${blocked.length} ${plural(blocked.length, ['ТС', 'ТС', 'ТС'])}`, {
            text: blocked.map((w) => (publish || blocked.length > 1 ? `${w.name}\n${w.text}` : w.text)).join('\n'),
            cancel: 'Исправить', warn: true, noOk: true,
        });
        return false;
    }
    return confirmSheet(one ? warnings[0].title : `Цена под вопросом у ${warnings.length} ${plural(warnings.length, ['ТС', 'ТС', 'ТС'])}`, {
        text: warnings.map((w) => (publish || !one ? `${w.name}\n${w.text}` : w.text)).join('\n'),
        label: publish ? 'Всё равно опубликовать' : mode === 'sold' ? 'Да, верно' : 'Да, сохранить',
        cancel: 'Исправить',
        danger: false,
        warn: true,
    });
}

// Ответ — скрытым полем формы (и у полей, приписанных к ней атрибутом form: им своё не нужно).
function put(form, name, value) {
    const input = document.createElement('input');
    Object.assign(input, { type: 'hidden', name, value });
    form.append(input);
    return input;
}

// Схема сделки не та, что обычно у поставщика (03.11.2026: Land Cruiser 781R приняли «через ПРАЙМ», а договор напрямую):
// форма с `data-scheme-guard`, у отмеченной схемы `data-ask` (`DealScheme::unusual`) — лист «Точно?» до отправки, «Да» —
// `scheme_ok=1` и та же отправка. Без скрипта сервер спросит сам ошибкой у схемы.
export function schemeGuard() {
    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form?.hasAttribute?.('data-scheme-guard') || form.dataset.schemeChecked || event.defaultPrevented) return;
        const ask = form.querySelector('input[name="scheme"]:checked')?.dataset.ask;
        if (!ask || new FormData(form).get('scheme_ok') === '1') return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const submitter = event.submitter;
        confirmSheet(ask, { label: 'Да, так и есть', cancel: 'Исправить', danger: false, warn: true }).then((ok) => {
            // «Исправить» — сегмент схемы (`x-deal.scheme`, отправка сразу по выбору) возвращается на прежнюю схему.
            if (!ok) { if (form.hasAttribute('data-controller') && form.dataset.controller.includes('autosubmit')) form.reset(); return; }
            const input = document.createElement('input');
            Object.assign(input, { type: 'hidden', name: 'scheme_ok', value: '1' });
            form.append(input);
            form.dataset.schemeChecked = '1';
            try { form.requestSubmit(submitter?.form === form ? submitter : undefined); } finally { delete form.dataset.schemeChecked; input.remove(); }
        });
    }, { capture: true });
}

// НДС поставщика при принятии выбран против подсказки (12.12.2026, ГАЗ 2824NE: Мигторг «собственник ФЛ, скорее без НДС», а нажали
// «С НДС» — сделка ушла через Р.О.С.): у отмеченного варианта `data-ask` (`money-form`, `Warnings::vatAgainstHint`) — «Точно?» до
// отправки; «Да» — та же отправка, дальше переспрос схемы (`schemeGuard` слушает после).
export function vatGuard() {
    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form?.querySelector || event.defaultPrevented) return;
        const picked = form.querySelector('input[name="supplier_vat"]:checked');
        // Подтверждённое значение помнится до смены выбора: иначе «Точно?» схемы (`schemeGuard`, тоже асинхронный) и НДС
        // переспрашивали бы друг за другом по кругу.
        if (!picked?.dataset.ask || form.dataset.vatOk === picked.value) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const submitter = event.submitter;
        confirmSheet(picked.dataset.ask, { label: 'Да, так и есть', cancel: 'Исправить', danger: false, warn: true }).then((ok) => {
            if (!ok) return;
            form.dataset.vatOk = picked.value;
            form.requestSubmit(submitter?.form === form ? submitter : undefined);
        });
    }, { capture: true });
}
