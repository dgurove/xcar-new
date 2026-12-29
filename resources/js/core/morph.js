// Сторож морфа: что живёт на клиенте и серверному HTML неизвестно, перерисовка страницы не трогает.
import { onMorphAttribute, onMorphElement } from '../lib/morph-guard';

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
