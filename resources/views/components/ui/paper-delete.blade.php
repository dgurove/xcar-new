{{-- «Удалить» в меню «⋯» документа машины (01.12.2026, `Media\PaperDelete`): своё — красной кнопкой с «Вы уверены?», из письма —
     серой строкой «Из письма не удаляется» (письмо всё равно подгрузит его снова). `link` — ссылкой с `data-turbo-method` (парковка:
     строка бывает внутри формы шага, вложенную форму браузер выбрасывает; Turbo переносит в созданную форму только вопрос). --}}
@props(['media', 'action', 'link' => false])
@php
    $refusal = \App\Media\PaperDelete::refusal($media);
    $name = \App\Media\DocName::of($media);
@endphp
@if ($refusal)
    <span class="menu-item cursor-default text-ink-muted" role="menuitem" aria-disabled="true"><x-ui.icon name="mail" class="size-5"/>{{ $refusal }}</span>
@elseif ($link)
    <a href="{{ $action }}" class="menu-item text-danger" role="menuitem" data-turbo-method="delete" data-turbo-confirm="Удалить документ «{{ $name }}»?" data-turbo-prefetch="false"><x-ui.icon name="delete" class="size-5"/>Удалить</a>
@else
    <form method="post" action="{{ $action }}" data-turbo-confirm="Вы уверены?" data-turbo-confirm-text="Документ «{{ $name }}» удалится у машины везде: в CRM, логистике и на парковке" data-turbo-confirm-label="Да, удалить">@csrf @method('delete')
        <button class="menu-item text-danger" role="menuitem" data-turbo-confirm-danger><x-ui.icon name="delete" class="size-5"/>Удалить</button>
    </form>
@endif
