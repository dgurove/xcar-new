{{-- Сколько на счёт за ТС ПРАЙМ / Р.О.С., остальное — подбором по ссылке (25.11.2026, владелец выбрал из макетов «Б»: второй полосой под
     вознаграждением, «остаток в счёт | ссылкой»; по 7806/046/03674/26: «Р.О.С. 1 700 000, подбор ссылкой 160 000, менеджеру 40 000»).
     Остаток — цена продажи минус закупочная, вознаграждение и наличные; заливка слева — что легло в счёт сверх закупочной. Поля — счёт
     целиком (`car_price`, `Deal::carPrice`) и ссылкой: любое двигает другое и полосу (`invoice_split_controller`). Цену, вознаграждение
     и наличные меняют в той же форме: вписанный счёт стоит, ссылка забирает разницу; не вписанный идёт за умолчанием (Р.О.С. — вверх до 50 000 от
     закупочной, ПРАЙМ — всё в счёте). У Совкомбанка ссылка из нуля — «Вы уверены?» (`Warnings::SELECTION_APART_SOVCOM`).
     Без сделки (18.12.2026, владелец по шторке «Принять» Р.О.С.: «почему тут не отображается шкала?») — в форме принятия и «Отдать»
     (`x-offer.give-deal`): `offer`, `cost`, `sum` вместо сделки; схему берёт отмеченная в той же форме (Р.О.С. — умолчание вверх до
     50 000, ПРАЙМ — всё в счёте, ДКП и «Напрямую» — шкалы нет), сумму — поле `amount`, если оно есть; `car_price` уходит в форму,
     только если шкалу тронули (иначе сделка берёт умолчание, а «Отдать другому» — счёт прежней, `CarryDeal`). --}}
@props(['deal' => null, 'id', 'offer' => null, 'cost' => null, 'sum' => null])
@php
    use App\Offers\Warnings;
    use App\Support\Money;
    $free = $deal === null;
    $cost = (int) ($free ? $cost : $deal->cost);
    $sum = (int) ($free ? $sum : $deal->salePrice());
    $cap = $free ? $sum : $deal->carCap();
    $default = $free ? \App\Offers\Deal::rosCar($cost, $cap) : (int) $deal->carPrice();
    $car = old('car_price') !== null ? (int) Money::rubles(old('car_price')) : $default;
    $sovcom = ($free ? $offer : $deal->offer)?->vendor?->parser === \App\Vendors\Parser::Sovcombank;
    $set = $free ? old('car_price') !== null : ($deal->contract?->car_price !== null || old('car_price') !== null);
@endphp
<div class="flex flex-col gap-1.5 @error('car_price') field-invalid @enderror" data-controller="invoice-split"
    data-invoice-split-cost-value="{{ $cost }}" data-invoice-split-sum-value="{{ $sum }}" data-invoice-split-top-value="{{ ! $free && $deal->rewardOnTop() ? 'true' : 'false' }}" data-invoice-split-car-value="{{ $car }}" data-invoice-split-ros-value="{{ ! $free && $deal->seller() === \App\Billing\Seller::Ros ? 'true' : 'false' }}" data-invoice-split-step-value="{{ \App\Offers\Deal::ROS_STEP }}"
    data-invoice-split-set-value="{{ $set ? 'true' : 'false' }}" @if ($free) data-invoice-split-free-value="true" @endif
    @if ($sovcom) data-invoice-split-ask-value="{{ Warnings::SELECTION_APART_SOVCOM }}" data-invoice-split-title-value="{{ Warnings::TITLE }}"
        data-invoice-split-ok-value="Да, отдельной ссылкой" data-invoice-split-cancel-value="{{ Warnings::cancel() }}" @endif>
    {{-- Шкала над полями везде (11.12.2026, владелец: «регулируемая шкала, как у вознаграждения», вариант Б; до того в окне денег —
         только два поля под общей полосой). Поля — счёт, ссылка и доля ссылки от остатка в процентах. --}}
    <span class="field-label">Остаток <span class="nums" data-invoice-split-target="rest">{{ Money::nums(max(0, $cap - $cost)) }}</span>: в счёт или по ссылке</span>
    <div class="reward-bar reward-bar--car" data-invoice-split-target="bar" style="--p: {{ $cap > $cost ? round((max($cost, min($cap, $car)) - $cost) / ($cap - $cost) * 100, 2) : 0 }}%" @if ($cap <= $cost) hidden @endif>
        <div class="reward-bar-text" aria-hidden="true"><span data-invoice-split-target="carText"></span><span data-invoice-split-target="linkText"></span></div>
        <div class="reward-bar-fill" aria-hidden="true"><div class="reward-bar-text"><span data-invoice-split-target="carText"></span><span data-invoice-split-target="linkText"></span></div></div>
        <input type="range" min="0" max="100" step="1" value="0" class="reward-bar-range" aria-label="Сколько остатка на счёт"
            data-invoice-split-target="range" data-action="input->invoice-split#slide change->invoice-split#check">
    </div>
    <div class="grid grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)_minmax(0,.7fr)] gap-2">
        <div class="field">
            <label for="{{ $id }}-car" class="field-label">Счёт и договор, ₽</label>
            <input id="{{ $id }}-car" type="text" inputmode="decimal" autocomplete="off" class="field-input nums" value="{{ Money::nums($car) }}"
                data-controller="digits" data-digits-decimals-value="0" data-invoice-split-target="car" data-action="input->digits#format input->invoice-split#typedCar change->invoice-split#check">
        </div>
        <div class="field">
            <label for="{{ $id }}-link" class="field-label">Ссылкой, ₽</label>
            <input id="{{ $id }}-link" type="text" inputmode="decimal" autocomplete="off" class="field-input nums" value="{{ Money::nums(max(0, $cap - $car)) }}"
                data-controller="digits" data-digits-decimals-value="0" data-invoice-split-target="link" data-action="input->digits#format input->invoice-split#typedLink change->invoice-split#check">
        </div>
        <div class="field">
            <label for="{{ $id }}-pct" class="field-label">% ссылкой</label>
            <input id="{{ $id }}-pct" type="text" inputmode="decimal" autocomplete="off" class="field-input nums" placeholder="0"
                value="{{ $cap > $cost ? (int) round(max(0, $cap - $car) / ($cap - $cost) * 100) : 0 }}" data-invoice-split-target="pct" data-action="input->invoice-split#typedPct change->invoice-split#check">
        </div>
    </div>
    <input type="hidden" name="car_price" value="{{ $car }}" data-invoice-split-target="hidden" @if ($free && ! $set) disabled @endif>
    @error('car_price')<p class="field-error">{{ $message }}</p>@enderror
</div>
