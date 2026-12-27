import { Controller } from '@hotwired/stimulus';
import { openSheet, closeSheet, dismiss, backdrop } from '../sheet';
import { popped, togglePop } from '../lib/pop';

// Поповер вместо шторки (x-ui.sheet anchor) — на ПК с мышью; меню действий «⋯» (`.sheet-actions`) — на любой ширине: в iOS 26
// оно растёт из самой кнопки, а не шторкой снизу с «Отменой» (16.12.2026, владелец: «доп меню в iOS не так»).
const POP = matchMedia('(min-width: 1024px) and (pointer: fine)');
const isMenu = (d) => d.classList.contains('sheet-actions');

// Шторка на <dialog>. Открывается кнопкой в том же контроллере, событием
// (например deal:open@window) или сразу, если сервер вернул форму с ошибками
// (data-sheet-open-value). inflow — медиазапрос, при котором диалог стоит в
// потоке карточкой, а не шторкой (блок сделки на широком экране).
// anchor (data-sheet-anchor у диалога) — на ПК с мышью тот же диалог поповером у нажатой кнопки (чипы фильтра):
// popover="auto" в top layer, без затемнения; клик мимо и Esc закрывают его сами, записи в истории нет.
export default class extends Controller {
    static targets = ['dialog'];
    static values = { inflow: String };

    connect() {
        if (this.hasInflowValue && this.inflowValue) {
            this.media = matchMedia(this.inflowValue);
            this.onMedia = () => this.place();
            this.media.addEventListener('change', this.onMedia);
            this.place();
        }
        if (this.dialogTarget.dataset.sheetOpenValue === 'true') this.open();
        // POST → redirect на ту же страницу Turbo делает морфом: контроллер не переподключается, а сервер
        // просит открыть шторку (выданная ссылка, ошибки формы) — открываем после морфа.
        this.onMorph = () => {
            if (this.hasDialogTarget && this.dialogTarget.dataset.sheetOpenValue === 'true' && !this.dialogTarget.open) this.open();
        };
        document.addEventListener('turbo:morph', this.onMorph);
    }

    disconnect() {
        this.media?.removeEventListener('change', this.onMedia);
        document.removeEventListener('turbo:morph', this.onMorph);
        this.unpop();
        // Turbo сносит поддерево целиком — диалога может уже не быть, и обращение к цели роняло консоль.
        if (this.hasDialogTarget && this.dialogTarget.open) this.dialogTarget.close();
    }


    // В потоке — открыт немодально; иначе закрыт до вызова open().
    place() {
        const d = this.dialogTarget;
        if (this.media.matches) {
            if (d.open) d.close();
            // show() ставит фокус на первую кнопку диалога: в потоке это кольцо на «полной цене» сразу после загрузки.
            const was = document.activeElement;
            d.show();
            if (d.contains(document.activeElement) && !d.contains(was)) document.activeElement.blur();
        } else if (d.open && !d.matches(':modal')) {
            d.close();
        }
    }

    // Клавиатура выезжает только там, где поле помечено autofocus (поиск, пустая сумма — «Ссылка на оплату»);
    // остальные формы открываются целиком.
    open(event) {
        if (this.media?.matches) return;
        const d = this.dialogTarget;
        if ('sheetAnchor' in d.dataset && (POP.matches || isMenu(d)) && 'showPopover' in d) { this.pop(event); return; }
        openSheet(this.dialogTarget);
    }

    // «×» и «‹» шапки — просьба человека: набранное в форме листа без вопроса не теряется (dismiss). Остальные
    // кнопки с sheet#close (действие, после которого лист не нужен, «Отменить» со сбросом) закрывают сразу.
    close(event) {
        if (this.media?.matches) { this.dialogTarget.close(); this.dialogTarget.show(); return; }
        if (popped(this.dialogTarget)) { this.dialogTarget.hidePopover(); return; }
        if (event?.currentTarget instanceof Element && event.currentTarget.matches('.sheet-close')) dismiss(this.dialogTarget);
        else closeSheet(this.dialogTarget);
    }

    // Шторка действий «⋯» (`x-ui.more`, 12.11.2026): нажали пункт — шторка закрывается, а само действие пункта (форма,
    // событие другой шторки, ссылка) идёт своим ходом: событие клика пункта уже отработало, всплытие дошло сюда.
    item(event) {
        if (event.target instanceof Element && event.target.closest('.menu-item')) this.close();
    }

    backdrop(event) {
        backdrop(this.dialogTarget, event);
    }

    // Поповер у нажатой кнопки (её капсулы — у чипа с «×» кнопка внутри), `lib/pop.js`. Меню действий растёт из угла самой кнопки
    // (кнопка «перетекает» в меню, iOS 26), остальное — под ней.
    pop(event) {
        const d = this.dialogTarget, menu = isMenu(d);
        const trigger = event?.currentTarget instanceof Element ? event.currentTarget : null;
        if (!trigger) { openSheet(d); return; }
        if (d.open) d.close();
        if (!this.onToggled) {
            // Закрыт — снова обычный диалог: шторкой он откроется, если окно сузят.
            this.onToggled = (e) => { if (e.newState === 'closed' && !popped(d)) d.removeAttribute('popover'); };
            this.onNarrow = () => { if (!POP.matches && !isMenu(d) && popped(d)) d.hidePopover(); };
            d.addEventListener('toggle', this.onToggled);
            POP.addEventListener('change', this.onNarrow);
        }
        if (!popped(d)) d.popover = 'auto';
        if (!togglePop(d, trigger.querySelector('[data-pop-anchor]') ?? trigger.closest('.pill, .btn') ?? trigger, menu ? { over: true, swallow: true } : { room: 320, gap: 8 })) return;
        // С клавиатуры фокус — в поповер (поиск по вариантам или первая галка), мышью — остаётся на чипе.
        if (event.detail === 0) d.querySelector('input:not([type="hidden"]), button:not(.sheet-close)')?.focus();
    }

    unpop() {
        if (this.onNarrow) POP.removeEventListener('change', this.onNarrow);
        if (this.hasDialogTarget && popped(this.dialogTarget)) this.dialogTarget.hidePopover();
    }
}
