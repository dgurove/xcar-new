{{-- «На аукцион…» (24.12.2026, Алина по 805607/2026) — меню идущей сделки менеджера, админ и модератор
     (`TransferToAuction::allows`), событием to-auction-{номер}:open. Что изменится — строками, менеджеру в чат — полем (пусто — не
     пишем); мешают деньги — словами вместо кнопки. Письмо поставщику открывается следом окном письма, само не уходит. --}}
@props(['offer'])
@php
    use App\Offers\Actions\RefuseDeal;
    use App\Offers\Actions\TransferToAuction;
    use App\Support\Money;
    $n = $offer->number;
    $deal = $offer->deal;
    $blocked = TransferToAuction::blocked($offer);
    $effects = [
        ['cancel', 'Сделка отменится: '.$deal->buyer?->shortName().($deal->amount ? ', '.Money::rub((int) $deal->amount) : ''), false],
        ...RefuseDeal::effects($deal, auction: true),
        ['auction', 'Сделка аукциона на '.Money::rub((int) $offer->floor_price).' без вознаграждения, покупателя указать заново', false],
    ];
@endphp
<div class="contents" data-controller="sheet" data-action="to-auction-{{ $n }}:open@window->sheet#open">
    <x-ui.sheet :id="'to-auction-'.$n" title="Передать на аукцион">
        <form method="post" action="/offers/{{ $n }}/auction/transfer" class="flex flex-col gap-4">
            @csrf
            @error('auction')<x-ui.flash tone="danger">{{ $message }}</x-ui.flash>@enderror
            @if ($blocked)
                <x-ui.flash tone="danger">{{ $blocked }}</x-ui.flash>
            @else
                <div class="fields">
                    <x-ui.field name="say" :id="'to-auction-'.$n.'-say'" label="Сообщение менеджеру" :value="TransferToAuction::SAY" placeholder="Не писать менеджеру" :sheet="'to-auction-'.$n"/>
                </div>
                <div class="flex flex-col gap-1">
                    <div class="text-sm text-ink-muted">Что изменится</div>
                    <ul class="hand-effects">
                        @foreach ($effects as [$icon, $line, $red])
                            <li @class(['text-danger' => $red])><x-ui.icon :name="$icon" class="size-4 shrink-0"/>{{ $line }}</li>
                        @endforeach
                    </ul>
                </div>
                <button type="submit" class="btn btn-accent btn-block">Передать на аукцион</button>
            @endif
        </form>
    </x-ui.sheet>
</div>
