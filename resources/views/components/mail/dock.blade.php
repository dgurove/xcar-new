{{-- Плашка действий письма снизу окна — как в Mail iOS 26 (16.12.2026, владелец выбрал по макету
     `notes/mockups/mail-reader-2026-12-16.html`: «снизу лучше, но справа „Ответить“, слева всё остальное»): слева парящая
     капсула «В архив · Переслать · ⋯», справа отдельный круг «Ответить» значком «Написать», как в iOS (тот же день, владелец).
     Действует на раскрытое письмо цепочки (`mail_dock_controller`
     нажимает его скрытые ссылки и открывает его «⋯» от своей кнопки); раскрытого нет — плашки нет. Одна на `x-mail.chain`. --}}
<div class="mail-dock" data-controller="mail-dock" hidden>
    <div class="mail-dock-group">
        <button type="button" class="mail-dock-btn" data-mail-dock-target="archive" data-action="mail-dock#archive" aria-label="В архив" title="В архив"><x-ui.icon name="archive" class="size-[22px] mail-dock-in"/><x-ui.icon name="unarchive" class="size-[22px] mail-dock-out"/></button>
        <button type="button" class="mail-dock-btn" data-action="mail-dock#forward" aria-label="Переслать" title="Переслать"><x-ui.icon name="forward" class="size-[22px]"/></button>
        <button type="button" class="mail-dock-btn" data-action="mail-dock#more" aria-label="Ещё" title="Ещё"><x-ui.icon name="more" class="size-[22px]"/></button>
    </div>
    <button type="button" class="mail-dock-btn mail-dock-reply" data-action="mail-dock#reply" aria-label="Ответить" title="Ответить"><x-ui.icon name="compose" class="size-[22px]"/></button>
</div>
