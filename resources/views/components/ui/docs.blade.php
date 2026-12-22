{{-- Просмотрщик документов — один на страницу (x-ui.shell), рисует docs_controller: на телефоне лист снизу, от 1024 —
     панель справа; над модальным окном (окно писем, «Оплатить») — модально поверх него. Шапка — как у шторок (22.12.2026):
     имя документа с расширением, кнопки одной плашкой `.bar-group`, «×» кружком; ручки нет, высота тянется за шапку.
     В плашке: «Это документ» (фото из письма, когда на странице машина — `data-car-doc` — или читалка «Завести»), поворот
     (фото и сканы), «Поделиться» на телефоне, «Скачать» на Android и компьютере, «Печать» на компьютере. Несколько
     документов — вкладки под шапкой. Номер страницы — капсулой внизу, пока листают. --}}
<dialog class="docs side-pane" data-controller="docs" aria-label="Документы"
    data-action="keydown.esc@window->docs#escape cancel->docs#cancel close->docs#closed click->docs#backdrop">
    <div class="side-edge" data-action="pointerdown->docs#resizeStart" aria-hidden="true"></div>
    <div class="docs-top" data-action="pointerdown->docs#dragStart">
        <div class="docs-bar">
            <span class="docs-name" data-docs-target="name"></span>
            <span class="bar-group docs-tools">
                {{-- «Это… ⌄» — файл чата сделки в сделку (10.12.2026, `Chats\Actions\FileToDeal`, ссылка `data-doc-deal`); меню — `lib/deal-menu.js`. --}}
                <button type="button" class="bar-btn docs-deal" data-docs-target="deal" data-action="docs#deal" aria-label="Положить в сделку" title="Положить в сделку" hidden><x-ui.icon name="document" class="size-[18px]"/><span class="docs-deal-text">Это…</span><x-ui.icon name="unfold" class="deal-chev"/></button>
                <button type="button" class="bar-btn" data-docs-target="scan" data-action="docs#scan" aria-label="Это документ" title="Это документ" hidden><x-ui.icon name="document"/></button>
                <button type="button" class="bar-btn" data-docs-target="rotate" data-action="docs#rotate" aria-label="Повернуть" title="Повернуть" hidden><x-ui.icon name="rotate"/></button>
                <button type="button" class="bar-btn" data-docs-target="share" data-action="pointerdown->docs#warm docs#share" aria-label="Поделиться" title="Поделиться" hidden><x-ui.icon name="share"/></button>
                <a href="#" class="bar-btn" data-docs-target="download" data-doc="off" download data-action="docs#save" aria-label="Скачать" title="Скачать" hidden><x-ui.icon name="download"/></a>
                <button type="button" class="bar-btn" data-docs-target="print" data-action="docs#print" aria-label="Печать" title="Печать" hidden><x-ui.icon name="print"/></button>
            </span>
            <button type="button" class="bar-btn bar-solo" data-action="docs#close" aria-label="Закрыть" title="Закрыть"><x-ui.icon name="close"/></button>
        </div>
        <div class="segment-row docs-tabs" data-docs-target="tabs" hidden></div>
    </div>
    <div class="docs-body" data-docs-target="body"></div>
    <span class="docs-count" data-docs-target="count" aria-hidden="true"></span>
</dialog>
