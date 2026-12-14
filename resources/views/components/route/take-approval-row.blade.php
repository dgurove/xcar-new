{{-- Шаг ждёт согласования «Беру в работу» за менеджера (07.12.2026, владелец выбрал вариант А; `Offers\TakeApprovals`): строкой — у кого
     спрашиваем, второй строкой — кто просит и что, его комментарий. Админу — «Согласовать» и «Не согласовать», остальным — «Отозвать». --}}
@props(['approval', 'offer'])
@php
    $pinged = \App\Offers\TakeApprovals::pinged();
    $one = $pinged->count() === 1 ? $pinged->first() : null;
    $base = '/offers/'.$offer->number.'/take-approval/'.$approval->id;
@endphp
<x-route.task-row :avatar="$one" icon="person" static>
    {{ $one?->name ?? 'Админы' }}
    <x-slot:sub>{{ $approval->phrase() }}{{ $approval->note ? ', '.$approval->note : '' }}</x-slot:sub>
</x-route.task-row>
<div class="step-acts mt-3">
    @if (auth()->user()?->isAdmin())
        <form method="post" action="{{ $base }}/approve">@csrf<x-ui.button size="sm" class="w-full">Согласовать</x-ui.button></form>
        <form method="post" action="{{ $base }}/decline">@csrf<x-ui.button size="sm" variant="secondary" class="w-full">Не согласовать</x-ui.button></form>
    @elseif (auth()->user()?->canEditDeals())
        <form method="post" action="{{ $base }}/withdraw">@csrf<x-ui.button size="sm" variant="secondary" class="w-full">Отозвать</x-ui.button></form>
    @endif
</div>
