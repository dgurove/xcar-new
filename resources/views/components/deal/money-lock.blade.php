{{-- Почему деньги сделки не правятся (04.12.2026, владелец по 69: «почему я не могу тут ничего нажать? чзх»): заявка менеджера об
     оплате ждёт ответа — она и ответы на неё; по счёту заплатили — та оплата строкой (отмены оплаты в CRM нет, `MoneyController::url` с 04.12 ведёт в это же окно). Открывается нажатием на
     «Продажу» (`money-lock-{id}:open`), `Deal::moneyLock`. --}}
@props(['deal', 'lock'])
@php
    use App\Support\Money;
    [$why, $payment, $invoice] = $lock;
    $who = ($payment->created_by ? \App\Users\User::find($payment->created_by)?->name : null) ?? $deal->buyer?->name ?? 'Менеджер';
@endphp
<div data-controller="sheet" class="contents" data-action="money-lock-{{ $deal->id }}:open@window->sheet#open">
    <x-ui.sheet :id="'money-lock-'.$deal->id" title="Деньги сделки">
        @if ($why === 'claim')
            <p class="mb-3 text-ink-muted">Оплата {{ Money::rub($payment->amount) }} от {{ $who }} ждёт ответа: потом деньги правятся</p>
            <div class="list">
                <x-money.payment :payment="$payment" :slip="'/work/money/invoices/'.$invoice->id.'/payments/'.$payment->id.'/slip'" staff prefix="lock-">
                    <x-slot:acts><x-deal.claim-acts :payment="$payment" prefix="lock-"/></x-slot:acts>
                </x-money.payment>
            </div>
        @else
            @php
                $base = $deal->paidRewardBase();
                // Оплачен только подбор ссылкой — счёт за ТС правится за счёт вознаграждения (16.12.2026, `Deal::paidLinkOnly`).
                $link = $deal->paidLinkOnly();
            @endphp
            <p class="mb-3 text-ink-muted">@if ($link !== null)Подбор уже оплачен {{ Money::rub($link) }}: сумма сделки та же, счёт за ТС меняется за счёт вознаграждения@else{{ "" }}По счёту уже заплатили {{ Money::rub($payment->amount) }}: @if ($base !== null)счёт не меняется, вознаграждение только сверху@else сумма и вознаграждение не правятся@endif{{ "" }}@endif</p>
            <div class="list">
                <x-money.payment :payment="$payment" :slip="'/work/money/invoices/'.$invoice->id.'/payments/'.$payment->id.'/slip'" staff/>
            </div>
            @if ($link !== null)
                {{-- Вознаграждение — что останется: сумма − наличные − подбор − счёт (`paid_link_controller`, сервер считает так же). --}}
                <form method="post" action="/work/deals/{{ $deal->id }}/money" class="mt-4 flex flex-col gap-3"
                    data-controller="paid-link" data-paid-link-base-value="{{ (int) $deal->salePrice() - (int) $deal->contract?->cash_part - $link }}" data-action="input->paid-link#paint">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="keep_paid" value="1">
                    <div class="fields">
                        <x-ui.field name="car_price" label="Счёт за ТС" digits :value="old('car_price', Money::nums((int) $deal->carPrice()))" data-paid-link-target="car"/>
                    </div>
                    <div class="list">
                        <div class="row sale-row"><span class="sale-row-label">Вознаграждение</span><span class="sale-row-value nums" data-paid-link-target="reward">{{ Money::rub((int) $deal->commission) }}</span><x-ui.chevron-space/></div>
                    </div>
                    <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                </form>
            @elseif ($base !== null)
                {{-- Вознаграждение сверху от той же суммы (`Deal::paidRewardBase`): пустое — «не указано». Было в сумме — то же число, сверху
                     от суммы без него: всего и счёт не меняются, пустое поле его не стирает. --}}
                <form method="post" action="/work/deals/{{ $deal->id }}/money" class="mt-4 flex flex-col gap-3">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="sum" value="{{ $base }}">
                    <input type="hidden" name="reward_in_sum" value="0">
                    <input type="hidden" name="loss" value="1">
                    <x-ui.field name="commission" label="Вознаграждение сверху" digits placeholder="не указано" :value="old('commission', $deal->commission ?: null)"/>
                    <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                </form>
            @endif
        @endif
    </x-ui.sheet>
</div>
