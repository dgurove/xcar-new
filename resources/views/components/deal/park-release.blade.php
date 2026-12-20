{{-- Выдача с нашей парковки в CRM (18.10.2026): где машина, кто заберёт (та же шторка, что у менеджера, — админ меняет за
     него) и что с пропуском: ждём, когда можно забирать, пропуск выдан, выдан с парковки. Внутри «Получения» сделки. --}}
@props(['deal', 'vehicle'])
@php
    // Живой пропуск или погашенный парковкой («Покупатель отказался») — новый только выбором в шторке.
    [$pass, $revoked] = $deal->releasePass($vehicle);
    $receiver = $deal->receiver();
    $sheet = 'receiver-crm-'.$deal->id;
    $state = match (true) {
        (bool) $pass?->used_at => ['выдан '.\App\Support\Ago::day($pass->used_at, true), 'text-open'],
        (bool) $pass => ['пропуск выдан'.(($w = $pass->whenLabel('j M')) ? ', приедет '.$w : ''), 'text-open'],
        ! $receiver => ['нужно указать, кто заберёт', 'text-urgent'],
        (bool) $revoked => ['пропуск погашен парковкой'.($revoked->revoke_reason ? ': '.mb_lcfirst($revoked->revoke_reason) : ''), 'text-urgent'],
        $deal->releasable() => ['пропуск ещё не выдан', 'text-ink-muted'],
        default => [$deal->pickupHold() ?? 'когда поставщик согласует', 'text-ink-muted'],
    };
@endphp
<div class="list mt-3">
    @if ($vehicle->yard)<x-pickup.yard :yard="$vehicle->yard"/>@else<div class="row text-ink-muted">{{ $vehicle->state === \App\Park\VehicleState::Stored ? 'На нашей парковке, парковка не указана' : 'Едет на нашу парковку' }}</div>@endif
    @if ($deal->isActive() && ! $pass?->used_at)
        <button type="button" class="row justify-between text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $sheet }}:open">
            <span class="min-w-0"><span class="block">{{ $receiver ? 'Заберёт '.$receiver->labelFor(null) : 'Кто заберёт' }}</span><span class="block text-sm {{ $state[1] }}">{{ $state[0] }}</span></span>
            <x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>
        </button>
    @else
        <div class="row"><span class="min-w-0"><span class="block">{{ $pass?->name ?? $receiver?->name }}</span><span class="block text-sm {{ $state[1] }}">{{ $state[0] }}</span></span></div>
    @endif
</div>
@if ($deal->isActive() && ! $pass?->used_at)
    {{-- Шторка «Кто заберёт» — фоном на странице и в окне машины (`DeferredSheets`, 20.12.2026). --}}
    @if ($held = \App\Offers\DeferredSheets::hold($sheet, 'deal.receiver', ['deal' => $deal->id]))
    <div data-controller="sheet" data-action="{{ $sheet }}:open@window->sheet#open" class="contents">{{ $held }}</div>
    @else
    <x-deal.receiver-sheet :deal="$deal" :receiver="$receiver" :id="$sheet" :action="'/work/deals/'.$deal->id.'/receiver'"/>
    @endif
@endif
