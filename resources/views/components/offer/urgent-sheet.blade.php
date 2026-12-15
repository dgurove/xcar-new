{{-- «Выставить срочно» (12.10.2026, владелец: страховая ждёт ответ к полудню): одним полем «Приём до» (подставлено через
     3 часа) и огненной кнопкой. Открывает событие `urgent:open` (пункт «Действий» карточки, «···» редактора); шторка стоит
     вне меню — поповер прячет вложенное. Черновику и галерее, админу.
     `open` — машина уже в продаже (15.12.2026, `MakeUrgent`): «Сделать срочным», срок по умолчанию — раньшее из нынешнего
     конца приёма и «через 3 часа». --}}
@props(['offer', 'open' => false])
@php
    $n = $offer->number;
    $default = $open ? \App\Offers\Actions\MakeUrgent::defaultUntil($offer) : \App\Offers\Slots::urgentDefault();
@endphp
<div data-controller="sheet" data-action="urgent:open@window->sheet#open" class="contents">
    <x-ui.sheet id="urgent-{{ $n }}" title="Срочно">
        <form method="post" action="/offers/{{ $n }}/{{ $open ? 'urgent' : 'state' }}" @unless ($open) data-price-guard="publish" data-price-guard-offer="{{ $n }}" @endunless class="flex flex-col gap-4">
            @csrf
            @unless ($open)
                <input type="hidden" name="state" value="open">
                <input type="hidden" name="when" value="{{ \App\Offers\Slots::URGENT }}">
            @endunless
            <div class="fields">
                <x-ui.field name="urgent_until" :id="'urgent-until-'.$n" label="Приём до" type="datetime-local" required
                    :value="old('urgent_until', $default->format('Y-m-d\TH:i'))" :min="now()->addMinutes(30)->format('Y-m-d\TH:i')" :limit="\App\Offers\Binding::closeLimit($offer)"/>
            </div>
            @if ($open)
                <p class="text-sm text-ink-muted">Всем, кому машина открыта, и их покупателям придёт уведомление «Срочно», на сайте она встанет первой</p>
            @endif
            <x-ui.sheet-foot class="btn-fire"><x-ui.icon name="urgent" fill class="size-5"/> {{ $open ? 'Сделать срочным' : 'Выставить срочно' }}</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
