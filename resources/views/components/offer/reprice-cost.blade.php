{{-- Закупочная менеджера после переоценки — поменять в любой момент (07.12.2026, владелец по 653253/2026: «надо, чтобы выбор был и
     чтобы можно было его в любой момент изменить»; `Offers\Actions\SwitchRepriceCost`): строкой «Продажи» сделки CRM, нажатие — шторка
     «Как было 594 762 ₽» / «По переоценке 433 200 ₽», выбор уходит сразу (вид `x-deal.fee-seller`). Пока по счёту не платили. --}}
@props(['deal'])
@php
    use App\Offers\Actions\SwitchRepriceCost;
    use App\Support\Money;
    $found = auth()->user()?->canEditDeals() ? SwitchRepriceCost::for($deal) : null;
@endphp
@if ($found)
    @php
        [$reprice, $was, $to] = $found;
        $current = SwitchRepriceCost::current($deal, $to);
        $id = 'reprice-cost-'.$deal->id;
        $word = $current === SwitchRepriceCost::UPDATE ? 'по переоценке' : 'как было';
    @endphp
    @if ($deal->moneyEditable())
        <div class="contents" data-controller="sheet">
            <x-deal.sale-row label="После переоценки" :value="$word" data-action="sheet#open"/>
            <x-ui.sheet :id="$id" title="Закупочная менеджера">
                <form method="post" action="/work/deals/{{ $deal->id }}/reprice-cost" data-controller="autosubmit">
                    @csrf
                    <div class="list">
                        @foreach ([SwitchRepriceCost::KEEP => ['Как было', $was], SwitchRepriceCost::UPDATE => ['По переоценке', $to]] as $key => [$label, $sum])
                            <label class="row row-check">
                                <span class="min-w-0 flex-1">{{ $label }}<span class="row-sub nums">{{ Money::rub($sum) }}</span></span>
                                <span class="check"><input type="radio" name="choice" value="{{ $key }}" @checked($key === $current) data-action="change->autosubmit#submit"></span>
                            </label>
                        @endforeach
                    </div>
                    @error('reprice')<p class="field-error mt-2">{{ $message }}</p>@enderror
                </form>
            </x-ui.sheet>
        </div>
    @else
        <div class="row sale-row"><span class="sale-row-label">После переоценки</span><span class="sale-row-value">{{ $word }}</span><x-ui.chevron-space/></div>
    @endif
@endif
