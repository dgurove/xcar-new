{{-- QR-код билетом, как в Wallet (21.12.2026, макет `notes/mockups/park-qr-steps-v3-2026-12-21.html`, правки владельца тем же
     вечером): дата одна — сверху крупно, справа «Изменить» (`edit` — адрес анкеты; у пропуска сделки и погашенного кнопки нет);
     под ней люди без глаголов («Собственник», «Водитель», «Покупатель»); перфорация, QR на белом. Под QR — состояние, только
     когда оно что-то говорит («Ждём подтверждения страховой», «Можно забирать»): у живого пропуска на въезд дата уже сверху.
     Кода под QR нет (владелец: «никто его не перепечатывает»). Выдан или принят — галка и время вместо QR. --}}
@props(['pass', 'qr', 'edit' => null])
@php
    [$status, $tone] = $pass->status();
    $showStatus = ! ($pass->isIntake() && $pass->isLive());
    $when = $pass->planned_at ?? $pass->pickup_on;
    $day = $pass->dayWords();
    $people = $pass->isIntake()
        ? array_values(array_filter([['Собственник', $pass->shortName()], $pass->driver_name ? ['Водитель', \App\Park\Pass::shorten($pass->driver_name)] : null]))
        : [['Покупатель', $pass->shortName()]];
    $icon = ['open' => 'done-circle', 'urgent' => 'wait', 'closed' => 'done-circle', 'danger' => 'cancel'][$tone];
@endphp
<div {{ $attributes->class(['pass-ticket']) }}>
    @if ($day || $edit)
        <div class="pass-when">
            <span class="pass-when-day">{{ $day }}</span>
            @if ($edit && $pass->isLive())<a href="{{ $edit }}" class="btn btn-s btn-quiet shrink-0">Изменить</a>@endif
        </div>
    @endif
    <div class="pass-people">
        @foreach ($people as [$label, $name])<div class="pass-person"><span class="text-ink-muted">{{ $label }}</span><span>{{ $name }}</span></div>@endforeach
    </div>
    <div class="pass-perf"></div>
    @if ($pass->isLive())
        <div @class(['pass-qr qr', 'pass-qr--last' => ! $showStatus])>{!! $qr !!}</div>
    @else
        <div class="pass-done"><span class="pass-done-icon"><x-ui.icon name="done" class="size-8"/></span>{{ \App\Support\Ago::at($pass->used_at ?? $pass->revoked_at, true) }}</div>
    @endif
    @if ($showStatus)<div class="pass-state pass-state--{{ $tone }}"><x-ui.icon :name="$icon" class="size-5"/>{{ $status }}</div>@endif
</div>
