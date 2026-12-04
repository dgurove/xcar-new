{{-- Когда покупатель сможет подписать договор (`Offers\Signing`, 11.11.2026). Не названо — сетка «день × час»
     (`x-deal.signing-slots`); названо — строкой «Покупатель может чт 12.11 в 12:00 или 14:00, пт 13.11 в 9:00» с «Изменить»,
     сетка раскрывается на месте. `picks` — шаг выбора: сразу сетка, «Записать». `readonly` — только строка (пишем поставщику).
     `action` — POST (сайт или CRM), `back` — куда вернуться. `row` — пунктом текущего шага CRM (05.12.2026, вид В3): значок плиткой 36
     на общем левом краю, дни — второй строкой 13, как у строк файла и человека. --}}
@props(['deal', 'action' => null, 'back' => null, 'picks' => false, 'readonly' => false, 'open' => false, 'hint' => null, 'row' => false])
@php $line = $picks ? null : \App\Offers\Signing::wishLine($deal); @endphp
<div {{ $attributes }}>
    @if ($line && $readonly)
        @if ($row)
            <div class="step-task"><x-ui.row-icon name="calendar"/><x-deal.signing-wish-lines :deal="$deal" title="Просим записать" class="step-wish"/></div>
        @else
            <div class="info-row"><x-ui.icon name="calendar" class="info-icon size-5"/><x-deal.signing-wish-lines :deal="$deal" title="Просим записать"/></div>
        @endif
    @elseif ($line)
        <details class="signing-edit">
            <summary @class(['step-task' => $row, 'info-row' => ! $row])>
                @if ($row)
                    <x-ui.row-icon name="calendar"/>
                @else
                    <x-ui.icon name="calendar" class="info-icon size-5"/>
                @endif
                <x-deal.signing-wish-lines :deal="$deal" :class="$row ? 'step-wish' : ''"/>
                <span class="signing-edit-open self-start text-sm text-ink-muted">Изменить</span>
                <span class="signing-edit-close self-start text-sm text-ink-muted">Свернуть</span>
            </summary>
            <x-deal.signing-slots :deal="$deal" :action="$action" :back="$back" submit="Сохранить" class="mt-3"/>
        </details>
    @elseif (! $readonly)
        <x-deal.signing-slots :deal="$deal" :action="$action" :back="$back" :hint="$hint" :submit="$picks ? 'Спросить время' : 'Отправить'"/>
    @endif
</div>
