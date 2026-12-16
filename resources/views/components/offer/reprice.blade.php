{{-- Переоценка на решение (28.10.2026, владелец: «по такому-то письму такая-то переоценка, с возможностью принять или
     отменить»; `Offers\Reprice`). Плашка наверху окошка и редактора: было → стало, откуда, «Открыть письмо», «Отклонить» и
     «Применить…». Шторка — новая цена (правится), у открытого цена продажи (заявленная пустая — идёт за закупочной), и решение по каждому, кто сейчас
     подтвердил, и по сделке: «Оставить | Обновить | Спросить» в любую сторону (03.11.2026, владелец: менеджера спрашивает только
     админ; «Спросить» — вопрос `RepriceAsk` цифрами, ни слова письма; кто разницы не видит — без «Спросить»); с 07.12.2026
     отмечено сразу (`$pick`: упала — «Оставить», выросла — «Спросить»), «Применить» — когда решено по всем (`reprice_controller`). Вписали закупочную в редакторе при подтвердивших — шторка открывается у автора сама, один раз. --}}
@props(['offer', 'reprice', 'sheetOnly' => false])
@php
    use App\Support\Money;
    ['bids' => $bids, 'deal' => $deal] = \App\Offers\Reprice::affected($offer);
    $id = 'reprice-'.$reprice->id;
    $diff = $reprice->to_price - (int) $reprice->from_price;
    // Админ вписал закупочную в редакторе — шторка открывается один раз, по метке `DetectReprice::open`.
    $mine = session('reprice-open') == $reprice->id;
    $dealLocked = $deal && ! $deal->moneyEditable();
    $open = $offer->state === \App\Offers\OfferState::Open;
    // Вознаграждение правится, где его показывают «Деньги» сделки (`x-deal.money`) и по счёту ещё не платили.
    // Модератор разбирает сам, с предупреждением (07.12.2026, `Warnings::repriceStaff`): строкой в шторке и «Вы уверены?».
    // Что отмечено сразу (07.12.2026, владелец: «если меньше стала — по умолчанию не говорить, если подорожала — конечно говорить»):
    // упала — «Оставить», выросла — «Спросить», где спросить нельзя — «Обновить»; вернулись с ошибкой — как выбрали.
    $pick = fn (?string $old, int $from, bool $asks) => $old ?? ($reprice->to_price < $from ? 'keep' : ($asks ? 'ask' : 'update'));
    $warn = auth()->user()?->canManageCrm() ? null : \App\Offers\Warnings::repriceStaff();
    $rewardEditable = $deal && ! $dealLocked && ! $deal->isAuction() && (! $deal->isGarage() || ($deal->namesBuyer() && $deal->amount !== null));
@endphp
{{-- `reprice:open` — «Принять…» из шага «Переоценка» (`x-route.path`). --}}
{{-- `sheet-only` — пока идёт сделка, переоценку показывает шаг пути «Переоценка» (`x-route.reprice-step`, 04.11.2026): здесь
     только шторка, которую открывает его «Разобрать». --}}
<div {{ $attributes->class($sheetOnly ? 'contents' : 'proposal reprice') }} data-controller="sheet" data-action="reprice:open@window->sheet#open">
    @unless ($sheetOnly)
    <div class="proposal-body">
        <span class="proposal-mark" aria-hidden="true"><x-ui.icon :name="$reprice->source === 'letter' ? 'mail' : 'edit'" class="size-4"/></span>
        <div class="min-w-0 flex-1">
            <p class="text-ink">Переоценка {{ $reprice->sourceLabel() }}</p>
            <p class="nums text-sm text-ink-muted"><s>{{ Money::nums((int) $reprice->from_price) }}</s> → <span class="font-semibold text-ink">{{ Money::rub($reprice->to_price) }}</span> ({{ $diff > 0 ? '+' : '−' }}{{ Money::nums(abs($diff)) }})</p>
            {{-- У Альфы в письме — оценочная, закупочная — от неё (04.11.2026, владелец: «пишется, что новая закупочная, — неправда»). --}}
            @if ($reprice->value)<p class="nums text-sm text-ink-muted">оценочная {{ Money::nums($reprice->value) }} + {{ Money::nums($reprice->to_price - $reprice->value) }}</p>@endif
            {{-- Условие B2B «без переоценок» (01.12.2026): не запрещаем, предупреждаем. --}}
            @if (($final = \App\Vendors\B2bTerm::finalName($offer)) !== null)<p class="text-sm text-danger">По условиям «{{ $final }}» переоценок нет</p>@endif
        </div>
    </div>
    <div class="proposal-acts">
        @if ($reprice->message_id)<x-mail.window-button :url="'/offers/'.$offer->number.'/letters?at='.$reprice->message_id" label="Письмо" class="btn-s"/>@endif
        <form method="post" action="/offers/{{ $offer->number }}/reprices/{{ $reprice->id }}" data-turbo-confirm="Отклонить переоценку? Закупочная останется {{ Money::rub((int) $reprice->from_price) }}" data-turbo-confirm-label="Отклонить" @if ($warn) data-turbo-confirm-text="{{ $warn }}" @endif>
            @csrf @method('delete')
            <button class="btn btn-s btn-quiet text-danger">Отклонить</button>
        </form>
        <button type="button" class="btn btn-s btn-accent" data-action="sheet#open" aria-controls="{{ $id }}">Применить…</button>
    </div>
    @endunless
    <x-ui.sheet :id="$id" title="Переоценка" tall :open="$mine || old('_reprice') == $reprice->id">
        <form method="post" action="/offers/{{ $offer->number }}/reprices/{{ $reprice->id }}" class="flex flex-col gap-4" data-controller="reprice" @if ($offer->state === \App\Offers\OfferState::Open) data-price-guard="whole" data-price-guard-offer="{{ $offer->number }}" data-price-guard-floor="price" @endif
              data-reprice-from-value="{{ (int) $reprice->from_price }}" data-reprice-publish-value="{{ (int) $offer->publish_price }}" @if ($offer->min_bid_share) data-reprice-share-value="{{ $offer->min_bid_share }}" @endif
              @if ($warn) {{ \App\Offers\Warnings::html($warn, 'Да, применить') }} @endif>
            @csrf @if ($errors->has('price_check'))<input type="hidden" name="price_ok" value="1">@endif
            <input type="hidden" name="_reprice" value="{{ $reprice->id }}">
            @error('reprice')<x-ui.flash tone="danger">{{ $message }}</x-ui.flash>@enderror
            @if ($warn)<p class="text-sm text-ink-muted">{{ $warn }}</p>@endif
            @if (($final = \App\Vendors\B2bTerm::finalName($offer)) !== null)<p class="text-sm text-danger">По условиям «{{ $final }}» страховая обещала цену без переоценок</p>@endif
            {{-- Оценочная из письма и выбор правила переоценки: +50 000 или +5 % (`Pricing::rebids`), меньшее — сразу в поле. --}}
            @if ($reprice->value)
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-ink-muted">Оценочная{{ $reprice->source === 'letter' ? ' по письму' : '' }} <span class="nums text-ink">{{ Money::rub($reprice->value) }}</span></span>
                    <span class="flex gap-2">
                        @foreach (\App\Offers\Pricing::rebids($reprice->value) as $label => $rebid)
                            <button type="button" class="chip nums" data-action="reprice#pick" data-reprice-price-param="{{ $rebid }}">{{ $label }}</button>
                        @endforeach
                    </span>
                </div>
            @endif
            <div class="fields">
                <x-ui.field name="price" label="Закупочная, ₽" :value="Money::nums((int) old('price', $reprice->to_price))" :id="$id.'-price'" required
                    data-reprice-target="price" data-action="input->reprice#update"/>
                {{-- Цена продажи — всегда (04.11.2026, владелец: «старая цена продажи ниже новой закупочной»). --}}
                <x-ui.field name="asking_price" label="Цена продажи, ₽" :value="$offer->asking_price ? Money::nums($offer->asking_price) : null" :id="$id.'-asking'"
                    data-reprice-target="asking" data-action="input->reprice#update"/>
                {{-- Минимальная — тут же (13.11.2026, владелец: «опубликовать за 2 300 000, ниже 2 250 000 не принимать»):
                     пусто — по доле от цены продажи, как в «Ценах». --}}
                <x-ui.field name="min_bid_price" label="Минимальная, ₽" :value="($min = old('min_bid_price', $offer->min_bid_price)) ? Money::nums(Money::rubles((string) $min)) : null" :id="$id.'-min'"
                    data-reprice-target="min"/>
            </div>
            @error('min_bid_price')<p class="-mt-2 field-error">{{ $message }}</p>@enderror
            <p class="-mt-2 text-sm text-danger" data-reprice-target="askingLoss" hidden></p>
            @if ($bids->isNotEmpty() || $deal)
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="field-label">Закупочная у тех, кто уже подтвердил</span>
                    <span class="flex items-center gap-2 whitespace-nowrap">
                        <span class="text-sm text-ink-muted">Всем</span>
                        <button type="button" class="chip" data-action="reprice#all" data-reprice-choice-param="keep">оставить</button>
                        <button type="button" class="chip" data-action="reprice#all" data-reprice-choice-param="update">обновить</button>
                        <button type="button" class="chip" data-action="reprice#all" data-reprice-choice-param="ask">спросить</button>
                    </span>
                </div>
                <div class="list">
                    @foreach ($bids as $bid)
                        @php
                            $cost = (int) $bid->frozenCost();
                            $asks = \App\Offers\RepriceAsk::shownFor($bid->user, $bid, $offer, $cost, $reprice->to_price) !== null;
                            $chosen = $pick(old('bids.'.$bid->id), $cost, $asks);
                        @endphp
                        <div class="row flex-col !items-stretch gap-2" data-reprice-target="row" data-amount="{{ (int) $bid->amount }}">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <x-ui.person :user="$bid->user" full/>
                                <span class="nums text-sm text-ink-muted">{{ $bid->isGarage() ? 'в гараж' : Money::rub($bid->amount) }}, закупочная {{ Money::nums($cost) }} → <span data-reprice-target="to">{{ Money::nums($reprice->to_price) }}</span></span>
                            </div>
                            <div class="segment">
                                <label><input type="radio" name="bids[{{ $bid->id }}]" value="keep" @checked($chosen === 'keep') data-action="reprice#update">Оставить</label>
                                <label><input type="radio" name="bids[{{ $bid->id }}]" value="update" @checked($chosen === 'update') data-action="reprice#update">Обновить</label>
                                @if ($asks)<label><input type="radio" name="bids[{{ $bid->id }}]" value="ask" @checked($chosen === 'ask') data-action="reprice#update">Спросить</label>@endif
                            </div>
                            <p class="text-sm text-danger" data-reprice-target="loss" hidden></p>
                        </div>
                    @endforeach
                    @if ($deal)
                        <div class="row flex-col !items-stretch gap-2" data-reprice-target="row" data-amount="{{ (int) $deal->salePrice() }}">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span>Сделка</span>@if ($deal->buyer)<x-ui.person :user="$deal->buyer" full/>@endif
                                <span class="nums text-sm text-ink-muted">закупочная {{ Money::nums((int) $deal->cost) }} → <span data-reprice-target="to">{{ Money::nums($reprice->to_price) }}</span></span>
                            </div>
                            {{-- По счёту уже платили — только «Оставить»: вместо других — словом, почему. --}}
                            @php
                                $dealAsks = \App\Offers\RepriceAsk::shownFor($deal->buyer, $deal, $offer, (int) $deal->cost, $reprice->to_price) !== null;
                                $dealChosen = $pick(old('deal'), (int) $deal->cost, $dealAsks);
                            @endphp
                            <div class="segment">
                                <label><input type="radio" name="deal" value="keep" @checked($dealChosen === 'keep' || $dealLocked) data-action="reprice#update">Оставить</label>
                                @if ($dealLocked)
                                    <label class="opacity-40"><input type="radio" disabled>Уже платили</label>
                                @else
                                    <label><input type="radio" name="deal" value="update" @checked($dealChosen === 'update' && ! $dealLocked) data-action="reprice#update">Обновить</label>
                                    @if ($dealAsks)
                                        <label><input type="radio" name="deal" value="ask" @checked($dealChosen === 'ask') data-action="reprice#update">Спросить</label>
                                    @endif
                                @endif
                            </div>
                            <p class="text-sm text-danger" data-reprice-target="loss" hidden></p>
                            {{-- «Обновить» — новая сумма сделки тут же (16.12.2026, Tank 300 Дикальчука: закупочная стала выше суммы сделки, а
                                 вписать новую было негде); пусто — прежняя, если её хватает (`ApplyReprice::choices`). --}}
                            @unless ($dealLocked || $deal->isGarage() || $deal->amount === null)
                                <div class="fields" data-reprice-target="amountBox" hidden>
                                    <x-ui.field name="deal_amount" label="Сумма сделки" :id="$id.'-deal-amount'" digits :placeholder="Money::nums((int) $deal->salePrice())"
                                        :value="old('deal_amount')" data-reprice-target="dealAmount" data-action="input->reprice#update"/>
                                </div>
                                @error('deal_amount')<p class="field-error">{{ $message }}</p>@enderror
                            @endunless
                            {{-- Вознаграждение — тут же (13.11.2026, владелец: в переоценке его «оч не хватает»): то же поле, что в
                                 «Деньгах» сделки (`UpdateDealMoney`), пока по счёту не платили. С 16.11.2026 — ползунком, суммой
                                 или процентом от разницы (`x-deal.reward-split`): разница — цена сделки минус закупочная, при
                                 «Обновить» — новая (`reprice#update`); равное доле менеджера (`users.deal_share`) идёт за ней. --}}
                            @if ($rewardEditable)
                                @php
                                    $rc = old('commission', $deal->commission);
                                    $rc = $rc === null || $rc === '' ? null : Money::rubles((string) $rc);
                                    $rMargin = $deal->amount !== null && $deal->cost !== null ? (int) $deal->salePrice() - (int) $deal->cost : null;
                                    $rShare = $deal->isGarage() ? null : $deal->buyer?->deal_share;
                                @endphp
                                <div class="contents" data-reprice-target="rewardBox" data-amount="{{ (int) $deal->salePrice() }}" data-cost="{{ (int) $deal->cost }}">
                                    <x-deal.reward-split name="commission" :id="$id.'-commission'" :value="$rc" :margin="$rMargin" placeholder="нет"
                                        :follow="$rShare !== null && $rc !== null && $rMargin !== null && $rc === \App\Offers\Deal::shareOf($rMargin, $rShare)"
                                        data-reprice-target="reward" data-action="input->reprice#update"/>
                                </div>
                            @endif
                            {{-- «Спросить» по сделке — пока менеджер думает, машину публикуют для других менеджеров обычным предложением
                                 (`PublishDeal`, 04.11.2026; галка стоит сразу — владелец): тот же срок и «Кому», что в шторке
                                 «Опубликовать для других менеджеров» (12.11.2026). Согласится — публикация снимется сама. --}}
                            @unless ($dealLocked)
                                @php
                                    $showUntil = old('show_until', \App\Offers\Binding::clampClose($offer, \App\Offers\Slots::closeFor(now(), 7))->format('Y-m-d\TH:i'));
                                    $showRules = $offer->deal_audience_rules ? json_encode($offer->deal_audience_rules) : '';
                                    // Вернулись с ошибкой — выбранные волны на месте, как и срок (18.11.2026).
                                    $showRules = old('_reprice') == $reprice->id ? (string) old('audience_rules', $showRules) : $showRules;
                                @endphp
                                <div class="reprice-publish flex flex-col gap-3" data-reprice-target="show" hidden>
                                    {{-- Модератору галка не стоит (10.12.2026, владелец: снять публикацию он не может — это у админа). --}}
                                    <x-ui.check name="show_all" :checked="(bool) auth()->user()?->canManageCrm()">Опубликовать для других, пока думает</x-ui.check>
                                    <div class="reprice-publish-fields flex flex-col gap-4">
                                        <x-audience.field :value="$showRules" :rules="\App\Offers\AudienceRules::forDeal($offer)" inline deal :fresh="! $offer->showsDealAsOpen()">
                                            <x-slot:end><x-offer.close-field :offer="$offer" name="show_until" :id="$id.'-show-until'" :value="$showUntil" label="Конец публикации"/></x-slot:end>
                                        </x-audience.field>
                                        @error('audience_rules')<p class="field-error">{{ $message }}</p>@enderror
                                        @error('show_until')<p class="field-error">{{ $message }}</p>@enderror
                                    </div>
                                </div>
                            @endunless
                        </div>
                    @endif
                </div>
            @endif
            <x-ui.sheet-foot type="submit" data-reprice-target="submit">Применить переоценку</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
