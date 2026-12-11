{{-- «История» машины — один кусок на страницу и окно (11.12.2026, начальник: «в окне сделки историю тоже внизу добавить»). История
     машины, а не одной продажи (29.10.2026): с закупки — кто сколько называл, наша цена — до сделки и гаража; вся, без обрезки
     (11.12.2026, владелец по 0531/046/00651/26: было 30 последних из 54 — «история обрывается»); первые четыре, остальное «Ещё N».
     Модератору — без подтверждений, денег, цен продажи и закупки (`OfferEvent::adminOnly`, 15.10.2026). Парковка и логистика —
     своими записями (`Cars\LaneHistory`). `section` — разделом окна (подпись 13), иначе карточкой страницы. --}}
@php
    $offer->car->loadMissing('events.user');
    $own = auth()->user()->canManageCrm() ? $offer->car->events : $offer->car->events->reject(fn ($e) => $e->adminOnly());
    $historyEvents = \App\Cars\LaneHistory::merge($own, \App\Cars\LaneHistory::forOffer($offer));
@endphp
@if ($historyEvents->isNotEmpty())
    @if ($section ?? false)
        {{-- Шапка — как у «Документов» и писем окна (`.letters-head`: 13, серым). --}}
        <section>
            <div class="letters-head"><h2>История</h2></div>
            <x-car.history :events="$historyEvents"/>
        </section>
    @else
        <x-ui.card title="История" :class="$cardClass ?? null"><x-car.history :events="$historyEvents"/></x-ui.card>
    @endif
@endif
