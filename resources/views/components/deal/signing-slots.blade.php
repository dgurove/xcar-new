{{-- В какой день покупатель сможет подписать (01.12.2026, владелец: «сначала спрашиваем у менеджера дату, потом страховую — есть ли
     в этот день время, потом говорим менеджеру время»): ближайшие рабочие дни филиала (`Signing::workdays`) строками списка с галкой
     справа (`.row-check`), можно несколько. Одна форма → `SaveSigningWish` (`signing_wish.days`), кнопка неактивна, пока ничего не отмечено (`slots_pick_controller`).
     Отмеченное раньше — отмечено. Прежде (11.11.2026) — сетка «день × час». `back` — куда вернуться. --}}
@props(['deal', 'action', 'back' => null, 'submit' => 'Отправить', 'hint' => null])
@php
    use App\Offers\Signing;
    $picked = Signing::days($deal)?->map(fn ($d) => Signing::dayKey($d))->all() ?? [];
@endphp
<form method="post" action="{{ $action }}" {{ $attributes->class('slot-days') }} data-controller="slots-pick" data-slots-pick-label-value="{{ $submit }}">
    @csrf
    @if ($back)<input type="hidden" name="back" value="{{ $back }}">@endif
    {{-- Список дней строками с галкой справа (01.12.2026, владелец выбрал «список дней», можно несколько). --}}
    <div>
        <p class="mb-1.5 text-sm text-ink-muted">{{ $hint ?? 'Время спросим у поставщика' }}</p>
        <div class="list signing-days">
            @foreach (Signing::workdays($deal) as $day)
                <label class="row row-check">
                    <span class="min-w-0 flex-1">{{ $day->isToday() ? 'Сегодня' : ($day->isTomorrow() ? 'Завтра' : mb_convert_case($day->locale('ru')->isoFormat('dddd'), MB_CASE_TITLE)) }}, {{ $day->locale('ru')->isoFormat('D MMMM') }}</span>
                    <span class="check"><input type="checkbox" name="slots[]" value="{{ Signing::dayKey($day) }}" @checked(in_array(Signing::dayKey($day), $picked, true)) data-action="slots-pick#update"></span>
                </label>
            @endforeach
        </div>
    </div>
    @error('slots')<p class="field-error">{{ $message }}</p>@enderror
    <x-ui.button type="submit" variant="primary" block data-slots-pick-target="submit">{{ $submit }}</x-ui.button>
</form>
