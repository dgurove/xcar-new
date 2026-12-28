{{-- Отдают другому: прежняя сделка отменится, а его подтверждение — «В резерв» (сразу) или «Отклонить» (28.12.2026, Андрей по Camry:
     «в резерв должно встать, а лучше писать: отклонить или в резерв»), `Give` `keepPrevious`. Спрашивать не о чем (гаражная, «Себе»,
     `Give::keepsPrevious`) — одна строка. Отдают из «Отказ от сделки…» — сегмент прячет `refuse_controller`: отказавшегося в резерв не
     ставим. --}}
@props(['offer'])
@php
    $deal = $offer->deal;
    $keeps = $deal && \App\Offers\Actions\Give::keepsPrevious($deal);
    $sum = $keeps ? $deal->bid->amount : null;
@endphp
@if ($deal)
    <div class="flex flex-col gap-2">
        <p class="text-sm text-ink-muted">{{ $deal->buyer ? 'Сделка отменится: '.$deal->buyer->shortName() : 'Прежняя сделка отменится' }}{{ $sum !== null ? ', '.\App\Support\Money::rub($sum) : '' }}</p>
        @if ($keeps)
            <div data-give-previous @if (filled(old('refuse.why'))) hidden @endif>
                <x-ui.segment name="previous" :options="['reserve' => 'В резерв', 'decline' => 'Отклонить']" :value="old('previous', 'reserve')"/>
            </div>
        @endif
    </div>
@endif
