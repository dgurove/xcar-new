{{-- Деньги сделки одной формой: цена подтверждения, закупочная, разница, поле вознаграждения менеджера с живыми
     «Услугами подбора» (разница минус вознаграждение: наш счёт — за вычетом его, выплат менеджеру нет, 18.11.2026). Та же
     форма принимает подтверждение и правит сделку.
     С `scheme` — ещё кому платят за ТС (05.10.2026): ПРАЙМ по счёту, страхователю по ДКП или страховой напрямую. У двух
     последних — сколько собственнику или страховой (меньше закупочной — взаимозачёт), нам — подбор (цена минус эта сумма
     минус вознаграждение).
     07.10.2026: суммы строками (.fields), кнопка .sheet-foot (форма всегда в шторке). `fee` false — без вознаграждения
     (супер-покупатель покупает у нас сам, 10.10.2026): поле спрятано, услуги подбора — вся разница.
     15.10.2026: `cost` — закупочная, с которой менеджер подтверждал (закрепляется в сделке); `supplierCost` — нынешняя,
     если другая, строкой только для админа; у идущей сделки сумма собственнику не правится (`ownerLocked`).
     18.10.2026: `priced` — цену менеджеру вписывают тут же («Отдать» без подтверждения, поле `amount` — в слоте с
     `data-commission-target="price"`): разница и «нам остаётся» считаются по ходу набора, цена не выше закупочной —
     форма переспрашивает и шлёт согласие `loss`.
     28.10.2026: `costEditable` — закупочная менеджера полем (админ при принятии, владелец: «можешь поменять закупочную,
     которая будет у него в сделке»): по умолчанию с подтверждения, разница, взаимозачёт и согласие `loss` идут за ней.
     13.11.2026: `share` — доля менеджера от разницы (`users.deal_share`, владелец: «у Сахиба по умолчанию 50:50»);
     `prefill` (принятие) — пустое поле сразу долей, и поле идёт за разницей, пока его не правили руками.
     16.11.2026: вознаграждение — ползунком, суммой или процентом от разницы (`x-deal.reward-split`; чипа доли больше нет).
     25.11.2026: `rest`, `tone` — подпись остатка и тон полосы вознаграждения (`x-deal.reward-split`); слот `after` — под ней (шторка
     денег сделки ставит туда вторую полосу «на счёт | по ссылке» и наличные); `costFirst` — закупочная полем над слотом (над ценой
     продажи; владелец: «первым закупочная, вторым продажная»), `costLabel` — её подпись, `rubLabel` — подпись поля вознаграждения.
     04.12.2026: `vatAsk` — НДС поставщика не указан (`offers.supplier_vat` null): над схемой строка «НДС поставщика: С НДС | Без НДС»
     без отметки и обязательная (владелец: «Спрашивать НДС»; прежде схема вставала молча по «без НДС»). Схема по умолчанию и «Точно?»
     — от ответа (`commission#vat`): у каждой схемы оба переспроса, у формы обе схемы по умолчанию; пока ответа нет, схема не отмечена,
     если от ответа она разная.
     07.12.2026 (владелец: зелёная «не нажималась» — проверка молча гасила отправку без НДС; макет одобрен): третий ответ «Неизвестен»
     (`unknown` — НДС предложения не пишется, схема и «Точно?» по самому предложению), пока ответа нет — форма `is-vat-wait`: всё ниже
     приглушено (`.vat-gated`), кнопки `disabled`, главная говорит «Укажите НДС поставщика» (`commission#vat` снимает). `headed` — сумма
     уже в шапке шторки (принятие подтверждения), строки «Цена подтверждения» нет; слот `pick` — «Забирает автомобиль» над кнопками.
     С того же вечера (владелец: «если определили, всё равно надо, чтоб нажали; писать — судя по такому-то источнику с НДС, выберите»;
     «визуально выделять вариант, который скорее всего, зелёным обводить») спрашиваем и при известной ставке, кроме вписанной руками:
     над сегментом — откуда она (`SupplierVat::hint`), её вариант обведён лаймом (`.vat-sug`), но не отмечен. --}}
@props(['action', 'amount', 'cost' => null, 'commission' => null, 'submit' => 'Принять', 'confirm' => null, 'method' => 'post', 'id' => null, 'note' => null,
    'scheme' => null, 'schemes' => null, 'ownerPrice' => null, 'fee' => true, 'ownerLocked' => false, 'supplierCost' => null, 'priced' => false, 'costEditable' => false, 'schemeLocked' => false, 'offer' => null, 'share' => null, 'prefill' => false, 'letter' => false, 'stored' => false, 'rest' => 'Подбор', 'tone' => null, 'costFirst' => false, 'costLabel' => 'Закупочная менеджера', 'rubLabel' => 'Менеджеру', 'vatAsk' => false, 'headed' => false])
@php
    use App\Offers\DealScheme;
    use App\Support\Money;
    $current = old('commission', $commission);
    $id ??= 'commission-'.uniqid();
    $scheme = DealScheme::tryFrom((string) old('scheme', $scheme?->value ?? '')) ?? $scheme;
    // НДС спрашиваем — схема по умолчанию для обоих ответов (копией предложения: само оно не меняется, пока не приняли).
    $vatAsk = $vatAsk && $offer && $scheme && ! $schemeLocked;
    $vatHint = $vatAsk ? \App\Offers\SupplierVat::hint($offer) : null;
    // «С НДС» — ставкой подсказки, если она не 22 (ПРАЙМ 5 %, «НДС 20 %» в документе), иначе общей.
    $vatRate = $vatHint && $vatHint['rate'] > 0 ? $vatHint['rate'] : 22;
    $vatOld = old('supplier_vat');
    $withVat = $vatAsk ? (clone $offer)->forceFill(['supplier_vat' => $vatRate, 'prices_include_vat' => true]) : null;
    $noVat = $vatAsk ? (clone $offer)->forceFill(['supplier_vat' => 0, 'prices_include_vat' => false]) : null;
    // «Неизвестен» — без угаданной ставки (`GiveController` её снимает): схема и «Точно?» как у предложения без НДС.
    $unknownVat = $vatAsk ? (clone $offer)->forceFill(['supplier_vat' => null, 'prices_include_vat' => false]) : null;
    $vatUnknown = $vatOld === 'unknown';
    $vatAnswered = $vatOld !== null && $vatOld !== '';
    $vatDefaults = $vatAsk ? ['vat' => DealScheme::forOffer($withVat), 'novat' => DealScheme::forOffer($noVat), 'unknown' => DealScheme::choiceFor($offer->vendor?->deal_format, DealScheme::forOffer($unknownVat))] : null;
    $vatWait = $vatAsk && ! $vatAnswered;
    if ($vatAsk && old('scheme') === null) {
        $scheme = match (true) {
            $vatUnknown => $vatDefaults['unknown'],
            $vatAnswered => (int) $vatOld > 0 ? $vatDefaults['vat'] : $vatDefaults['novat'],
            default => null,
        };
    }
    // Ответ уже был (форма вернулась с ошибкой) — переспрос «Точно?» по нему; «Неизвестен» — по самому предложению.
    $askOffer = match (true) {
        $vatAsk && $vatUnknown => $unknownVat,
        $vatAsk && $vatAnswered => (int) $vatOld > 0 ? $withVat : $noVat,
        default => $offer,
    };
    // ДКП и «страховой напрямую»: покупатель платит не нам — сумма ему, нам подбор, вознаграждение удерживает менеджер.
    $dkp = (bool) $scheme?->paysSelection();
    $payee = $scheme?->payeeLabel() ?? DealScheme::OwnerDkp->payeeLabel();
    $owner = old('owner_price', $ownerPrice ?? $cost);
    $costNow = $costEditable ? (Money::rubles(old('cost')) ?: $cost) : $cost;
    $margin = $costNow === null ? null : (int) $amount - $costNow;
    $share = $fee ? $share : null;
    if ($prefill && $share !== null && ($current === null || $current === '') && $margin !== null && ($amount || ! $priced)) {
        $current = \App\Offers\Deal::shareOf($margin, $share);
    }
@endphp
<form method="post" action="{{ $action }}" class="flex flex-col gap-4{{ $vatWait ? ' is-vat-wait' : '' }}" data-scheme-guard data-controller="commission" data-commission-amount-value="{{ $amount }}" @if ($costNow !== null) data-commission-cost-value="{{ $costNow }}" @endif
    @if ($margin !== null) data-commission-margin-value="{{ $margin }}" @endif @if ($confirm) data-turbo-confirm="{{ $confirm }}" @endif>
    @csrf
    @if ($method !== 'post')@method($method)@endif
    {{-- Что стояло, когда форму нарисовали (22.11.2026, 2611123939: «Цена» гаражной посчитала долю, а вторая отправка той же формы с
         пустым полем стёрла её в ноль): пустое поле при пустом «было» не стирает появившееся с тех пор (`DealController::money`). --}}
    <input type="hidden" name="commission_was" value="{{ ($stored === false ? $commission : $stored) ?? '' }}">
    @if ($priced || $costEditable)<input type="hidden" name="loss" value="" data-commission-target="loss">@endif
    @if ($costEditable && $costFirst)
        <div class="field @error('cost') field-invalid @enderror">
            <label for="{{ $id }}-cost" class="field-label">{{ $costLabel }}</label>
            <input type="hidden" name="cost" data-commission-target="costAmount" value="{{ $costNow }}">
            <input id="{{ $id }}-cost" type="text" inputmode="decimal" class="field-input nums" data-controller="digits" data-digits-decimals-value="0" data-commission-target="costDisplay" data-action="input->digits#format input->commission#input" value="{{ $costNow ? Money::nums((int) $costNow) : '' }}" autocomplete="off">
            @error('cost')<p class="field-error">{{ $message }}</p>@enderror
        </div>
    @endif
    {{ $slot }}
    {{-- Схема сделки меняется своей строкой «Схема» (`x-deal.scheme`, 03.11.2026): в «Деньгах» — только она сама, без выбора. --}}
    @if ($scheme && $schemeLocked)
        <input type="hidden" name="scheme" value="{{ $scheme->value }}">
    @elseif ($scheme || $vatAsk)
        {{-- Схема — сегментом «Р.О.С. | ПРАЙМ | Страховой | Владельцу» (`DealScheme::short`, как «Кто продаёт» окна денег) и одной серой
             строкой выбранной (`hint`, 18.12.2026, владелец выбрал вариант 2 макета `accept-sheet-2026-12-18`: строки с двумя фразами —
             «месиво»; до того строками с 03.11.2026: чипы «ПРАЙМ по счёту / Страховой напрямую» путали). Не умолчание — «Точно?»
             (`data-ask`, `scheme-guard` в `price-guard.js`; сервер — `DealScheme::unusual` и `scheme_ok`). --}}
        @if ($vatAsk)
            <div class="flex flex-col gap-2" data-commission-target="vatRow" data-scheme-vat="{{ $vatDefaults['vat']->value }}" data-scheme-novat="{{ $vatDefaults['novat']->value }}" data-scheme-unknown="{{ $vatDefaults['unknown']?->value }}">
                <span class="field-label">НДС поставщика<x-ui.req/></span>
                @if ($vatHint)<p class="vat-hint"><x-ui.icon name="recognize" class="size-4 shrink-0"/><span>{{ $vatHint['text'] }}</span></p>@endif
                @php
                    $vatOptions = [
                        $vatRate => ['label' => $vatRate === 22 ? 'С НДС' : 'НДС '.\App\Billing\Vat::label($vatRate), 'class' => $vatHint && $vatHint['rate'] > 0 ? 'vat-sug' : null,
                            'attrs' => array_filter(['data-ask' => $vatHint && $vatHint['rate'] === 0 ? \App\Offers\Warnings::vatAgainstHint($vatHint, $vatRate) : null])],
                        '0' => ['label' => 'Без НДС', 'class' => $vatHint && $vatHint['rate'] === 0 ? 'vat-sug' : null,
                            'attrs' => array_filter(['data-ask' => $vatHint && $vatHint['rate'] > 0 ? \App\Offers\Warnings::vatAgainstHint($vatHint, 0) : null])],
                        'unknown' => 'Неизвестен',
                    ];
                @endphp
                <x-ui.segment name="supplier_vat" data-action="change->commission#vat" :options="$vatOptions"
                    :value="$vatUnknown ? 'unknown' : ($vatAnswered ? ((int) $vatOld > 0 ? $vatRate : 0) : null)"/>
                @error('supplier_vat')<p class="field-error">{{ $message }}</p>@enderror
            </div>
        @endif
        <div class="vat-gated flex flex-col gap-1.5">
            <span class="field-label">Договор и оплата за ТС</span>
            @if ($errors->has('scheme_check'))<input type="hidden" name="scheme_ok" value="1">@endif
            @php
                $schemeOptions = collect($schemes ?? DealScheme::casesFor(null))->mapWithKeys(fn ($s) => [$s->value => ['label' => $s->short(),
                    'attrs' => array_filter(['data-selection' => $s->paysSelection() ? '1' : '0', 'data-payee' => $s->payeeLabel(), 'data-hint' => $s->hint(),
                        'data-ask' => $offer ? DealScheme::unusual($askOffer, $s) : null,
                        'data-ask-vat' => $vatAsk ? DealScheme::unusual($withVat, $s) : null, 'data-ask-novat' => $vatAsk ? DealScheme::unusual($noVat, $s) : null,
                        'data-ask-unknown' => $vatAsk ? DealScheme::unusual($unknownVat, $s) : null], fn ($v) => $v !== null && $v !== '')]])->all();
            @endphp
            <x-ui.segment name="scheme" action="commission#scheme" :value="$scheme?->value" :options="$schemeOptions"/>
            <p class="text-sm text-ink-muted empty:hidden" data-commission-target="hint">{{ $scheme?->hint() }}</p>
            @error('scheme')<p class="field-error">{{ $message }}</p>@enderror
        </div>
    @endif
    <div class="vat-gated flex flex-col gap-3">
        @if ($headed)<span class="field-label -mb-1">Оплата</span>@endif
        @if ($costEditable && ! $costFirst)
            <div class="field @error('cost') field-invalid @enderror">
                <label for="{{ $id }}-cost" class="field-label">{{ $costLabel }}</label>
                <input type="hidden" name="cost" data-commission-target="costAmount" value="{{ $costNow }}">
                <input id="{{ $id }}-cost" type="text" inputmode="decimal" class="field-input nums" data-commission-target="costDisplay" data-action="input->commission#input" value="{{ $costNow ? Money::nums((int) $costNow) : '' }}" autocomplete="off">
                @error('cost')<p class="field-error">{{ $message }}</p>@enderror
            </div>
        @endif
        @if ($scheme || $vatAsk)
            <div class="field @error('owner_price') field-invalid @enderror" data-commission-target="dkpOnly" @unless ($dkp) hidden @endunless>
                <label for="{{ $id }}-owner" class="field-label"><span data-commission-target="payee">{{ $payee }}</span>, ₽</label>
                <input type="hidden" name="owner_price" data-commission-target="ownerAmount" value="{{ $owner }}">
                <input id="{{ $id }}-owner" type="text" class="field-input nums" data-commission-target="ownerDisplay" data-action="input->commission#input" value="{{ $owner ? Money::nums((int) $owner) : '' }}" autocomplete="off" @if ($ownerLocked) readonly @endif>
                <p class="col-span-full pb-2 text-right text-sm text-ink-muted empty:hidden" data-commission-target="offset"></p>
                @error('owner_price')<p class="field-error">{{ $message }}</p>@enderror
            </div>
        @endif
        {{-- Пустой блок не рисуется: в «Принять» админа строк нет (закупочная полем, разница — в шкале), а пустой ряд давал зазор. --}}
        @if ((! $priced && ! $headed) || ! $costEditable || ($supplierCost !== null && $supplierCost !== $costNow) || (($margin !== null || $costEditable) && ! $fee))
        <dl class="grid grid-cols-[auto_1fr] items-baseline gap-x-4 gap-y-1.5">
            @unless ($priced || $headed)<dt class="text-sm text-ink-muted">Цена подтверждения</dt><dd class="nums text-right">{{ Money::rub($amount) }}</dd>@endunless
            @unless ($costEditable)<dt class="text-sm text-ink-muted">Закупочная</dt><dd class="nums text-right">{{ $cost === null ? 'не указана' : Money::rub($cost) }}</dd>@endunless
            @if ($supplierCost !== null && $supplierCost !== $costNow)<dt class="text-sm text-ink-muted">Закупочная поставщика</dt><dd class="nums text-right">{{ Money::rub($supplierCost) }}</dd>@endif
            {{-- Разница — справа в шапке шкалы вознаграждения (18.12.2026, «месиво»); строкой — только без шкалы. --}}
            @if (($margin !== null || $costEditable) && ! $fee)<dt class="text-sm text-ink-muted" data-commission-target="oursOnly" @if ($dkp) hidden @endif>Разница</dt><dd class="nums text-right font-semibold {{ $margin < 0 ? 'text-danger' : '' }}" data-commission-target="oursOnly margin" @if ($dkp) hidden @endif>{{ $margin === null || ($priced && ! $amount) ? '' : Money::rub($margin) }}</dd>@endif
        </dl>
        @endif
        {{-- Вознаграждение ползунком, суммой или процентом от разницы (`x-deal.reward-split`, 16.11.2026); доля менеджера
             `users.deal_share` — предзаполнением, поле идёт за разницей процентом, пока сумму не вписали руками. --}}
        <div @unless ($fee) hidden @endunless>
            <x-deal.reward-split name="commission" :id="$id" :value="$current === null || $current === '' ? null : (int) $current" :margin="$margin !== null && ($amount || ! $priced) ? $margin : null"
                :follow="$prefill && $share !== null && $current !== null && $margin !== null && (int) $current === \App\Offers\Deal::shareOf($margin, $share)" :share="$prefill ? $share : null"
                :show-margin="true" :hidden="['data-commission-target' => 'amount']" :rest="$rest" :tone="$tone" :rub-label="$rubLabel" data-commission-target="display" data-action="input->commission#input"/>
        </div>
        {{ $after ?? '' }}
    </div>
    @if ($margin !== null || $scheme || $vatAsk)
        {{-- Услуги подбора у ПРАЙМ — уже подписью на полосе вознаграждения (16.11.2026): строкой — только у ДКП и «страховой
             напрямую» (не из разницы) и без вознаграждения (супер-покупатель). --}}
        <dl class="vat-gated grid grid-cols-[auto_1fr] items-baseline gap-x-4" @if ($fee) data-commission-target="dkpOnly" @unless ($dkp) hidden @endunless @endif>
            <dt class="text-sm text-ink-muted">Услуги подбора</dt>
            <dd class="nums text-right text-lg font-semibold" data-commission-target="ours">{{ $margin !== null && ($amount || ! $priced) ? Money::rub($margin - (int) $current) : '' }}</dd>
        </dl>
    @endif
    @if ($note ?? null)<p class="text-sm text-ink-muted">{{ $note }}</p>@endif
    {{-- «Забирает автомобиль» (`x-offer.pickup-choice`) — внизу, над кнопками (07.12.2026, макет владельца). --}}
    @isset($pick)<div class="vat-gated flex flex-col gap-4">{{ $pick }}</div>@endisset
    {{-- Над кнопкой — «Не снимать с продажи» у «Принять» / «Отдать» (`x-offer.keep-selling`). --}}
    {{ $keep ?? '' }}
    {{-- Принятие, после которого маршрут попросит письмо вендору, — выбор «и написать письмо» / «без письма» (`x-offer.give-foot`). --}}
    @if ($letter && $offer)
        <x-offer.give-foot :offer="$offer" :label="$submit" :off="$vatWait"/>
    @else
        <x-ui.sheet-foot :disabled="$vatWait">@if ($vatAsk)<span class="vat-off">Нужен НДС поставщика</span><span class="vat-on">{{ $submit }}</span>@else{{ $submit }}@endif</x-ui.sheet-foot>
    @endif
</form>
