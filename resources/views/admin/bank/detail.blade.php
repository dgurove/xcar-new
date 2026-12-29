{{-- Карточка поступления: плательщик, сумма, дата, ИНН и назначение целиком. Не привязано — счета на выбор (сначала
     совпавшие по ИНН и сумме) и «Не наше»; «не наше» можно вернуть; привязанное ведёт в свой счёт. --}}
@php use App\Support\Money; $href = '/settings/bank/statement/'.$tx->id; @endphp
<x-ui.detail>
    <x-ui.row-card :title="$tx->counterparty ?: 'Плательщик не указан'" :photo="false">
        <x-slot:marks>
            {{-- Коды (ИНН, номер платёжки) чипами; сумма и день — фразой ниже, состояние — у названия. --}}
            @if ($tx->counterparty_inn)<span class="tag nums gap-1">ИНН<x-ui.copy-code :value="$tx->counterparty_inn"/></span>@endif
            @if ($tx->doc_number)<span class="tag nums">п/п {{ $tx->doc_number }}</span>@endif
        </x-slot:marks>
        <x-slot:status><x-ui.state :tone="$tx->tone()">{{ mb_strtolower($tx->stateLabel()) }}</x-ui.state></x-slot:status>
        <x-slot:line><span class="nums font-semibold">{{ Money::exact($tx->amount) }}</span><span class="nums text-ink-muted">{{ $tx->booked_at->format('d.m.Y') }}</span></x-slot:line>
        <x-slot:actions>
            {{-- Списание и прошлое — не про счета: «Не наше» и «Вернуть» только у живых поступлений. --}}
            @if (! $tx->isIncoming() || $tx->state === \App\Billing\Bank\Transaction::HISTORY)
            @elseif ($tx->invoice)
                <a href="{{ \App\Http\Admin\MoneyController::url($tx->invoice) }}" class="btn btn-s btn-quiet">Счёт {{ $tx->invoice->label() }}, {{ $tx->invoice->party->name }}</a>
            @elseif ($tx->state === \App\Billing\Bank\Transaction::IGNORED && $tx->note === \App\Billing\Bank\Transaction::REFUNDED)
            @elseif ($tx->state === \App\Billing\Bank\Transaction::IGNORED)
                <form method="post" action="{{ $href }}/ignore" class="contents">@csrf<button class="btn btn-s btn-quiet">Вернуть в непривязанные</button></form>
            @else
                <form method="post" action="{{ $href }}/ignore" class="contents" data-turbo-confirm="Это не оплата по счёту?">@csrf<button class="btn btn-s btn-quiet">Не наше</button></form>
            @endif
        </x-slot:actions>
        @if ($tx->purpose)<div class="mt-4 text-sm">{{ $tx->purpose }}</div>@endif
        {{-- Сделка платежа (14.11.2026, `CarMatch`): по ней «Продано» / «Оплачено» сделки. Не узналась или узналась не та — руками:
             поиском по марке, модели и номеру убытка (23.11.2026, владелец: «номер не понимаю»), пусто — отвязать (руками
             отвязанное само больше не привяжется). --}}
        <form method="post" action="{{ $href }}/car" class="mt-4 flex items-end gap-2">
            @csrf
            <div class="min-w-0 flex-1"><x-ui.combobox name="deal" :id="'tx-deal-'.$tx->id" label="Сделка" url="/reference/deals" text-name="car" placeholder="Марка, модель или номер убытка"
                :value="$tx->deal?->id" :text="$tx->deal ? \App\Http\Admin\BankController::dealLabel($tx->deal) : null"/></div>
            <button class="btn btn-s btn-quiet">{{ $tx->deal ? 'Перепривязать' : 'Привязать' }}</button>
        </form>
        @if ($tx->deal?->offer)
            <p class="mt-2 text-sm text-ink-muted"><a href="/offers/{{ $tx->deal->offer->number }}" class="underline decoration-dotted underline-offset-4" data-turbo-frame="_top">Открыть сделку</a></p>
        @endif
        @if (\App\Billing\Bank\Actions\MatchTransaction::isPayout($tx) && $tx->note)
            <div class="list mt-4">
                <x-money.line :icon="$payouts->isEmpty() ? 'wait' : 'done'" :title="$tx->note" :tone="$payouts->isEmpty() ? 'urgent' : 'open'"/>
                @foreach ($payouts as $a)
                    <x-money.line :icon="\App\Billing\Acquiring\PayMethod::icon($a->method)" :title="'Счёт '.$a->link->invoice->label().', '.$a->link->invoice->party->name"
                        :sub="\App\Support\Ago::day($a->created_at, true).', комиссия '.Money::exact($a->fee() ?? 0)" :amount="$a->amount" :href="\App\Http\Admin\MoneyController::url($a->link->invoice)" data-turbo-frame="_top"/>
                @endforeach
            </div>
        @endif
        @if ($suggestions->isNotEmpty())
            <form method="post" action="{{ $href }}/match" class="mt-4 flex flex-col gap-3">
                @csrf
                <div class="list">
                    @foreach ($suggestions as $i)
                        <label class="row row-check !py-2">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate">Счёт {{ $i->label() }}, {{ $i->party->name }}</span>
                                <span class="row-sub nums">к оплате {{ Money::rub($i->remaining()) }}, от {{ \App\Support\Ago::html($i->issued_at, words: false) }}{{ $i->deal?->offer ? ', '.$i->deal->offer->titleWithYear() : ($i->vehicle ? ', '.$i->vehicle->titleWithYear() : '') }}</span>
                            </span>
                            <span class="check"><input type="radio" name="invoice" value="{{ $i->id }}" required></span>
                        </label>
                    @endforeach
                </div>
                <x-ui.button size="sm">Привязать</x-ui.button>
            </form>
        @elseif ($tx->state === \App\Billing\Bank\Transaction::UNMATCHED)
            <div class="mt-4 text-sm text-ink-muted">Открытых счетов на такую сумму нет</div>
        @endif
    </x-ui.row-card>
    {{-- Привязали или «не наше» — строка уходит из «Не привязаны»: страница перечитывается морфом. --}}
    @if (session('toast'))<turbo-stream action="reload"></turbo-stream>@endif
</x-ui.detail>
