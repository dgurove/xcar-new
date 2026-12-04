{{-- Вознаграждение с тумблером «в сумме» в шторках «Продаю» и «Продана» гаражной Совкомбанка (04.12.2026, владелец по 235: «815 это
     ТС + подбор, 85 это вознаграждение»; на сайте по умолчанию сверху). В сумме — вычитается из суммы сделки: менеджеру (`mine`) поле
     только показывает его долю навара (`garageReward`), сотрудник может вписать своё; сверху — к сумме, вписывают по желанию, пусто — 0
     («не указано»). Пересчёт — `sell_split_controller`, запись — `MarkGarageSold`. --}}
@php
    use App\Support\Money;
    $value = old('commission');
@endphp
<x-ui.field name="commission" label="Вознаграждение, ₽" :value="$value !== null && $value !== '' ? Money::nums((int) Money::rubles((string) $value)) : null" :id="$id.'-commission'" digits
    :placeholder="$onTop ? 'не указано' : 'по доле'" data-sell-split-target="fee" :data-mine="$mine ? '1' : null" data-action="input->sell-split#update">
    <x-slot:after-label><x-deal.reward-side :on-top="$onTop" :id="$id.'-side'" data-sell-split-target="side" data-action="change->sell-split#update"/></x-slot:after-label>
</x-ui.field>
