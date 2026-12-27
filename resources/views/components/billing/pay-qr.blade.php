{{-- QR ссылки на оплату: на экране — SVG общим видом `.qr` (03.12.2026, скруглённый, без белой подложки в светлой теме), файл —
     PNG чёрным на белом в `png` контроллера: кнопками «Скачать QR» и «Отправить QR» он уходит без запроса на сервер (10.10.2026,
     владелец: QR не скачать и не переслать).
     Адрес — под кодом, нажатие копирует полный. Кнопки называют предмет: рядом бывает «Отправить» текста сообщения. --}}
@props(['link', 'size' => 'w-52'])
@php $name = 'QR оплаты '.\App\Support\Money::rub($link->amount).'.png'; @endphp
{{-- Поле тишины 4 модуля внутри файла: пересланный файл сканируется и без белой рамки страницы. --}}
<div {{ $attributes->class('flex flex-col items-center gap-3') }} data-controller="qr-file" data-qr-file-name-value="{{ $name }}" data-qr-file-png-value="{{ \App\Support\Qr::pngDataUri($link->url(), 16, 4) }}">
    <span class="qr {{ $size }}" role="img" aria-label="QR-код ссылки на оплату">{!! \App\Support\Qr::svg($link->url()) !!}</span>
    <x-ui.copy-code :value="$link->url()" :text="$link->shortUrl()" done="Ссылка в буфере" class="break-all text-center text-ink-muted"/>
    <div class="flex w-full gap-2">
        <x-ui.download label="Скачать QR" class="flex-1" data-action="qr-file#download"/>
        <button type="button" class="btn btn-s btn-quiet flex-1" data-action="qr-file#share" data-qr-file-target="share"><x-ui.icon name="share" class="size-5"/> Отправить QR</button>
    </div>
</div>
