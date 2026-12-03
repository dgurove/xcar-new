{{-- «Отказ от сделки…» (03.12.2026, Макаров: покупатель отказался, Андрей согласовал — «сотрудники не понимают, куда тыкать»;
     владелец выбрал по макетам): «✏️ Сделка» админа CRM у идущей сделки менеджера (`RefuseDeal::allows`), событием refuse-{номер}:open.
     Сверху — чья сделка и шаг; строками `.fields` причина, комментарий и сообщение менеджеру в чат (пусто — не пишем); «Что изменится»
     (`RefuseDeal::effects`, красным — что сделать руками); ниже — что с машиной (`x-offer.refuse-rows`): строка и есть действие,
     нижней кнопки нет (владелец: выбор строкой и потом «Отменить сделку» — непонятно). Имена не склоняются. --}}
@props(['offer'])
@php
    use App\Offers\Actions\RefuseDeal;
    $n = $offer->number;
    $deal = $offer->deal;
    $stage = $offer->stage();
    $effects = RefuseDeal::effects($deal);
@endphp
<div class="contents" data-controller="sheet refuse" data-action="refuse-{{ $n }}:open@window->sheet#open">
    <x-ui.sheet :id="'refuse-'.$n" title="Отказ от сделки" tall>
        <p class="-mt-2 mb-3 text-sm text-ink-muted">{{ $deal->buyer?->shortName() }}, с <span class="nums">{{ $deal->created_at->format('d.m') }}</span>@if ($stage), шаг «{{ $stage->name }}»@endif</p>
        <form method="post" action="/offers/{{ $n }}/refuse" class="flex flex-col gap-4" data-refuse-target="form">
            {{-- Enter в поле не жмёт первую кнопку формы («Вернуть в продажу»): кнопка по умолчанию выключена. --}}
            <button type="submit" disabled hidden aria-hidden="true" tabindex="-1"></button>
            @csrf
            @error('refuse')<x-ui.flash tone="danger">{{ $message }}</x-ui.flash>@enderror
            @error('state')<x-ui.flash tone="danger">{{ $message }}</x-ui.flash>@enderror
            <div class="fields">
                <x-ui.field name="refuse[why]" :id="'refuse-'.$n.'-why'" label="Причина" :options="RefuseDeal::WHY" value="buyer" :sheet="'refuse-'.$n"/>
                <x-ui.field name="refuse[note]" :id="'refuse-'.$n.'-note'" label="Комментарий" placeholder="Необязательно" :sheet="'refuse-'.$n"/>
                <x-ui.field name="refuse[say]" :id="'refuse-'.$n.'-say'" label="Сообщение" :value="RefuseDeal::SAY" placeholder="Не писать менеджеру" :sheet="'refuse-'.$n"/>
            </div>
            @if ($effects)
                <div class="flex flex-col gap-1">
                    <div class="text-sm text-ink-muted">Что изменится</div>
                    <ul class="hand-effects">
                        @foreach ($effects as [$icon, $line, $red])
                            <li @class(['text-danger' => $red])><x-ui.icon :name="$icon" class="size-4 shrink-0"/>{{ $line }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <x-offer.refuse-rows :offer="$offer" sheet/>
        </form>
    </x-ui.sheet>
</div>
