{{-- Ответ окна денег и «Кому платит» (20.12.2026, `DealController::moneyDone`): шторка закрывается, «Продажа» морфом на месте тем
     же видом, что стояла (`_sale`: окно, страница, что скрыто), тост; ход сделки и прочее страница перечитает сама, когда человек
     отпустит экран (`deal-fresh`). Открытое окно денег под «Кому платит» морф не закрывает — встаёт по новой схеме. --}}
<turbo-stream action="sheet-done" target="{{ $close }}"></turbo-stream>
<turbo-stream action="replace" method="morph" targets="[data-sale='{{ $deal->id }}']"><template><x-deal.money :deal="$deal" id="money" :compact="$compact" :window="$window" :skip="$skip"/></template></turbo-stream>
<turbo-stream action="toast" data-message="{{ $toast }}" data-kind=""></turbo-stream>
<turbo-stream action="deal-fresh" key="{{ $deal->offer->number }}"></turbo-stream>
