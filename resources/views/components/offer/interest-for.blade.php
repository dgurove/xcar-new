{{-- «Интерес» (13.10.2026, владелец: «как подтверждение за менеджера»): последней строкой группы интереса, как «Отдать ещё»
     у оценок. Шторка «Чей интерес»: вы, менеджер или покупатель (05.12.2026). Встаёт в список с «внёс …»
     (`InterestController::store` → `RegisterInterest`), уведомлений не шлёт. --}}
{{-- Без `offer` — одна шторка на список (галерея CRM, 05.12.2026): машину ей ставит лайк строки (`interest_like_controller`). --}}
{{-- button — серой кнопкой, а не строкой списка (плашка «Без подтверждений», 13.12.2026). --}}
@props(['offer' => null, 'trigger' => true, 'id' => null, 'button' => false])
@php
    $id ??= 'interest-for-'.$offer->number;
    // Общая шторка открылась снова после ошибки — машина та, что была в форме.
    $target = $offer ?? (old('_sheet') === $id && old('interest_for') ? \App\Offers\Offer::find((int) old('interest_for')) : null);
@endphp
<div class="contents" data-controller="sheet{{ $offer ? '' : ' interest-like' }}" @if (! $offer) data-action="interest-like:open@window->interest-like#open" @endif>
    @if ($trigger && $button)<button type="button" {{ $attributes->class('btn btn-s btn-quiet gap-1.5') }} data-action="sheet#open"><x-ui.icon name="like" class="size-4"/>Интерес</button>
    @elseif ($trigger)<button type="button" class="row w-full text-left text-accent-text" data-action="sheet#open"><x-ui.row-icon name="like" tone="accent" size="s"/><span class="min-w-0 flex-1">Интерес</span></button>@endif
    {{-- «Чей интерес» одной строкой (05.12.2026, владелец: «интерес может быть не только за менеджера, но и за покупателя —
         подумай, как удобно и красиво»): «Вы» по умолчанию, в выборе — «Менеджеры» и «Покупатели» с поиском (`People::interested`),
         как «Кому» в «Отдать». Кнопка одна, чей интерес — видно в строке. Ошибка открывает шторку сама (`_sheet`). --}}
    <x-ui.sheet :id="$id" title="Интерес">
        <form method="post" action="{{ $target ? '/offers/'.$target->number.'/interests' : '' }}" class="flex flex-col gap-3">
            @csrf<input type="hidden" name="interest_for" value="{{ $target?->id }}"><input type="hidden" name="_sheet" value="{{ $id }}">
            <div class="fields">
                <x-people.pick name="who" label="Чей интерес" kind="manager" :value="old('who', 'me')" :people="\App\Support\People::interested(auth()->user())" title="Чей интерес" search/>
                <x-ui.field name="comment" label="Комментарий" :value="old('comment')" placeholder="Сказал по телефону" id="{{ $id }}-comment"/>
            </div>
            <x-ui.sheet-foot type="submit" id="{{ $id }}-submit">Отметить интерес</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
