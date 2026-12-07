{{-- «Согласовать с Андреем» (07.12.2026, владелец выбрал вариант А: только поле, без быстрых кнопок; `Offers\TakeApprovals`): модератор
     жмёт «Беру в работу» за менеджера, «Уже согласился» или «Берёт» доп. просьбы — шторка с необязательным «Как подтвердил». Её
     открывает событие `take-approval-{сделка}:open` (`emit`, `ask_consent_controller`) с адресом и полями той формы, что нажали
     (`take_approval_controller#fill`): форма уходит туда же, сервер вместо ответа заводит просьбу. --}}
@props(['deal', 'offer'])
@php
    $id = 'take-approval-'.$deal->id;
    $whom = \App\Offers\TakeApprovals::whom();
@endphp
<div class="contents" data-controller="sheet take-approval" data-action="{{ $id }}:open@window->take-approval#fill {{ $id }}:open@window->sheet#open">
    <x-ui.sheet :id="$id" :title="'Согласовать с '.($whom === 'админа' ? 'админом' : ($whom === 'Андрей' ? 'Андреем' : $whom))">
        <form method="post" action="/offers/{{ $offer->number }}/exit/0" class="flex flex-col gap-4" data-take-approval-target="form" novalidate>
            @csrf
            <span class="contents" data-take-approval-target="hidden"></span>
            <div class="fields">
                <x-route.task-row :avatar="$deal->buyer" static>
                    <span data-take-approval-target="label">«Беру в работу»</span> за {{ $deal->buyer?->name }}
                </x-route.task-row>
                <x-ui.field type="textarea" name="approval_note" :id="$id.'-note'" label="Как подтвердил" placeholder="По телефону в 14:20" rows="1"/>
            </div>
            <x-ui.sheet-foot>Попросить согласовать</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
