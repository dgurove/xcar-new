import { openSheet, closeSheet, outside } from './sheet';

// Подтверждение своей шторкой вместо window.confirm («crm.xcar.ru says»):
// вопрос заголовком, кнопка с глаголом («Удалить», «Отклонить», «Выдать») и
// «Отмена»; data-turbo-confirm-text у формы — абзац под вопросом, data-turbo-confirm-quote
// (+ -quote-by) — цитата с подписью, например комментарий менеджера. options.label и options.cancel — свои подписи кнопок
// («Не сохранять?» → «Закрыть» / «Остаться», sheet.js dismiss). options.alt — третья кнопка между ними ({ label, danger }:
// «Сохранить изменения?» → «Сохранить» / «Не сохранять» / «Остаться», как в iOS); с ней ответ — 'ok' | 'alt' | false.
// { strong: true } — вторая такая же главная, как первая (11.12.2026, «Отказаться…»: оба пути — отказ, оба красные).
// Глагол — data-turbo-confirm-label у нажатой кнопки (у кнопки со своим подтверждением, как строка
// «в документе …»), иначе у формы, иначе подпись нажатой кнопки, иначе первое слово вопроса. Опасное — btn-danger, если кнопка была
// опасной или вопрос начинается с «Удалить»/«Отклонить»/«Отменить»/«Снять».
// options.text — абзац под вопросом из JS; options.warn — янтарный знак над вопросом (цена ниже порога, 26.10.2026).
// Turbo зовёт confirmSheet через Turbo.config.forms.confirm, контроллеры — сами.
export function confirmSheet(message, options = {}) {
    const { form, submitter } = options;
    const label = options.label || submitter?.dataset?.turboConfirmLabel || form?.dataset.turboConfirmLabel || shortText(submitter) || message.trim().split(/\s+/)[0].replace(/[?,.!]+$/, '');
    // «Да» красным и у кнопки с `data-turbo-confirm-danger` (19.11.2026, отказы `Offers\Warnings`: вопрос «Вы уверены?» глагола не несёт).
    const danger = options.danger ?? (submitter?.matches?.('.btn-danger, .text-danger') || submitter?.dataset?.turboConfirmDanger !== undefined || /^(удалить|отклонить|отменить|снять)/i.test(message));

    return new Promise((resolve) => {
        document.getElementById('confirm')?.remove();
        const d = document.createElement('dialog');
        d.id = 'confirm';
        // Алерт iOS 26 (16.12.2026): окно по центру и на телефоне (`sheet-center`), заголовок и текст по левому краю, кнопки капсулами —
        // две рядом («Отмена» слева, глагол справа), три и длинные — столбиком, главная сверху.
        d.className = 'sheet sheet-center sheet-alert';
        d.dataset.turboTemporary = '';
        d.innerHTML = `
            <h2 class="mb-5 text-lg"></h2>
            <p class="-mt-3 mb-5 whitespace-pre-line text-ink-muted" data-text hidden></p>
            <blockquote class="-mt-2 mb-5 border-l-2 border-surface-3 pl-3 text-ink-muted" data-quote hidden><span data-quote-text></span> <cite class="block text-sm text-ink-dim not-italic" data-quote-by></cite></blockquote>
            <div class="alert-acts">
                <button type="button" class="btn ${danger ? 'btn-danger' : 'btn-accent'}" data-ok></button>
                <button type="button" class="btn" data-alt hidden></button>
                <button type="button" class="btn btn-quiet" data-cancel></button>
            </div>`;
        d.querySelector('h2').textContent = message;
        if (options.warn) d.querySelector('h2').insertAdjacentHTML('beforebegin', '<span class="confirm-warn" aria-hidden="true">!</span>');
        d.querySelector('[data-ok]').textContent = label;
        // Отказ без «да» (`noOk`, 20.12.2026: цена продажи ниже закупочной) — одна кнопка «нет».
        if (options.noOk) d.querySelector('[data-ok]').hidden = true;
        // Длинное «Да, подтвердить за 1 410 000 ₽» выталкивало «Ещё подумаю» за край окна (27.11.2026): кнопки не уже надписи,
        // не влезли в ряд — «нет» переносится строкой ниже.
        // Своё «нет» и у формы (18.11.2026, «Запросить счёт…»: «Нет, оплатим обычным способом») — data-turbo-confirm-cancel.
        d.querySelector('[data-cancel]').textContent = options.cancel || submitter?.dataset?.turboConfirmCancel || form?.dataset.turboConfirmCancel || 'Отмена';
        if (options.alt) {
            const alt = d.querySelector('[data-alt]');
            alt.textContent = options.alt.label;
            if (options.alt.strong) alt.classList.add(danger ? 'btn-danger' : 'btn-accent');
            else alt.classList.add('btn-quiet', ...(options.alt.danger ? ['text-danger'] : []));
            alt.hidden = false;
            // Два равных ответа без «Отмены» (`only`, 28.12.2026, метка «Уценка»: «Да, установить» | «Нет, без метки») — в ряд; лист закрывают мимо или Esc.
            if (options.only) d.querySelector('[data-cancel]').hidden = true;
            // Три кнопки — столбиком, главная сверху, как алерт iOS («Отмена» в ряд не помещалась, 11.10.2026).
            else alt.parentElement.classList.add('is-stack');
        }
        // Абзац — и у нажатой кнопки (19.11.2026, окна «Вы уверены?», `Offers\Warnings`), как подпись и «Отмена».
        const text = options.text || submitter?.dataset?.turboConfirmText || form?.dataset.turboConfirmText;
        if (text) { const p = d.querySelector('[data-text]'); p.textContent = text; p.hidden = false; }
        const quote = form?.dataset.turboConfirmQuote;
        if (quote) {
            const q = d.querySelector('[data-quote]');
            q.querySelector('[data-quote-text]').textContent = `«${quote}»`;
            q.querySelector('[data-quote-by]').textContent = form.dataset.turboConfirmQuoteBy ? `— ${form.dataset.turboConfirmQuoteBy}` : '';
            q.hidden = false;
        }
        document.body.append(d);

        let answer = false;
        d.querySelector('[data-ok]').addEventListener('click', () => { answer = options.alt ? 'ok' : true; closeSheet(d); });
        d.querySelector('[data-alt]').addEventListener('click', () => { answer = 'alt'; closeSheet(d); });
        d.querySelector('[data-cancel]').addEventListener('click', () => closeSheet(d));
        d.addEventListener('click', (e) => { if (outside(d, e)) closeSheet(d); });
        d.addEventListener('cancel', (e) => { e.preventDefault(); closeSheet(d); });
        d.addEventListener('close', () => { d.remove(); resolve(answer); });
        openSheet(d, { history: false });
        if (!matchMedia('(hover: none)').matches) d.querySelector(options.only ? '[data-ok]' : '[data-cancel]').focus();
    });
}

function shortText(el) {
    const text = el?.textContent?.replace(/\s+/g, ' ').trim();
    return text && text.length <= 24 ? text : '';
}
