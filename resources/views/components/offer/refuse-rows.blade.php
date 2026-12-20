{{-- Что с машиной после отказа от сделки (03.12.2026, владелец: «красивое меню из подтверждений с аватарками, как в блоке
     подтверждений, плюс отдать другому»; «Отказаться…» — с письмом поставщику или без) — одним куском у шторки «Отказ от сделки…»
     (`x-offer.refuse-sheet`, `sheet`: причина едет с выбранным, `refuse_controller`) и плашки вкладки «Отказ от сделки»
     (`admin.offers.now-block`, сделка уже отменена). Строка и есть действие:
     - подтверждение — шторка «Отдать» этого подтверждения (`give-bid-{id}`, её «Отдать» и есть «да»: цена, схема, вывоз);
     - «Другому менеджеру» — общая шторка «Отдать» (`give-{номер}`);
     - «Вернуть в продажу» — на часы (`ResaleRefused`), в шторке — рядом, на плашке — своей шторкой `refused-resale-{номер}`;
     - «Решу позже» — только в шторке, «Вы уверены?»;
     - «Отказаться…» (11.12.2026, владелец: «часто письмо писать и не нужно») — «Вы уверены?» (`refuse#drop`): «Да, отказаться» —
       сразу, без письма (`next=drop`), «Написать поставщику…» — окно письма «не актуально» (`RefuseDeal::drop` при отправке);
       поставщику заплатили — строки нет. --}}
{{-- `give` — только «Кому отдать» (шаг «Новая цена продажи», 20.12.2026: решения там — кнопками плашки). --}}
@props(['offer', 'sheet' => false, 'give' => false])
@php
    use App\Offers\BidState;
    use App\Support\Money;
    $n = $offer->number;
    $bids = $offer->bids->where('state', BidState::Active)
        ->sortBy([fn ($a, $b) => $a->isGarage() <=> $b->isGarage(), ['amount', 'desc'], ['created_at', 'asc'], ['id', 'asc']])->values();
    // Во вкладке «Отказ от сделки» сделки уже нет — платили ли поставщику, говорит сорвавшаяся (`RefuseDeal::lastRefused`).
    $deal = $offer->deal ?? \App\Offers\Actions\RefuseDeal::lastRefused($offer);
    $paid = $deal ? \App\Offers\Actions\RefuseDeal::supplierPaid($deal) : false;
    // Отказаться от машины на плашке (сделка уже отменена) может только админ CRM (`RefuseDeal::dropError`): модератору, открывшему
    // машину поиском, строку не рисуем — иначе «Отказаться от машины уже нельзя» в ответ.
    $canDrop = ! $paid && ($sheet || auth()->user()?->canManageCrm());
    $letter = $canDrop ? '/work/mail/new?offer='.$n.'&template='.\App\Mail\Template::notActual()->id.'&refuse=1' : null;
    // Шторка несёт причину туда, куда ушли (`refuse#carry`, `refuse#mail`); плашка — сделка уже отменена с причиной.
    $carry = $sheet ? 'refuse#carry ' : '';
    $close = $sheet ? ' sheet#close' : '';
@endphp
<div class="flex flex-col gap-1">
    <div class="text-sm text-ink-muted">Кому отдать</div>
    <div class="list">
        @foreach ($bids as $bid)
            @php
                $garage = $bid->isGarage();
                $zone = $garage || ! $bid->amount ? 'ok' : $offer->bidZone($bid->amount);
                $floor = $bid->frozenCost();
                $loss = ! $garage && $floor && $bid->amount !== null && $bid->amount <= $floor;
            @endphp
            <div @class(['bid-line', 'bid-row--loss' => $loss || $zone === 'high', 'bid-row--low' => ! $loss && in_array($zone, ['low', 'bad'], true), 'bid-row--ok' => ! $garage && ! $loss && $zone === 'ok'])>
                <button type="button" class="bid-line-main" data-controller="emit" data-action="{{ $carry }}emit#send{{ $close }}" data-emit-event-param="give-bid-{{ $bid->id }}:open">
                    <x-ui.avatar :user="$bid->user" :size="36"/>
                    <span class="min-w-0 flex-1">
                        <span class="bid-line-name">{{ $bid->user->shortName() }}</span>
                        <span class="bid-line-row">
                            <span class="bid-amount nums font-semibold">{{ $garage ? 'В гараж' : Money::rub($bid->amount) }}</span>
                            <span class="bid-line-when nums">{!! \App\Support\Ago::html($bid->created_at, true, words: false) !!}</span>
                        </span>
                    </span>
                    <x-ui.icon name="next" class="size-4 shrink-0 text-ink-muted"/>
                </button>
            </div>
        @endforeach
        <div class="bid-line">
            <button type="button" class="bid-line-main" data-controller="emit" data-action="{{ $carry }}emit#send{{ $close }}" data-emit-event-param="give-{{ $n }}:open">
                <x-ui.row-icon name="add"/>
                <span class="min-w-0 flex-1">Другому менеджеру</span>
                <x-ui.icon name="next" class="size-4 shrink-0 text-ink-muted"/>
            </button>
        </div>
    </div>
    @unless ($give)
    <div class="mt-3 text-sm text-ink-muted">Или</div>
    <div class="list">
        <div class="bid-line">
            @if ($sheet)
                <button type="button" class="bid-line-main group" data-action="refuse#resale" aria-expanded="false" data-refuse-target="resaleRow">
                    <x-ui.row-icon name="undo"/>
                    <span class="min-w-0 flex-1">Вернуть в продажу</span>
                    <x-ui.icon name="next" class="size-4 shrink-0 text-ink-muted transition-transform group-aria-expanded:rotate-90"/>
                </button>
                {{-- На сколько часов — тут же, под строкой: никто не подтвердит — в архив и поставщику «не актуально» (только
                     Т-Страхование, `SaleTerm::refusalLapses`); у остальных — срок поставщика строкой. --}}
                <div class="refuse-resale flex flex-col gap-3 px-4 pb-3" data-refuse-target="resale" hidden>
                    @if (\App\Offers\SaleTerm::refusalLapses($offer))
                        <x-ui.segment name="hours" :options="collect(\App\Offers\Actions\ResaleRefused::HOURS)->mapWithKeys(fn ($h) => [$h => $h.' ч'])->all()" value="24"/>
                        <p class="text-sm text-ink-muted">Если за это время никто не подтвердит, машина снимется с продажи, а поставщику уйдёт «не актуально»</p>
                    @else
                        <x-offer.resale-term :offer="$offer"/>
                    @endif
                    <button type="submit" name="next" value="resale" class="btn btn-accent btn-block"
                        data-turbo-confirm="{{ \App\Offers\Warnings::TITLE }}" data-turbo-confirm-text="Сделка отменится, машина вернётся в продажу" data-turbo-confirm-label="Да, вернуть в продажу" data-turbo-confirm-cancel="{{ \App\Offers\Warnings::cancel() }}" data-turbo-confirm-danger>Вернуть в продажу</button>
                </div>
            @else
                <button type="button" class="bid-line-main" data-action="sheet#open">
                    <x-ui.row-icon name="undo"/>
                    <span class="min-w-0 flex-1">Вернуть в продажу</span>
                    <x-ui.icon name="next" class="size-4 shrink-0 text-ink-muted"/>
                </button>
            @endif
        </div>
        @if ($sheet)
            <div class="bid-line">
                <button type="submit" name="next" value="later" class="bid-line-main"
                    data-turbo-confirm="{{ \App\Offers\Warnings::TITLE }}" data-turbo-confirm-text="Сделка отменится, машина подождёт во вкладке «Отказ от сделки»" data-turbo-confirm-label="Да, отложить" data-turbo-confirm-cancel="{{ \App\Offers\Warnings::cancel() }}" data-turbo-confirm-danger>
                    <x-ui.row-icon name="wait"/>
                    <span class="min-w-0 flex-1">Решу позже</span>
                </button>
            </div>
        @endif
        @if ($letter)
            {{-- В шторке — её же форма (причина едет с ней), на плашке сделка уже отменена — своя форма без причины. --}}
            <div class="bid-line" @unless ($sheet) data-controller="refuse" @endunless>
                @unless ($sheet)
                    <form method="post" action="/offers/{{ $n }}/refuse" data-refuse-target="form" hidden>@csrf</form>
                @endunless
                <button type="button" class="bid-line-main text-danger" data-action="refuse#drop" data-refuse-url-param="{{ $letter }}"
                    data-refuse-text-param="{{ $sheet ? \App\Offers\Warnings::DROP_DEAL : \App\Offers\Warnings::DROP_CAR }}">
                    <x-ui.row-icon name="blocked" class="!text-danger"/>
                    <span class="min-w-0 flex-1">Отказаться…</span>
                </button>
            </div>
        @endif
    </div>
    @endunless
</div>
