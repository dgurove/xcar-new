{{-- Формы дат приёма и выдачи для `x-park.date-edit`: вне формы текущего шага дела, поле привязано атрибутом `form`. --}}
@props(['vehicle'])
@if ($vehicle->accepted_at && auth()->user()?->parkDates())
    {{-- Своя форма у каждой даты на странице (`key`: полоска срока `at`, лента шагов `tl`, шапка `head`): с общей формой
         уходили обе даты приёма, и последняя, нетронутая, перебивала исправленную (30.11.2026, SGZA0004753123D). --}}
    @foreach (['accepted_at', 'released_at'] as $field)
        @foreach (['at', 'tl', 'head'] as $key)
            <form method="post" action="/cars/{{ $vehicle->id }}/dates" id="dates-{{ $vehicle->id }}-{{ $field }}-{{ $key }}" hidden>@csrf</form>
        @endforeach
    @endforeach
@endif
