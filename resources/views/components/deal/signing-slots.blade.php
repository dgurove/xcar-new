{{-- В какой день покупатель сможет подписать (01.12.2026, владелец: «сначала спрашиваем у менеджера дату, потом страховую — есть ли
     в этот день время, потом говорим менеджеру время»): ближайшие рабочие дни филиала (`Signing::workdays`) строками списка с галкой
     справа (`.row-check`), можно несколько. Одна форма → `SaveSigningWish` (`signing_wish.days`), кнопка неактивна, пока ничего не отмечено (`slots_pick_controller`).
     Отмеченное раньше — отмечено. Прежде (11.11.2026) — сетка «день × час». `back` — куда вернуться.
     С 11.12.2026 (владелец выбрал из макетов вариант А): день недели — светло-серым кружком «ПН» слева, линия между строками — после
     него, как в iOS; `hint` — подпись 13 над списком, `foot` — пояснение 13 под ним; кнопка — размером строк. --}}
@props(['deal', 'action', 'back' => null, 'submit' => 'Отправить', 'hint' => null, 'foot' => null])
@php
    use App\Offers\Signing;
    $picked = Signing::days($deal)?->map(fn ($d) => Signing::dayKey($d))->all() ?? [];
@endphp
<form method="post" action="{{ $action }}" {{ $attributes->class('slot-days') }} data-controller="slots-pick" data-slots-pick-label-value="{{ $submit }}">
    @csrf
    @if ($back)<input type="hidden" name="back" value="{{ $back }}">@endif
    {{-- Список дней строками с галкой справа (01.12.2026, владелец выбрал «список дней», можно несколько). --}}
    <div>
        {{-- Что дней можно несколько — второй строкой бледнее (11.12.2026, владелец; без «выберите» — в xcar без «вы»). --}}
        <p class="signing-days-cap mb-2">{{ $hint ?? 'Время спросим у поставщика' }}<span class="block text-ink-muted">можно выбрать несколько</span></p>
        <div class="list signing-days">
            @foreach (Signing::workdays($deal) as $day)
                <label class="row row-check">
                    <span class="signing-day-dot">{{ mb_strtoupper($day->locale('ru')->isoFormat('dd')) }}</span>
                    <span class="min-w-0 flex-1">{{ $day->isToday() ? 'Сегодня' : ($day->isTomorrow() ? 'Завтра' : $day->locale('ru')->isoFormat('D MMMM')) }}</span>
                    <span class="check"><input type="checkbox" name="slots[]" value="{{ Signing::dayKey($day) }}" @checked(in_array(Signing::dayKey($day), $picked, true)) data-action="slots-pick#update"></span>
                </label>
            @endforeach
        </div>
        @if ($foot)<p class="signing-days-cap mt-2">{{ $foot }}</p>@endif
    </div>
    @error('slots')<p class="field-error">{{ $message }}</p>@enderror
    <x-ui.button type="submit" variant="primary" size="sm" block class="text-base" data-slots-pick-target="submit">{{ $submit }}</x-ui.button>
</form>
