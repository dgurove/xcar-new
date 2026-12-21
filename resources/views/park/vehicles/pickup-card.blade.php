{{-- «Ссылка на анкету» (вендор с анкетами и QR): покупателя — пока ТС стоит, собственника — пока её ждут (`kind`, 21.12.2026).
     Ссылка — нажатие копирует, под ней состояние одним тегом (анкета заполнена, подтверждена — по пропуску; иначе отправлена
     ли страховой). «Отправить страховой» — письмо `pickup-link` / `dropoff-link` в переписку ТС; «Отключить и выдать новую» —
     пропуск гаснет, прежняя ссылка перестаёт открываться. --}}
@php
    $intake = ($kind ?? 'release') === 'intake';
    $link = $intake ? $vehicle->dropoffLink() : $vehicle->pickupLink();
    $sentAt = $vehicle->events->where('type', $intake ? \App\Park\EventType::DropoffLinkSent : \App\Park\EventType::PickupLinkSent)->max('created_at');
    [$state, $tone] = match (true) {
        (bool) $pass => $pass->status(),
        (bool) $sentAt => ['отправлена '.\App\Support\Ago::day($sentAt), 'plain'],
        default => ['не отправлена', 'urgent'],
    };
    $base = '/cars/'.$vehicle->id.'/pickup-link';
    $kindField = $intake ? '<input type="hidden" name="kind" value="intake">' : '';
@endphp
<x-ui.card :title="$intake ? 'Анкета собственника' : 'Анкета покупателя'">
    <div class="list">
        @if ($link)
            <button type="button" class="row w-full justify-between text-left" data-controller="copy" data-copy-text-value="{{ $link }}" data-copy-done-value="Ссылка в буфере" data-action="copy#copy:prevent">
                <span class="min-w-0"><span class="block truncate">{{ preg_replace('~^https?://~', '', $link) }}</span><x-ui.state :tone="$tone" class="mt-0.5 block">{{ $state }}</x-ui.state></span>
                <x-ui.icon name="copy" class="size-5 shrink-0 text-ink-dim"/>
            </button>
        @elseif ($canManage)
            <form method="post" action="{{ $base }}/create">@csrf{!! $kindField !!}<button type="submit" class="row w-full justify-between text-left"><span>Создать ссылку</span><x-ui.icon name="add" class="size-5 shrink-0 text-ink-dim"/></button></form>
        @endif
        {{-- Отправить страховой — и приёмщику (27.10.2026); создать и отключить ссылку — управляющему. --}}
        @if ($handles ?? $canManage)
            <form method="post" action="{{ $base }}" data-turbo-confirm="Отправить страховой ссылку для {{ $intake ? 'собственника' : 'покупателя' }}?">@csrf{!! $kindField !!}<button type="submit" class="row w-full justify-between text-left"><span>{{ $sentAt ? 'Отправить страховой ещё раз' : 'Отправить страховой' }}</span><x-ui.icon name="send" class="size-5 shrink-0 text-ink-dim"/></button></form>
            @if ($link && $canManage)
                <form method="post" action="{{ $base }}/renew" data-turbo-confirm="Отключить эту ссылку? По ней анкета больше не откроется{{ $pass?->isLive() ? ', пропуск '.$pass->bringer().' погаснет' : '' }}">@csrf{!! $kindField !!}<button type="submit" class="row w-full justify-between text-left text-danger"><span>Отключить и выдать новую</span><x-ui.icon name="retry" class="size-5 shrink-0"/></button></form>
            @endif
        @endif
    </div>
</x-ui.card>
