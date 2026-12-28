{{-- «Задача сотруднику» (13.12.2026 «Поручить»; 28.12.2026, владелец: «не понимаю, что такое поручить»; `CreateTask`): что сделать, подробности, кому (один человек), срок (по умолчанию
     сегодня к 19:00, после 17:00 — завтра к 12:00). Из окна машины — по этой машине (`offer`). --}}
@php
    $staff ??= \App\Users\User::whereIn('id', \App\Tasks\Owners::staffIds())->with(\App\Users\User::withAvatar())->orderBy('name')->get();
    $due = \App\Tasks\Due::manual()->setTimezone('Europe/Moscow')->format('Y-m-d\TH:i');
@endphp
<x-ui.sheet :id="$id" title="Задача сотруднику">
    <form data-ready method="post" action="/tasks" class="flex flex-col gap-4" data-turbo-frame="_top">
        @csrf
        @if ($offer)<input type="hidden" name="offer" value="{{ $offer->number }}">@endif
        @if ($offer)<p class="text-sm text-ink-muted">{{ $offer->titleWithYear() }}, {{ $offer->claim_ref ?: $offer->number }}</p>@endif
        <div class="fields">
            <x-ui.field name="title" label="Что сделать" :sheet="$id" required/>
            <x-ui.field name="note" label="Подробности" type="textarea" :sheet="$id"/>
            <x-ui.field name="due_at" label="Срок" type="datetime-local" default-time="19:00" :value="old('due_at', $due)" :sheet="$id"/>
        </div>
        <div>
            <div class="list-head">Кому</div>
            <x-task.people :staff="$staff" :value="old('users', [])"/>
        </div>
        <x-ui.sheet-foot>Поставить задачу</x-ui.sheet-foot>
    </form>
</x-ui.sheet>
