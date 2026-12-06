{{-- Что сейчас с предложением и что с этим сделать — плашкой сверху окошка, тем же видом, что «Цены» черновика и «Приём»
     (19.10.2026, владелец: «непонятно, что от тебя хотят в этом окне», «к унификации»): кнопками, а не пунктами «Действий».
     Слот («Публикация») — когда выйдет, «Выставить сейчас», «Перенести» (шторка слотов), «Убрать из слота»; на аукционе —
     «Вернуть в продажу» (шторка `x-offer.resale-sheet`) и «В черновики»; архив — «Вернуть в черновики» и красным «Удалить
     навсегда»; «Без подтверждений» — цена, срок, кому и «Вернуть в продажу» / «В архив» (06.11.2026, ниже). На аукционе первой — «Продана на аукционе» (шторка `x-offer.auction-sale-sheet`, 20.10.2026). Этих пунктов в «Действиях» тогда нет. --}}
@php
    use App\Offers\{OfferState, Slots};
    $kind = match (true) {
        $offer->state === OfferState::Open && $offer->refused_at && ! $offer->lapse_since => 'refused',
        $offer->isScheduled() => 'slot',
        $offer->onAuction() => 'auction',
        \App\Offers\Actions\ReturnToSale::unsold($offer) => 'unsold',
        default => 'archive',
    };
@endphp
<section class="now-card flex w-full flex-col gap-3 rounded-(--radius-l) bg-surface-2 p-3">
    @if ($kind === 'refused')
        {{-- «Отказ от сделки» (19.11.2026, начальник: «Менеджер отказался»; 03.12.2026 — и «Отказ от сделки…» админа, `RefuseDeal`): чья
             сделка сорвалась и почему (`close_note`), ниже — те же строки, что в шторке отказа (`x-offer.refuse-rows`): отдать
             подтвердившему или другому менеджеру, «Вернуть в продажу» на часы, «Написать отказ поставщику…». --}}
        @php $refusedDeal = \App\Offers\Actions\RefuseDeal::lastRefused($offer); @endphp
        <div>
            <h2 class="text-base font-medium">Отказ от сделки <span class="nums text-sm font-normal text-ink-muted">{!! \App\Support\Ago::html($offer->refused_at, true, words: false) !!}</span></h2>
            @if ($refusedDeal?->buyer || $refusedDeal?->close_note)
                <p class="mt-1 text-sm text-ink-muted">{{ collect([$refusedDeal->buyer?->shortName(), $refusedDeal->close_note])->filter()->implode(': ') }}</p>
            @endif
        </div>
        <div data-controller="sheet" class="contents">
            <x-offer.refuse-rows :offer="$offer"/>
            <x-ui.sheet :id="'refused-resale-'.$n" title="Вернуть в продажу">
                <form method="post" action="/offers/{{ $n }}/refused-resale" class="flex flex-col gap-4">
                    @csrf
                    {{-- Часы и «не актуально» — только у Т-Страхования (06.12.2026, `SaleTerm::refusalLapses`); остальным — срок поставщика. --}}
                    @if (\App\Offers\SaleTerm::refusalLapses($offer))
                        <x-ui.segment name="hours" :options="collect(\App\Offers\Actions\ResaleRefused::HOURS)->mapWithKeys(fn ($h) => [$h => $h.' ч'])->all()" value="24"/>
                        <p class="text-sm text-ink-muted">Если за это время никто не подтвердит, машина снимется с продажи, а поставщику уйдёт «не актуально»</p>
                    @else
                        <x-offer.resale-term :offer="$offer"/>
                    @endif
                    <x-ui.sheet-foot type="submit" variant="primary">Вернуть в продажу</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </div>
    @elseif ($kind === 'slot')
        <h2 class="text-base font-medium">Выйдет {{ Slots::phrase($offer->slot_at) }}</h2>
        <div class="flex flex-wrap gap-2" data-controller="sheet">
            <form method="post" action="/offers/{{ $n }}/state" data-price-guard="publish" data-price-guard-offer="{{ $n }}" class="flex basis-full">
                @csrf<input type="hidden" name="state" value="open"><input type="hidden" name="when" value="{{ Slots::NOW }}">
                <button class="btn btn-s btn-quiet flex-1">Выставить сейчас</button>
            </form>
            <button type="button" class="btn btn-s btn-quiet min-w-0 flex-1" data-action="sheet#open">Перенести</button>
            <form method="post" action="/offers/{{ $n }}/unschedule" class="flex min-w-0 flex-1">@csrf<button class="btn btn-s btn-quiet min-w-0 flex-1">Убрать из слота</button></form>
            <x-offer.publish-sheet :offer="$offer" :id="'slot-move-'.$n" :action="'/offers/'.$n.'/state'" state="open" title="Перенести" move/>
        </div>
    @elseif ($kind === 'unsold')
        {{-- «Без подтверждений» (06.11.2026, владелец: «удобно сразу быстро либо вернуть, либо архивировать», «стремиться, чтобы
             список был пустой»): что было — когда кончился приём и сколько раз выставляли; решение — одной плашкой: цена
             продажи с подсказками ниже (подтверждений не было — чаще всего дорого), срок приёма и кому — теми же полями, что «Показ», кому — как в прошлый
             раз; «Вернуть в продажу» — сразу (`ReturnToSale`), «В архив» — без переспроса (из «Архива» вернут одной кнопкой).
             Строка уходит, карточка идёт к следующей (`OfferController::ADVANCE`). --}}
        @php
            $asking = (int) $offer->asking_price;
            $times = $offer->events()->where('type', \App\Offers\OfferEventType::StateChanged)->where('payload->to', OfferState::Open->value)->count();
            $cut = fn (float $k) => (int) (floor($asking * $k / 1000) * 1000);
            $hints = $asking ? array_filter(['−5 %' => $cut(.95), '−10 %' => $cut(.9), '−50 000' => $asking - 50000], fn ($v) => $v >= \App\Offers\Pricing::MIN) : [];
        @endphp
        {{-- Плотно, как «Цены» черновика (06.11.2026, владелец: «зачем огромный отступ, шрифт огромный»): дата — в строке
             заголовка, поля — подписью сверху на светлой плашке, а не строкой настроек. --}}
        <div class="flex flex-wrap items-baseline gap-x-2">
            <h2 class="text-base font-medium">Без подтверждений</h2>
            <span class="nums text-sm text-ink-muted">приём закрыт {{ \App\Support\Ago::day($offer->intake_closed_at, true) }}@if ($times > 1), выставляли {{ $times }} {{ \App\Support\Plural::of($times, ['раз', 'раза', 'раз']) }}@endif</span>
        </div>
        <form method="post" action="/offers/{{ $n }}/resale" id="unsold-{{ $n }}" class="unsold-form flex flex-col gap-2" data-price-guard="whole" data-price-guard-offer="{{ $n }}">
            @csrf @if ($errors->has('price_check'))<input type="hidden" name="price_ok" value="1">@endif
            <div class="flex flex-col gap-1.5" data-put-scope>
                <div class="field @error('asking_price') field-invalid @enderror">
                    <div class="flex items-center gap-3">
                    <label for="unsold-price-{{ $n }}" class="field-label shrink-0 !mb-0">Цена продажи, ₽</label>
                    <input type="text" id="unsold-price-{{ $n }}" name="asking_price" inputmode="decimal" autocomplete="off" required class="field-input nums !bg-surface min-w-0 flex-1 text-right"
                        data-controller="digits" data-action="input->digits#format" value="{{ old('asking_price', $asking ? \App\Support\Money::nums($asking) : '') }}">
                    </div>
                    @error('asking_price')<span class="field-error">{{ $message }}</span>@enderror
                </div>
                @if ($hints)
                    <div class="sheet-chips">
                        @foreach ($hints as $label => $value)
                            <button type="button" class="chip nums" data-controller="put" data-action="put#set" data-put-value-param="{{ \App\Support\Money::nums($value) }}" data-put-keep-param="true">{{ $label }}</button>
                        @endforeach
                        <button type="button" class="chip nums" data-controller="put" data-action="put#set" data-put-value-param="{{ \App\Support\Money::nums($asking) }}" data-put-keep-param="true">Как было</button>
                    </div>
                @endif
                @if ($offer->floor_price)
                    <p class="flex flex-wrap items-baseline gap-x-2 text-sm text-ink-muted"><span class="nums">закупочная {{ \App\Support\Money::rub($offer->floor_price) }}</span><x-offer.margin :m="$offer->marginMark()"/></p>
                @endif
            </div>
            {{-- Срок и «Кому» — те же поля, что у «Показа» (12.11.2026): «3 дня», «Неделя», дата; кому — как в прошлый раз. --}}
            <x-offer.close-field :offer="$offer" :id="'unsold-close-'.$n" :value="old('bids_close_at')"/>
            <x-audience.field :value="$offer->audience_rules ? json_encode($offer->audience_rules) : ''" :rules="\App\Offers\AudienceRules::of($offer)" :sheet="'audience-'.$n.'-unsold'"/>
        </form>
        <div class="flex flex-wrap gap-2">
            <button form="unsold-{{ $n }}" class="btn btn-s btn-accent min-w-0 flex-1">Вернуть в продажу</button>
            <form method="post" action="/offers/{{ $n }}/state" class="flex">
                @csrf<input type="hidden" name="state" value="{{ OfferState::Archived->value }}">
                <button class="btn btn-s btn-quiet">В архив</button>
            </form>
        </div>
    @elseif ($kind === 'auction')
        <h2 class="text-base font-medium">На аукционе{{ $offer->auction_at ? ' с '.\App\Support\Ago::day($offer->auction_at) : '' }}</h2>
        <div class="flex flex-wrap gap-2">
            @if (\App\Offers\Actions\SellAtAuction::allows($offer, auth()->user()))
                <button type="button" class="btn btn-s btn-accent basis-full" data-controller="emit" data-action="emit#send" data-emit-event-param="auction-sale-{{ $n }}:open">Продана на аукционе</button>
            @endif
            <button type="button" class="btn btn-s btn-quiet min-w-0 flex-1" data-controller="emit" data-action="emit#send" data-emit-event-param="resale:open">Вернуть в продажу</button>
            <form method="post" action="/offers/{{ $n }}/auction" class="flex">@csrf @method('delete')<button class="btn btn-s btn-quiet">В черновики</button></form>
        </div>
    @else
        @php $declined = $offer->state === OfferState::Cancelled ? $offer->declinedDeal : null; @endphp
        @if ($declined)
            {{-- Отказ поставщика (28.10.2026): когда, кто отметил, менеджер сделки и причина словами. В окне менеджер уже в плашке
                 сведений над этим (`admin.car.facts`) — тогда «сделка …» не повторяем (15.11.2026). --}}
            @php $by = $offer->events()->where('type', \App\Offers\OfferEventType::SupplierDeclined)->with('user')->first(); @endphp
            <div>
                <h2 class="text-base font-medium text-danger">Поставщик отказал{{ $declined->closed_at ? ' '.\App\Support\Ago::day($declined->closed_at) : '' }}</h2>
                <p class="text-sm text-ink-muted">{{ collect([$declined->buyer && ! (($holderActs ?? false) && ($car->holder()['user'] ?? null)?->id === $declined->buyer_id) ? 'сделка '.$declined->buyer->shortName() : null, $by?->user ? 'отметил '.$by->user->shortName() : null])->filter()->implode(', ') }}</p>
                @if ($declined->close_note)<p class="mt-2">{{ $declined->close_note }}</p>@endif
            </div>
        @else
            <h2 class="text-base font-medium">{{ $offer->state === OfferState::Cancelled ? 'Снято' : 'В архиве' }}</h2>
        @endif
        <div class="flex flex-wrap gap-2">
            @foreach ($transitions as [$next, $label])
                <form method="post" action="/offers/{{ $n }}/state" data-price-guard="publish" data-price-guard-offer="{{ $n }}" class="flex min-w-0 flex-1">
                    @csrf<input type="hidden" name="state" value="{{ $next->value }}">
                    <button class="btn btn-s btn-quiet min-w-0 flex-1">{{ $label }}</button>
                </form>
            @endforeach
            @if ($restore ?? false)
                <form method="post" action="/offers/{{ $n }}/restore-declined" class="flex min-w-0 flex-1" data-turbo-confirm="Восстановить сделку?" data-turbo-confirm-text="Сделка снова пойдёт у того же менеджера с шага, где её закрыли отказом" data-turbo-confirm-label="Да, восстановить">
                    @csrf<button class="btn btn-s btn-accent min-w-0 flex-1">Восстановить</button>
                </form>
            @endif
            @if ($purge)
                <form method="post" action="/offers/{{ $n }}/purge" class="flex" data-turbo-frame="_top" data-turbo-confirm="Удалить навсегда? Фото, документы, сделки, чаты и счета по нему удалятся без возврата" data-turbo-confirm-label="Удалить">
                    @csrf<button class="btn btn-s btn-danger">Удалить навсегда</button>
                </form>
            @endif
        </div>
    @endif
</section>
