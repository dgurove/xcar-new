// Своё нажатие ещё в пути: проверка цены (`price-guard.js`) или отправка формы (`core/forms.js`). Дольше мгновения — окно машины бледнеет и
// не нажимается, сверху «Сохраняем…» до ответа. Живое обновление страницы это время ждёт (`live.js` busy): 28.12.2026 морф, пришедший
// между «Взять» и вопросом про цену, стирал вопрос, и нажатие пропадало молча («нажимаешь взять цену — виснет»).
const waits = new Set();
let toast = null;

export const sending = () => waits.size > 0;

/** Начать ждать; ответ — чем закончить (второй раз — ничего). Минута без ответа — заканчивается само. */
export function startSending(frame) {
    const wait = { frame };
    const show = () => {
        frame?.classList.add('is-sending');
        toast ??= window.toast?.('Сохраняем…', { sticky: true }) ?? null;
    };
    const stop = () => {
        if (!waits.delete(wait)) return;
        clearTimeout(wait.timer);
        clearTimeout(wait.limit);
        if (![...waits].some((other) => other.frame === frame)) frame?.classList.remove('is-sending');
        if (!waits.size) { toast?.close(); toast = null; }
    };
    // «Сохраняем…» уже на экране (проверка цены перешла в отправку) — не мигает.
    if (toast) show(); else wait.timer = setTimeout(show, 400);
    wait.limit = setTimeout(stop, 60_000);
    wait.stop = stop;
    waits.add(wait);
    return stop;
}

export const stopAll = () => [...waits].forEach((wait) => wait.stop());
