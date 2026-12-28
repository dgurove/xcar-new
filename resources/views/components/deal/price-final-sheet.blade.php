{{-- Финал новой цены (28.12.2026, `Offers\PriceTalk`): деньги делят один раз, когда цену приняли, — та же форма, что в деньгах сделки
     (`x-deal.money-sheet` с `talk`), сумма сделки меняется вместе с ней. Закрыл — ничего не принято. --}}
@props(['deal', 'talk', 'id'])
<div class="contents" data-controller="sheet" data-action="{{ $id }}:open@window->sheet#open">
    <x-ui.sheet :id="$id" title="Вознаграждение и подбор">
        <x-deal.money-sheet :deal="$deal" :talk="$talk" :sheet="$id" :submit="'Принять '.\App\Support\Money::rub($talk->price)"/>
    </x-ui.sheet>
</div>
