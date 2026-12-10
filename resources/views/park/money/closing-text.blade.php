{{-- «Текст счёта» документа месяца (17.11.2026, владелец: «невозможно изменить текст наименования услуги»): основание и строка
     счёта. Номера и даты акта своих нет — они всегда счёта (10.12.2026, владелец: «чтобы не было, что счёт -03, а акт -01»).
     Основание и строку правят готовым текстом; совпал с собранным — своего нет (`Invoice::registryLine`).
     Черновик — `ClosingText` по месяцу и группе, записанный счёт — свои колонки и заново файлы акта (`ClosingTextController`). --}}
@php
    /** @var \App\Billing\Invoice $shown */
    $mine = old('_text') === $doc->key;
@endphp
<form method="post" action="/money/closing/{{ $doc->key }}/text" class="flex flex-col gap-4">
    @csrf
    <input type="hidden" name="_text" value="{{ $doc->key }}">
    <div class="fields">
        <x-ui.field name="basis" label="Основание" type="textarea" :value="$mine ? old('basis') : $shown->basisText()" :id="'text-basis-'.$doc->key"/>
    </div>
    @if ($shown->isRegistry())
        <div class="fields">
            <x-ui.field name="line_title" label="Наименование услуги" type="textarea" :value="$mine ? old('line_title') : $shown->registryLine()" :id="'text-line-'.$doc->key"/>
        </div>
    @endif
    <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
</form>
