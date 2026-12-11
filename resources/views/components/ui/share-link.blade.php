{{-- Ссылка, которую отдают человеку, — одна на всё приложение (28.10.2026, владелец: «красивые единые модули»; было пять
     видов в двадцати местах). `copy_controller`: «Скопировать» — только ссылка (11.12.2026, владелец), «Отправить» — системный
     лист (текст и ссылка одним сообщением), где его нет (ПК) — тот же текст в буфер; без текста на ПК «Отправить» прячется, и
     «Скопировать» становится главной (`data-copy-fallback`).
     - hero — шторка: круглые кнопки с подписью «Отправить», «Скопировать» и свои после них (слот: «QR-код», «Открыть»);
       url — рамкой сверху (`showUrl`), text — готовое сообщение (`editable` — полем, его можно поправить), `below` — абзац под кнопками;
     - row — строка списка: значок, `label`, под ним `sub` (по умолчанию адрес без https), справа «Скопировать» кружком и
       «Отправить» пилюлей; `lead` — свой текст вместо `label` и `sub` (кнопка, что открывает шторку; плитка ссылки — всегда, 05.12.2026);
     - buttons — только эти две кнопки (в строку, у которой своя разметка: ссылка в деньгах сделки).
     `action` — слот вместо «Отправить» в row / buttons (ссылка уже у менеджера — «🔔 Напомнить», 11.12.2026), `share` false — без неё. --}}
@props(['url', 'text' => null, 'title' => null, 'done' => null, 'variant' => 'hero', 'editable' => false, 'rows' => 3, 'showUrl' => false,
    'label' => null, 'sub' => null, 'icon' => 'link', 'lead' => null, 'below' => null, 'action' => null, 'share' => true])
@php $copy = ['data-controller' => 'copy', 'data-copy-text-value' => $url, 'data-copy-title-value' => $title, 'data-copy-done-value' => $done]; @endphp
@if ($variant === 'buttons')
    <span {{ $attributes->merge($copy)->class('ml-auto flex shrink-0 items-center gap-2') }}>
        @if ($text !== null)<textarea hidden data-copy-target="message">{{ $text }}</textarea>@endif
        @include('components.ui.share-link-buttons')
    </span>
@elseif ($variant === 'row')
    {{-- Значок — та же плитка, что у ссылки в «Счёт и подбор» (`x-ui.row-icon tile`; 05.12.2026, владелец: лаймовый кружок «выглядит как
         кнопка», «иконка ссылки уже есть, и она не круглая»), кнопки всегда в строке справа — подпись режется «…», кнопки не переносятся. --}}
    <div {{ $attributes->merge($copy)->class('row items-center gap-3') }}>
        @if ($text !== null)<textarea hidden data-copy-target="message">{{ $text }}</textarea>@endif
        <x-ui.row-icon :name="$icon" tile/>
        @if ($lead)
            {{ $lead }}
        @else
            <span class="min-w-0 flex-1">
                <span class="block truncate">{{ $label }}</span>
                <span class="block truncate text-sm text-ink-muted">{{ $sub ?? preg_replace('#^https?://#', '', $url) }}</span>
            </span>
        @endif
        <span class="ml-auto flex shrink-0 items-center gap-2">@include('components.ui.share-link-buttons')</span>
    </div>
@else
    <div {{ $attributes->merge($copy)->class('flex flex-col gap-3') }}>
        @if ($showUrl)<div class="box-nested nums break-all text-base leading-snug select-all" data-action="click->copy#select">{{ $url }}</div>@endif
        @if ($text !== null)
            @if ($editable)
                <textarea class="field-input" rows="{{ $rows }}" aria-label="Сообщение" data-copy-target="message">{{ $text }}</textarea>
            @else
                <textarea hidden data-copy-target="message">{{ $text }}</textarea>
            @endif
        @endif
        <div class="acts acts-hero">
            <button type="button" class="act" data-action="copy#share" data-copy-target="share"><span class="btn btn-accent btn-round"><x-ui.icon name="share"/></span>Отправить</button>
            <button type="button" class="act" data-action="copy#copy"><span class="btn btn-quiet btn-round" data-copy-fallback><x-ui.icon name="copy"/></span>Скопировать</button>
            {{ $slot }}
        </div>
        @if ($below){{ $below }}@endif
    </div>
@endif
