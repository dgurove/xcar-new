{{-- Напоминание строкой (`admin.nudges.index`): машина и номер убытка с логотипом, когда, ответили ли; нажатие — страница машины. --}}
@php $offer = $n->offer; @endphp
<a href="{{ $offer?->crmPath() ?? '#' }}" class="row items-start gap-3">
    <span class="min-w-0 flex-1">
        <span class="block truncate">{{ $offer?->title() ?? 'Машина удалена' }}</span>
        <span class="row-sub"><x-vendor.ref :vendor="$n->vendor" :ref="$offer?->car?->claim_ref"/>{{ $n->by ? ', '.$n->by->shortName() : '' }}</span>
    </span>
    <span class="shrink-0 text-right">
        <span class="block nums">{!! \App\Support\Ago::html($n->sent_at, true) !!}</span>
        @if ($n->answered_at)
            <span class="block text-sm text-accent-text">ответили {!! \App\Support\Ago::html($n->answered_at, false, words: false) !!}</span>
        @else
            <span class="block text-sm text-ink-muted">нет ответа</span>
        @endif
    </span>
</a>
