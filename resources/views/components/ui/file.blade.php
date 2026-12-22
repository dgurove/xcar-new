{{-- Файл строкой — одна строка документа на всё приложение (05.12.2026: `x-deal.doc-row`, счета и договоры — обёртка над ней):
     значок типа листком, вес (`bytes`) — второй строкой под именем (14.12.2026; до того в значке), имя одной строкой на всё свободное место — «…» только у правда длинного (13.11.2026, владелец:
     «не надо кучу места другими элементами отнимать»: веса справа нет, значок меньше, кнопки вплотную), справа действия из слота одной
     группой (`.file-acts`). title — название вместо имени файла (тип и значок — по `name`, «schet.pdf»); size — подпись строкой под именем («от 10.11»); date — «от 16.11» серым в строке имени (документ с названием:
     «Счёт поставщика от 16.11»). Нажатие открывает шторку документов (x-ui.docs); page — ссылка на страницу, а не на файл; auto —
     шторка открывает его сама, как только страница показана. download — «Скачать» справа, file — имя скачанного. note — состояние
     первым во второй строке, цветом `noteTone` (`need` красным, `ok` лаймом; пункт шага пути, 05.12.2026: «пришёл, проверьте, Армен
     Хачян, 03.12»). --}}
@props(['name', 'href' => null, 'size' => null, 'bytes' => null, 'mime' => null, 'download' => false, 'auto' => false, 'refs' => [],
    'title' => null, 'date' => null, 'file' => null, 'page' => false, 'note' => null, 'noteTone' => 'muted'])
@php
    // webp открывается и скачивается JPEG-ом (`Media\WebpJpeg`) — и в строке «.jpg», 15.11.2026.
    $name = \App\Media\WebpJpeg::name((string) $name);
    // На xcar в имени файла нет номера убытка и ДЛ (`InternalRefs`); refs — номера этой машины
    // в той форме, что в карточке; тип файла — по настоящему имени.
    $shown = $title ?? (\App\Support\Surface::current() === \App\Support\Surface::Site ? \App\Support\InternalRefs::fileName($name, $refs) : $name);
    $linkAttrs = new \Illuminate\View\ComponentAttributeBag(array_filter($href && ! $page ? [
        'href' => $href, 'target' => '_blank', 'data-doc' => \App\Support\Docs::type($mime, $name), 'data-doc-name' => $title ?? \App\Support\Docs::label($shown), 'title' => $shown,
        // Название вместо имени файла — расширение для шапки просмотрщика отдельно.
        'data-doc-ext' => $title ? (strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: null) : null,
        'data-doc-auto' => $auto ?: null,
        'data-doc-src' => str_starts_with($href, '/files/') && preg_match('/\.hei[cf]$/i', $name) ? $href.'?jpeg=1' : null,
    ] : ['href' => $href, 'title' => $shown], fn ($v) => $v !== null));
@endphp
{{-- Имя — `[data-file-name]` прямо в `.file-name` (его режет «…» и правит `file_rename_controller`); с датой — строкой «имя от дата». --}}
@php ob_start(); @endphp
@if ($date)<span class="truncate"><span data-file-name>@if ($title){{ $title }}@else<x-ui.file-name :name="$shown"/>@endif</span> <span class="text-ink-muted">от {{ $date }}</span></span>@else<span data-file-name @if (isset($under)) class="block truncate" @endif>@if ($title){{ $title }}@else<x-ui.file-name :name="$shown"/>@endif</span>@endif
@php
    $nameLine = trim(ob_get_clean());
    // Вес — второй строкой первым, как в «Файлах» iOS (14.12.2026; до того — мелко в значке): «229 КБ», за ним подпись и состояние.
    $weight = $bytes !== null ? \App\Support\FileSize::short((int) $bytes) : '';
    $parts = array_values(array_filter([$weight !== '' ? '<span class="nums">'.e($weight).'</span>' : '', $note ? '<span class="step-check-state--'.e($noteTone).'">'.e($note).'</span>' : '', $size ? e((string) $size) : '']));
    $subLine = implode(', ', $parts);
@endphp
<div {{ $attributes->merge(['class' => 'file-row']) }}>
    @if ($href && isset($under))
        {{-- Подпись под именем (`under`, «видит Иван Петров» у документа CRM, сумма и состояние счёта) — текстом статуса; значок и имя —
             ссылками порознь (у обеих те же `data-doc*`: шторка документов склеивает их по адресу), значок и «⋯» — по центру всего блока. --}}
        <a {{ $linkAttrs->merge(['class' => 'contents', 'tabindex' => '-1', 'aria-hidden' => 'true'])->except('data-doc-auto') }}><x-ui.file-icon :name="$name" :mime="$mime" :bytes="$bytes"/></a>
        {{-- Подпись — внутри ссылки имени: нажатие в любом месте строки открывает документ (23.11.2026, владелец). --}}
        {{-- Вес и подпись — одной второй строкой: «229 КБ  скрыто» (14.12.2026, как в iOS: имя 20 + строка 18 = листок 38). --}}
        <a {{ $linkAttrs->merge(['class' => 'file-name file-name--under']) }}>{!! $nameLine !!}<span class="file-subline">@if ($subLine !== '')<span class="file-sub">{!! $subLine !!}</span>@endif{{ $under }}</span></a>
    @elseif ($href)
        <a {{ $linkAttrs->merge(['class' => 'contents']) }}>
            <x-ui.file-icon :name="$name" :mime="$mime" :bytes="$bytes"/>
            <span class="file-name">{!! $nameLine !!}@if ($subLine !== '')<span class="file-sub">{!! $subLine !!}</span>@endif</span>
        </a>
    @else
        <x-ui.file-icon :name="$name" :mime="$mime" :bytes="$bytes"/>
        <span class="file-name">{!! $nameLine !!}@if ($subLine !== '')<span class="file-sub">{!! $subLine !!}</span>@endif</span>
    @endif
    @if (($download && $href) || $slot->isNotEmpty())
        <span class="file-acts">
            @if ($download && $href)<a href="{{ $href }}" download class="btn btn-ghost btn-s px-1.5 text-ink-muted" aria-label="Скачать" title="Скачать" data-controller="file" data-action="file#share" @if ($file) data-file-name="{{ $file }}" @endif><x-ui.icon name="download" class="size-5"/></a>@endif
            {{ $slot }}
        </span>
    @endif
</div>
