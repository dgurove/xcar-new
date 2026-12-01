{{-- В какой день покупатель сможет подписать (01.12.2026, владелец: «сначала спрашиваем у менеджера дату, потом страховую — есть ли
     в этот день время, потом говорим менеджеру время»): ближайшие рабочие дни филиала (`Signing::workdays`) чипами-галками, можно
     несколько. Одна форма → `SaveSigningWish` (`signing_wish.days`), на кнопке — сколько отмечено (`slots_pick_controller`).
     Отмеченное раньше — отмечено. Прежде (11.11.2026) — сетка «день × час». `back` — куда вернуться. --}}
@props(['deal', 'action', 'back' => null, 'submit' => 'Отправить'])
@php
    use App\Offers\Signing;
    $picked = Signing::days($deal)?->map(fn ($d) => Signing::dayKey($d))->all() ?? [];
@endphp
<form method="post" action="{{ $action }}" {{ $attributes->class('slot-days') }} data-controller="slots-pick" data-slots-pick-label-value="{{ $submit }}">
    @csrf
    @if ($back)<input type="hidden" name="back" value="{{ $back }}">@endif
    <div class="flex flex-wrap gap-2">
        @foreach (Signing::workdays($deal) as $day)
            <label class="time-chip">
                <input type="checkbox" name="slots[]" value="{{ Signing::dayKey($day) }}" @checked(in_array(Signing::dayKey($day), $picked, true)) data-action="slots-pick#update">
                <span class="time-chip-face nums">{{ $day->isToday() ? 'сегодня' : $day->locale('ru')->isoFormat('dd') }} {{ $day->format('d.m') }}</span>
            </label>
        @endforeach
    </div>
    @error('slots')<p class="field-error">{{ $message }}</p>@enderror
    <x-ui.button type="submit" variant="primary" block data-slots-pick-target="submit">{{ $submit }}</x-ui.button>
</form>
