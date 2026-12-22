{{-- Просмотрщик документов — один на страницу (x-ui.shell), рисует docs_controller: на телефоне лист снизу, от 1024 —
     панель справа (`.side-pane`); над модальным окном (окно писем, «Оплатить») — модально поверх него. Вид — как у
     карточки строки (`.split-detail, .docs`: белый лист с тенью и ручкой, 22.12.2026), шапка — `.sheet-bar` шторок. Имя документа с расширением — кнопка: открывает список документов
     (`.menu`); документ один — просто имя. Высота тянется за шапку. Кнопки — плашкой `.docs-dock`: на телефоне внизу, на ПК в
     строке имени: «Это…», «Это документ» (фото из письма, когда на странице машина — `data-car-doc` — или читалка «Завести»),
     поворот (фото и сканы), «Поделиться» на телефоне, «Скачать» на Android и компьютере, «Печать» на компьютере. Номер
     страницы — капсулой внизу, пока листают. --}}
<dialog class="docs side-pane" data-controller="docs" aria-label="Документы"
    data-action="keydown.esc@window->docs#escape cancel->docs#cancel close->docs#closed click->docs#backdrop">
    <div class="side-edge" data-action="pointerdown->docs#resizeStart" aria-hidden="true"></div>
    <span class="detail-handle" aria-hidden="true"></span>
    <div class="sheet-bar docs-bar flex items-center gap-2" data-controller="menu" data-action="pointerdown->docs#dragStart">
        <button type="button" class="docs-title" data-docs-target="title" data-action="menu#toggle" aria-haspopup="menu" aria-controls="docs-menu"><span class="sheet-h" data-docs-target="name"></span><x-ui.icon name="unfold" class="size-4"/></button>
        <span class="dock docs-dock">
            {{-- «Это… ⌄» — файл чата сделки в сделку (10.12.2026, `Chats\Actions\FileToDeal`, ссылка `data-doc-deal`); меню — `lib/deal-menu.js`. --}}
            <button type="button" class="dock-btn dock-word" data-docs-target="deal" data-action="docs#deal" aria-label="Положить в сделку" aria-haspopup="menu" title="Положить в сделку" hidden>Это…<x-ui.icon name="unfold" class="size-4"/></button>
            <button type="button" class="dock-btn" data-docs-target="scan" data-action="docs#scan" aria-label="Это документ" title="Это документ" hidden><x-ui.icon name="document"/></button>
            <button type="button" class="dock-btn" data-docs-target="rotate" data-action="docs#rotate" aria-label="Повернуть" title="Повернуть" hidden><x-ui.icon name="rotate"/></button>
            <button type="button" class="dock-btn" data-docs-target="share" data-action="pointerdown->docs#warm docs#share" aria-label="Поделиться" title="Поделиться" hidden><x-ui.icon name="share"/></button>
            <a href="#" class="dock-btn" data-docs-target="download" data-doc="off" download data-action="docs#save" aria-label="Скачать" title="Скачать" hidden><x-ui.icon name="download"/></a>
            <button type="button" class="dock-btn" data-docs-target="print" data-action="docs#print" aria-label="Печать" title="Печать" hidden><x-ui.icon name="print"/></button>
        </span>
        <button type="button" class="sheet-close" data-action="docs#close" aria-label="Закрыть" title="Закрыть"><x-ui.icon name="close" bold class="size-5"/></button>
        <div id="docs-menu" class="menu docs-menu" popover data-menu-target="list" data-docs-target="list" data-room="240" role="menu" aria-label="Документы"></div>
    </div>
    <div class="docs-body" data-docs-target="body"></div>
    <span class="docs-count" data-docs-target="count" aria-hidden="true"></span>
</dialog>
