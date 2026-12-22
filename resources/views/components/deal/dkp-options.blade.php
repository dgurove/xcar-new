{{-- Окно перед скачиванием договора (22.12.2026, сотрудники и менеджеры: «спрашивать, выделять жёлтым или нет, подчёркивания или нет»;
     владелец: меню, потом окно): Word — жёлтое и подчёркивания, PDF — подчёркивания. Умолчание — `DealContractController::options`:
     CRM выключено, сайт включено. Открывает `dkp-options#open` с форматом у обёртки `data-controller="dkp-options"`; тумблеры без
     `name` — в чужую форму вокруг не уходят. `edit` — Word для «Заполнить договор» (номер договора выдаётся при скачивании). --}}
@props(['id', 'base', 'name', 'format', 'edit' => false])
@php
    $on = \App\Http\Admin\DealContractController::options($base);
    $word = $format === 'docx';
    $params = array_filter(['edit' => $edit ? 1 : null]) + ($word ? ['marks' => (int) $on['marks']] : []) + ['lines' => (int) $on['lines']];
@endphp
<span class="contents" data-controller="sheet">
    <x-ui.sheet :id="$id" :title="$word ? 'Скачать Word' : 'Скачать PDF'" center :data-format="$format">
        <div class="list">
            @if ($word)
                <label class="row row-switch"><span class="min-w-0 flex-1">Выделить данные жёлтым</span><input type="checkbox" switch class="switch" data-param="marks" data-action="dkp-options#update" @checked($on['marks'])></label>
            @endif
            <label class="row row-switch"><span class="min-w-0 flex-1">Подчеркнуть поля</span><input type="checkbox" switch class="switch" data-param="lines" data-action="dkp-options#update" @checked($on['lines'])></label>
        </div>
        <div class="mt-4" data-action="click->dkp-options#picked">
            <a href="{{ $base }}/dkp.{{ $format }}?{{ http_build_query($params) }}" download class="btn btn-accent btn-block" data-turbo="false" data-turbo-prefetch="false" data-controller="file" data-action="file#share" data-file-name="{{ $name }}.{{ $format }}">Скачать</a>
        </div>
    </x-ui.sheet>
</span>
