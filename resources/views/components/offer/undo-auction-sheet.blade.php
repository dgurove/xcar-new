{{-- «Отменить аукцион…» (07.12.2026, владелец по ТОНАРу 736723/2026: передали на аукцион по ошибке, а это сделка Романа) — «✏️ Сделка»
     админа CRM у идущей сделки аукциона (`UndoAuctionTransfer::allows`), событием undo-auction-{номер}:open. Покупателя и денег нет —
     «Отменить аукцион»: снова к подтверждениям. Есть — чья это сделка: подтверждения строками (строка и есть действие, как у «Отказа
     от сделки»), «Другому менеджеру» — кто и за сколько; вознаграждение — что покупатель отдаёт менеджеру наличными, пусто — сумма
     сделки минус пришедшее нам. Письмо поставщику — строкой, само не уходит. --}}
@props(['offer'])
@php
    use App\Offers\Actions\UndoAuctionTransfer;
    use App\Offers\BidState;
    use App\Support\Money;
    $n = $offer->number;
    $deal = $offer->deal;
    $stage = $offer->stage();
    $mode = UndoAuctionTransfer::mode($deal);
    $bids = $offer->bids->where('state', BidState::Active)->reject(fn ($b) => $b->isGarage() || ! $b->amount)
        ->sortBy([['amount', 'desc'], ['created_at', 'asc']])->values();
    $credited = (int) round($deal->credited());
    $reward = $bids->count() === 1 ? UndoAuctionTransfer::reward($deal, $bids->first()->amount) : null;
    $buyer = $deal->contract?->buyer;
    $letter = '/work/mail/new?offer='.$n.'&template='.\App\Mail\Template::notToAuction()->id;
    $effects = $mode === 'back'
        ? [['undo', 'Сделка аукциона отменится, ТС снова в черновиках'.($bids->isNotEmpty() ? ', подтверждения ждут выбора' : '')]]
        : array_values(array_filter([
            $credited > 0 ? ['wallet', 'Пришло '.Money::rub($credited).': счёт за ТС перевыставится на сумму сделки без вознаграждения'] : null,
            $buyer ? ['user', 'Покупатель '.$buyer->name.' перейдёт к менеджеру сделки'] : null,
            $deal->contract?->shown_at ? ['file', 'Договор снова «Отправить менеджеру»'] : null,
        ]));
@endphp
<div class="contents" data-controller="sheet" data-action="undo-auction-{{ $n }}:open@window->sheet#open">
    <x-ui.sheet :id="'undo-auction-'.$n" title="Отменить аукцион" tall>
        <p class="-mt-2 mb-3 text-sm text-ink-muted">Аукцион с <span class="nums">{{ $deal->created_at->format('d.m') }}</span>@if ($stage), шаг «{{ $stage->name }}»@endif</p>
        <form method="post" action="/offers/{{ $n }}/auction/undo" class="flex flex-col gap-4">
            <button type="submit" disabled hidden aria-hidden="true" tabindex="-1"></button>
            @csrf
            @error('auction')<x-ui.flash tone="danger">{{ $message }}</x-ui.flash>@enderror
            @if ($mode === 'manager')
                <div class="fields">
                    <x-ui.field name="commission" :id="'undo-auction-'.$n.'-commission'" label="Вознаграждение" :value="$reward" digits
                        placeholder="Сумма минус пришедшее" :sheet="'undo-auction-'.$n"/>
                </div>
            @endif
            @if ($effects)
                <div class="flex flex-col gap-1">
                    <div class="text-sm text-ink-muted">Что изменится</div>
                    <ul class="hand-effects">
                        @foreach ($effects as [$icon, $line])
                            <li><x-ui.icon :name="$icon" class="size-4 shrink-0"/>{{ $line }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if ($mode === 'back')
                <button type="submit" class="btn btn-accent btn-block"
                    data-turbo-confirm="{{ \App\Offers\Warnings::TITLE }}" data-turbo-confirm-text="Сделка аукциона отменится, ТС вернётся к подтверждениям"
                    data-turbo-confirm-label="Да, отменить аукцион" data-turbo-confirm-cancel="{{ \App\Offers\Warnings::cancel() }}" data-turbo-confirm-danger>Отменить аукцион</button>
            @else
                <div class="flex flex-col gap-1">
                    <div class="text-sm text-ink-muted">Чья сделка</div>
                    @if ($bids->isNotEmpty())
                        <div class="list">
                            @foreach ($bids as $bid)
                                <div class="bid-line bid-row--ok">
                                    <button type="submit" name="bid" value="{{ $bid->id }}" class="bid-line-main"
                                        data-turbo-confirm="{{ \App\Offers\Warnings::TITLE }}" data-turbo-confirm-text="Сделка станет сделкой: {{ $bid->user->shortName() }}, {{ Money::rub($bid->amount) }}"
                                        data-turbo-confirm-label="Да, отменить аукцион" data-turbo-confirm-cancel="{{ \App\Offers\Warnings::cancel() }}">
                                        <x-ui.avatar :user="$bid->user" :size="36"/>
                                        <span class="min-w-0 flex-1">
                                            <span class="bid-line-name">{{ $bid->user->shortName() }}</span>
                                            <span class="bid-line-row">
                                                <span class="bid-amount nums font-semibold">{{ Money::rub($bid->amount) }}</span>
                                                <span class="bid-line-when nums">{!! \App\Support\Ago::html($bid->created_at, true, words: false) !!}</span>
                                            </span>
                                        </span>
                                        <x-ui.icon name="chevron-right" class="size-4 shrink-0 text-ink-muted"/>
                                    </button>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div class="flex flex-col gap-1">
                    <div class="text-sm text-ink-muted">Другому менеджеру</div>
                    <div class="fields">
                        <x-people.pick name="manager_id" label="Кому" kind="manager" :people="\App\Support\People::managers()" title="Кому" placeholder="Выбрать менеджера" search/>
                        <x-ui.field name="amount" :id="'undo-auction-'.$n.'-amount'" label="Сумма сделки" placeholder="0" :sheet="'undo-auction-'.$n"/>
                    </div>
                    @error('manager_id')<p class="text-sm text-danger">{{ $message }}</p>@enderror
                    @error('amount')<p class="text-sm text-danger">{{ $message }}</p>@enderror
                    <button type="submit" name="bid" value="other" class="btn btn-quiet btn-block mt-2"
                        data-turbo-confirm="{{ \App\Offers\Warnings::TITLE }}" data-turbo-confirm-text="Сделка станет сделкой выбранного менеджера"
                        data-turbo-confirm-label="Да, отменить аукцион" data-turbo-confirm-cancel="{{ \App\Offers\Warnings::cancel() }}">Отдать</button>
                </div>
            @endif
            <div class="list">
                <div class="bid-line">
                    <button type="button" class="bid-line-main" data-controller="emit" data-action="emit#send sheet#close" data-emit-event-param="letters:open" data-emit-url-param="{{ $letter }}">
                        <x-ui.row-icon name="mail"/>
                        <span class="min-w-0 flex-1">Написать поставщику: не передавать на аукцион…</span>
                        <x-ui.icon name="chevron-right" class="size-4 shrink-0 text-ink-muted"/>
                    </button>
                </div>
            </div>
        </form>
    </x-ui.sheet>
</div>
