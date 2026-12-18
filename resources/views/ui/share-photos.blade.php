{{-- Кадры шторки «Поделиться» (`x-ui.share`): вкладки групп и сетка с галками. Кадров много — кусок приезжает при открытии
     шторки (`share_controller` `loadPhotos`, адрес `…/share-photos`, `ShareController::photos`): 18.12.2026 страница машины в CRM
     несла 150 миниатюр в скрытой шторке, 177 КБ на каждое открытие. --}}
@php
    $groups = $subject->photoGroups();
    $nth = 0;
@endphp
{{-- Группы кадров — вкладками «Фото от страховой 10 из 47 | Фото при приёме 0 из 9» (02.11.2026, владелец: «Выбрать все»
     у первого блока, а про второй, далеко внизу, не знают): сколько выбрано видно сразу у обеих, «Выбрать все» — своей. --}}
@if (count($groups) > 1)
    <div class="segment share-tabs">
        @foreach ($groups as $i => $g)
            <label><input type="radio" name="{{ $id }}-tab" value="{{ $i }}" @checked($i === 0) data-action="share#tab"><span>{{ $g['label'] }}</span><span class="nums text-xs" data-share-target="tabCount"></span></label>
        @endforeach
    </div>
@endif
@foreach ($groups as $i => $g)
    <div class="flex flex-col gap-1.5" data-share-target="group" @if ($i > 0) hidden @endif>
        <div class="flex items-center justify-between">
            {{-- Одна группа — «Фото 10 из 26» здесь; у вкладок число стоит на самой вкладке. --}}
            @if (count($groups) === 1)<span class="text-sm text-ink-muted">Фото <span class="nums" data-share-target="groupCount"></span></span>@else<span></span>@endif
            <button type="button" class="pill pill-plain" data-share-target="all" data-action="share#toggleAll">Выбрать все</button>
        </div>
        <div class="grid grid-cols-4 gap-1.5 sm:grid-cols-5">
            @foreach ($g['photos'] as $media)
                <label class="relative aspect-[4/3] cursor-pointer overflow-hidden rounded-(--radius-s) bg-surface-3">
                    <input type="checkbox" class="peer sr-only" value="{{ $media->id }}" data-share-target="photo" @checked($nth++ < \App\Offers\Share\SharePdf::PREPARED) data-action="share#photosChanged">
                    <img src="{{ \App\Media\MediaUrl::for($media, 'thumb') }}" alt="" class="size-full object-cover opacity-40 peer-checked:opacity-100" loading="lazy">
                    <span class="absolute right-1 top-1 hidden size-5 items-center justify-center rounded-full bg-accent text-white peer-checked:flex"><x-ui.icon name="selected" class="size-3.5"/></span>
                    {{-- Скрыт с витрины (глазик) — отдать можно, но видно, что на сайте его нет. --}}
                    @if (\App\Media\Hidden::is($media))<span class="absolute bottom-1 left-1 flex size-5 items-center justify-center rounded-full bg-black/55 text-white" title="Скрыто на сайте"><x-ui.icon name="hide" class="size-3.5"/></span>@endif
                </label>
            @endforeach
        </div>
    </div>
@endforeach
