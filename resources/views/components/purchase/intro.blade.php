{{-- Вводная новой закупки (10.12.2026, владелец: «при первом заходе красивой анимацией показать, что появился новый раздел оптовых
     закупок, просим проставить ваши оценки», «заметно, но красиво, минималистично, со вкусом»). Один раз на закупку
     (`Purchases\PurchaseIntro`): экран гаснет, светлым кругом остаётся вкладка «Закупка» (на ПК — её кнопка в шапке), над ней
     поднимается карточка: три кадра закупки веером, сколько ТС ждут оценки (число набегает), перенесённые из прошлой закупки, срок,
     «Проставить оценки» и «Позже». Закрыли — вкладка вздрагивает лаймовым кольцом. `purchase_intro_controller`. --}}
@php
    $intro = \App\Purchases\PurchaseIntro::for(auth()->user());
@endphp
@if ($intro)
    @php
        $p = $intro['purchase'];
        $lots = $intro['lots'];
        $left = $intro['left'];
        $go = '/purchases/'.$p->number.($left > 0 ? '?preset=none' : '');
    @endphp
    <div class="contents" data-controller="purchase-intro" data-purchase-intro-seen-value="/purchases/{{ $p->number }}/intro" data-purchase-intro-anchor-value="/purchases">
        <dialog class="pi" data-purchase-intro-target="dialog" data-action="cancel->purchase-intro#later click->purchase-intro#outside" aria-labelledby="pi-title">
            <span class="pi-spot" data-purchase-intro-target="spot" data-action="click->purchase-intro#go" aria-hidden="true"><span class="pi-ring"></span><span class="pi-ring"></span></span>
            <div class="pi-card" data-purchase-intro-target="card">
                <span class="pi-notch" aria-hidden="true"></span>
                <div class="pi-fan" aria-hidden="true">
                    @foreach ([0, 1, 2] as $i)
                        @php $lot = $lots[$i] ?? null; @endphp
                        <span class="pi-photo" style="--i: {{ $i - 1 }}"><x-offer.photo :media="$lot?->mainPhoto()" :cat="$lot?->carRecord()->category?->icon()" sizes="120px" eager/></span>
                    @endforeach
                </div>
                <span class="pi-kicker">Новый раздел</span>
                <h2 id="pi-title" class="pi-title">Оптовая закупка</h2>
                <p class="pi-lead">
                    @if ($left > 0)
                        <span class="pi-num nums" data-purchase-intro-target="count" data-to="{{ $left }}">{{ $left }}</span> {{ \App\Support\Plural::of($left, ['ТС ждёт', 'ТС ждут', 'ТС ждут']) }} оценки.<br>Важна цена каждого менеджера
                    @else
                        Все {{ $intro['total'] }} ТС уже с ценой по прошлой закупке
                    @endif
                </p>
                @if ($intro['carried'] > 0 && $left > 0)
                    <p class="pi-carried"><x-ui.icon name="check" class="size-4"/><span><span class="nums">{{ $intro['carried'] }}</span> уже {{ \App\Support\Plural::of($intro['carried'], ['оценено', 'оценены', 'оценены']) }} по прошлой закупке</span></p>
                @endif
                @if ($p->offers_close_at)
                    <p class="pi-until">Цены до {{ \App\Support\Ago::day($p->offers_close_at, true) }}</p>
                @endif
                <a href="{{ $go }}" class="btn btn-accent pi-go" data-action="purchase-intro#go">{{ $left > 0 ? 'Проставить оценки' : 'Посмотреть цены' }}</a>
                <button type="button" class="pi-later" data-action="purchase-intro#later">Позже</button>
            </div>
        </dialog>
    </div>
@endif
