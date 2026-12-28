{{-- Окно денег сделки, вариант Г (04.12.2026, владелец после путаницы Кати по Sitrak 536849 и Omoda 304778: «путают цену продажи и цену
     продажи с вознаграждением»; «„Всего“ вообще не должно редактироваться, это цена сделки, подтверждённая менеджеру, только если это не
     гараж»). Сверху — кому платит покупатель (шторка `x-deal.scheme`), полоса «что кому» с подписью концов (`deal_money_controller`).
     «Сумма сделки» (`Deal::salePrice`): у обычной — строкой, подтверждена менеджеру; у гаража с нашим счётом (Совкомбанк, покупатель
     потом) — полем (вариант Г: «указывают 400 — это за подбор и за ТС»); цены нет (отдали без цены) — полем. Вознаграждение — с
     тумблером «в сумме / сверху» (04.12.2026, владелец по 235: «815 это ТС + подбор, 85 это вознаграждение», «то сверху суммы, то из
     разницы с закупом»; `x-deal.reward-side`, `Deal::rewardOnTop`): в сумме — из суммы, чип доли менеджера подсказкой (сам не встаёт),
     сверху — к сумме, доли нет. Подбор — что осталось, делится «счёт | ссылка» шкалой (`x-deal.invoice-split`; вариант Б 11.12.2026 — и вознаграждение в сумме шкалой, `x-deal.reward-split`, общей полосы тогда нет), наличные мимо счёта,
     НДС. Запись — `PUT /work/deals/{id}/money` одним сохранением с НДС (20.12.2026), ответ — потоком (`DealController::moneyDone`).
     `talk` — финал новой цены (28.12.2026, `Offers\PriceTalk`): та же форма уже на новой сумме, «было → стало» строкой, вознаграждение
     прежнее, но не больше новой разницы; сумму и схему здесь не меняют, сохранение и есть согласие с ценой. --}}
@props(['deal', 'submit' => 'Сохранить', 'sheet' => null, 'sale' => null, 'talk' => null])
@php
    use App\Offers\DealContract;
    use App\Support\Money;
    $real = $deal;
    if ($talk) {
        // Копия сделки на новой сумме — все строки, шкалы и пределы ниже считаются от неё; отпечаток денег — настоящей сделки.
        $deal = clone $deal;
        $top = $real->rewardOnTop();
        $room = $talk->price - (int) ($real->schemeOf()->paysSelection() ? $real->ownerPrice() : $real->cost);
        $kept = $real->commission === null || $top ? $real->commission : max(0, min((int) $real->commission, $room));
        $deal->forceFill(['commission' => $kept, 'reward_on_top' => $top, 'amount' => \App\Offers\Deal::totalFor($talk->price, $kept, $top)]);
        $bills = $real->issuedInvoices()->where('state', \App\Billing\InvoiceState::Issued)->whereNotNull('shown_at')->get();
    }
    $scheme = $deal->schemeOf();
    // Покупатель с гаражом (`forGarageBuyer`) — не он: его цену и расходы ведёт шторка `sale-price` (`SetGarageSalePrice`).
    $garage = $deal->namesBuyer() && $scheme->paysCar() && ! $deal->forGarageBuyer();
    $fee = ! $deal->isDirect() && ! $deal->isAuction();
    $contract = $deal->hasContract() && $scheme->paysCar() ? DealContract::for($deal) : null;
    $split = $contract && ! $garage && $deal->canSplitSelection();
    // Шторка, где окно стоит (`x-deal.money` или «Счёт невозможно сформировать»): её ошибки — наши, id полей — свои.
    $sheet ??= 'deal-money-'.$deal->id;
    $fid = $sheet.'-f';
    $cost = $deal->cost !== null ? (int) $deal->cost : null;
    $sum = $deal->salePrice();
    $onTop = $deal->rewardOnTop();
    $cash = (int) $contract?->cash_part;
    $owner = $scheme->paysSelection() ? (int) $deal->ownerPrice() : null;
    $reward = old('commission', $deal->commission);
    // Сверху 0 — «не указано».
    $rewardShown = $reward === null || $reward === '' || ($onTop && (int) $reward === 0) ? null : Money::nums((int) Money::rubles((string) $reward));
    // Доля менеджера — чипом, только «в сумме» (владелец: доля сама не встаёт): обычная — `users.deal_share` от суммы сделки; гараж
    // Совкомбанка — его доля навара (`Deal::commissionFrom`), считается по ходу ввода суммы (`lib/garage-share.js`); покупатель потом
    // и «Себе» — без доли.
    $hint = ! $garage && $fee ? $deal->defaultCommission($sum, onTop: false) : null;
    $garageShare = $garage && ! $deal->buyerLater() && ! $deal->ownSale() && $cost !== null ? $deal->ourGarageShare() : null;
    $schemeEdit = ! $talk && ! $deal->isAuction() && $deal->moneyOpen() && count(\App\Offers\DealScheme::casesFor($deal->offer->vendor, $deal->offer)) > 1 && $deal->moneyEditable() && auth()->user()?->canEditDeals();
    $schemeWord = $deal->forGarageBuyer() ? 'через ПРАЙМ' : match ($scheme) {
        \App\Offers\DealScheme::Prime => 'через ПРАЙМ',
        \App\Offers\DealScheme::Ros => 'через Р.О.С.',
        \App\Offers\DealScheme::Insurer => 'страховой напрямую',
        \App\Offers\DealScheme::OwnerDkp => 'владельцу по ДКП',
    };
    $seller = $scheme->short();
    // Покупатель с гаражом: в счёт ПРАЙМ не идут и его расходы по машине (`Deal::holderNet`); гараж Совкомбанка — расходы менеджера
    // в его доле навара.
    $spent = $deal->forGarageBuyer() ? (int) round((float) $deal->garageCar?->extraSpent(\App\Garage\Payer::Manager)) : 0;
    $garageSpent = $garageShare !== null ? $deal->managerGarageCosts() : 0;
    // Сумма обычной сделки — правится тем, кто правит деньги (`moneyEditableBy`); ошибка суммы с сервера — поле сразу открыто.
    $sumEdit = ! $talk && ! $garage && $sum !== null && $deal->moneyEditableBy(auth()->user());
    $sumOpen = $sumEdit && (old('sum') !== null || $errors->has('sum'));
    $confirmed = $deal->bid?->amount !== null ? (int) $deal->bid->amount : null;
    // Вознаграждение шкалой и деление остатка шкалой (вариант Б, 11.12.2026) — у обычной сделки ПРАЙМ / Р.О.С. с ценой и закупочной;
    // общая полоса «что кому» тогда не рисуется — её заменяют две шкалы.
    // «Страховой напрямую» и «владельцу по ДКП» (11.12.2026, владелец: «почему тут шкалы нет? хотел 40 % написать») — та же шкала от
    // разницы суммы и того, что уходит страховой или собственнику; остаток — подбор ссылкой.
    $rewardBase = $split ? $cost : $owner;
    $rewardBar = ! $garage && ! $deal->forGarageBuyer() && $sum !== null && $rewardBase !== null && ($split || $owner !== null);
@endphp
<form data-ready method="post" action="{{ $talk ? \App\Offers\PriceTalk::url($deal, 'money') : '/work/deals/'.$deal->id.'/money' }}" @if ($talk) data-turbo-frame="_top" @endif class="flex flex-col gap-4" data-controller="deal-money" @if ($sale) data-own-fresh @endif
    data-deal-money-mode-value="{{ $garage ? 'garage' : ($owner !== null ? 'payee' : 'car') }}" data-deal-money-cost-value="{{ (int) $cost }}"
    data-deal-money-sum-value="{{ (int) $sum }}" data-deal-money-top-value="{{ $onTop ? 'true' : 'false' }}" data-deal-money-cash-value="{{ $cash }}"
    data-deal-money-owner-value="{{ (int) $owner }}" data-deal-money-fee-value="{{ $fee ? 'true' : 'false' }}"
    data-deal-money-seller-value="{{ $seller }}" data-deal-money-spent-value="{{ $spent }}" data-deal-money-ros-value="{{ $deal->seller() === \App\Billing\Seller::Ros ? 'true' : 'false' }}" data-deal-money-step-value="{{ \App\Offers\Deal::ROS_STEP }}"
    @if ($garageShare !== null) data-deal-money-share-value="{{ $garageShare }}" data-deal-money-garage-spent-value="{{ $garageSpent }}" @endif
    data-action="input->deal-money#paint change->deal-money#paint">
    @csrf @method('put')
    <input type="hidden" name="commission_was" value="{{ $real->commission ?? '' }}">
    @if ($talk)<input type="hidden" name="talk" value="{{ $talk->id }}"><input type="hidden" name="seen" value="{{ $talk->price }}">@endif
    {{-- Отпечаток денег с открытия (`Deal::moneySig`): поменяли без этого окна — сохранение скажет, а не перезапишет. --}}
    <input type="hidden" name="money_sig" value="{{ $real->moneySig() }}">
    @if ($sale)<input type="hidden" name="_sale" value="{{ $sale }}">@endif
    <div class="list">
        @if ($schemeEdit)
            <x-deal.sale-row label="Покупатель платит" :value="$schemeWord" data-controller="emit" data-action="emit#send" data-emit-event-param="scheme-{{ $deal->id }}:open"/>
        @else
            <div class="row sale-row"><span class="sale-row-label">Покупатель платит</span><span class="sale-row-value">{{ $schemeWord }}</span><x-ui.chevron-space/></div>
        @endif
        @if (! $garage && $sum !== null)
            @if ($sumEdit)
                {{-- Сумма, подтверждённая менеджером, правится (11.12.2026, владелец по CTTM Cargoline: «модераторам дать права изменять
                     сумму сделки, которую менеджер подтвердил»; до того «Счёт и договор» 1 600 000 молча сохранялся 1 150 000): строка —
                     нажатие — поле на её месте (`deal-money#editSum`), закрытое поле в форму не идёт. --}}
                <x-deal.sale-row label="Сумма сделки" :value="Money::rub($sum)" :hidden="$sumOpen" data-action="deal-money#editSum"/>
            @else
                <div class="row sale-row"><span class="sale-row-label">Сумма сделки</span><span class="sale-row-value nums font-semibold">@if ($talk){{ Money::nums($talk->amount_was) }}&nbsp;→ @endif{{ Money::rub($sum) }}</span><x-ui.chevron-space/></div>
            @endif
        @endif
        @if ($owner !== null)
            <div class="row sale-row"><span class="sale-row-label">{{ $scheme === \App\Offers\DealScheme::OwnerDkp ? 'Собственнику' : 'Страховой' }}</span><span class="sale-row-value nums">{{ Money::rub($owner) }}</span><x-ui.chevron-space/></div>
        @elseif ($cost !== null)
            <div class="row sale-row"><span class="sale-row-label">Закупочная</span><span class="sale-row-value nums">{{ Money::rub($cost) }}</span><x-ui.chevron-space/></div>
        @endif
    </div>
    <div class="flex flex-col gap-3">
        @if ($garage || $sum === null)
            <x-ui.field name="sum" label="Сумма сделки, ₽" :value="$sum !== null ? Money::nums($sum) : null" :id="$fid.'-sum'" :sheet="$sheet" required/>
        @elseif ($sumEdit)
            <fieldset class="contents" data-deal-money-target="sumBox" @if (! $sumOpen) hidden disabled @endif>
                <x-ui.field name="sum" label="Сумма сделки, ₽" :value="Money::nums($sum)" :id="$fid.'-sum'" :sheet="$sheet" required>
                    @if ($confirmed !== null)
                        <x-slot:hint><p class="text-sm text-ink-muted">Подтверждена менеджером: {{ Money::rub($confirmed) }}</p></x-slot:hint>
                    @endif
                </x-ui.field>
            </fieldset>
        @endif
        @if ($fee && $rewardBar)
            {{-- Вознаграждение шкалой (11.12.2026, владелец выбрал вариант Б: «как при передаче в сделку», две шкалы): в сумме — доля
                 разницы суммы и закупочной ползунком, рублями или процентом; сверху — одним полем (разница 0, `deal_money_controller`
                 ставит её на лету по тумблеру и сумме). --}}
            <div class="flex flex-col gap-1.5">
                <x-deal.reward-split name="commission" :id="$fid.'-reward'" :value="$reward === null || $reward === '' ? null : (int) Money::rubles((string) $reward)"
                    :margin="$onTop ? 0 : max(0, (int) $sum - (int) $rewardBase)" tone="mgr" :rest="$split ? 'Остаётся' : 'Подбор'" :show-margin="false" blank-zero
                    :placeholder="$reward === null || $reward === '' ? 'не назначено' : 'не указано'" label="Вознаграждение" data-deal-money-target="reward">
                    <x-slot:side><x-deal.reward-side :on-top="$onTop" :id="$fid.'-side'" :sheet="$sheet" data-deal-money-target="side"/></x-slot:side>
                </x-deal.reward-split>
                @if ($hint !== null)
                    <div data-deal-money-target="hint"><button type="button" class="chip" data-action="deal-money#hint" data-deal-money-sum-param="{{ $hint }}">По доле {{ $deal->buyer?->deal_share }} %: {{ Money::nums($hint) }}</button></div>
                @endif
            </div>
        @elseif ($fee)
            <div class="flex flex-col gap-1.5">
                <x-ui.field name="commission" :label="$deal->forGarageBuyer() ? 'Вознаграждение покупателя, ₽' : 'Вознаграждение, ₽'" :value="$rewardShown" :id="$fid.'-reward'" :sheet="$sheet" digits
                    :placeholder="$onTop ? 'не указано' : 'не назначено'" data-deal-money-target="reward">
                    <x-slot:after-label><x-deal.reward-side :on-top="$onTop" :id="$fid.'-side'" :sheet="$sheet" data-deal-money-target="side"/></x-slot:after-label>
                </x-ui.field>
                @if ($hint !== null)
                    <div data-deal-money-target="hint"><button type="button" class="chip" data-action="deal-money#hint" data-deal-money-sum-param="{{ $hint }}">По доле {{ $deal->buyer?->deal_share }} %: {{ Money::nums($hint) }}</button></div>
                @elseif ($garageShare !== null)
                    <div data-deal-money-target="hint"><button type="button" class="chip" data-action="deal-money#hint" data-deal-money-target="shareChip">По доле {{ 100 - $garageShare }} %</button></div>
                @endif
            </div>
        @endif
    </div>
    {{-- Полоса «что кому»: подписи концов — счёт (или подбор по ссылке) и вознаграждение / всего. Две шкалы — без неё. --}}
    <div class="flex flex-col gap-1.5" @if ($rewardBar) hidden @endif>
        <div class="money-ends text-sm"><span data-deal-money-target="left"></span><span data-deal-money-target="right"></span></div>
        <div class="money-scale" aria-hidden="true">
            <span class="money-scale-seg money-scale-seg--cost" data-deal-money-target="segCost"></span>
            <span class="money-scale-seg money-scale-seg--car" data-deal-money-target="segCar"></span>
            <span class="money-scale-seg money-scale-seg--link" data-deal-money-target="segLink"></span>
            <span class="money-scale-seg money-scale-seg--mgr" data-deal-money-target="segMgr"></span>
            <span class="money-scale-seg money-scale-seg--cash" data-deal-money-target="segCash"></span>
            <span class="money-scale-seg money-scale-seg--rest" data-deal-money-target="segRest"></span>
        </div>
    </div>
    {{-- Вознаграждение не вписано — делить нечего: поля счёта и ссылки прячутся (`deal_money_controller`), полоса — «Не поделено». --}}
    @if ($split)
        <div data-deal-money-target="split"><x-deal.invoice-split :deal="$deal" :id="$fid"/></div>
    @endif
    @if ($contract && ! $garage)
        <details class="cash-part" @if ($cash || $errors->has('cash_part')) open @endif>
            <summary class="text-accent-text">+ Наличными мимо счёта</summary>
            <x-ui.field name="cash_part" label="Наличными мимо счёта, ₽" :value="$cash ? Money::nums($cash) : null" :id="$fid.'-cash'" placeholder="0"/>
        </details>
    @endif
    @if ($contract && auth()->user()?->canEditDeals())
        <div class="flex items-center justify-between gap-3">
            <label class="text-sm text-ink-muted" for="{{ $fid }}-vat">НДС в договоре и счёте за ТС</label>
            {{-- НДС — полем этой же формы (20.12.2026): уходит с «Сохранить» вместе с деньгами, а не своей отправкой по выбору. --}}
            <select id="{{ $fid }}-vat" name="vat_rate" class="field-input w-auto">
                @foreach (\App\Billing\Vat::RATES as $r)
                    <option value="{{ $r }}" @selected($contract->vatRate() === $r)>{{ \App\Billing\Vat::label($r) }}</option>
                @endforeach
            </select>
        </div>
        @if ($why = $contract->vatSource())<p class="-mt-2 text-right text-sm text-ink-muted">{{ $why }}</p>@endif
    @endif
    @if ($talk)
        @foreach ($bills as $bill)
            <p class="text-sm text-ink-muted">{{ $bill->isDocument() ? 'Отправлен счёт на '.Money::rub((float) $bill->total).', он станет недействительным' : 'Отправлена ссылка на '.Money::rub((float) $bill->total).', она станет недействительной' }}</p>
        @endforeach
    @endif
    <x-ui.sheet-foot>{{ $submit }}</x-ui.sheet-foot>
</form>
