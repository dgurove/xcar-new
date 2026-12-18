{{-- Кнопки письма без машины (`x-mail.case-head`): «Привязать» с формой номера под капсулой и у письма поставщика «Завести». Один кусок
     для капсулы «ТС не привязано» (`x-car.pill`) и для шапки письма ПК (`compact`). Родитель держит `data-controller="unhide"`. --}}
@props(['loose', 'enroll' => false, 'base' => '/work/mail', 'park' => false])
<button type="button" class="btn btn-s btn-quiet case-head-do" data-action="unhide#show" data-unhide-target="trigger">Привязать</button>
@if ($enroll)
    <form method="post" action="{{ $base }}/{{ $loose->id }}/candidate" class="contents" data-turbo-frame="_top">@csrf<button class="btn btn-s btn-accent case-head-do gap-1.5"><x-ui.spark class="size-4"/>Завести</button></form>
@endif
<form method="post" action="{{ $base }}/{{ $loose->id }}/link" class="letter-link-form case-head-link" data-turbo-frame="_top" data-unhide-target="block" hidden>
    @csrf
    @if ($park)
        <div class="min-w-0 flex-1"><x-ui.combobox name="vehicle_id" label="Транспортное средство" url="/reference/cars" :value="$loose->vehicle_id" :text="$loose->vehicle?->titleWithYear()"/></div>
    @else
        <x-ui.field name="number" label="Номер предложения" :value="$loose->offer?->number" span="flex-1"/>
    @endif
    <x-ui.button size="sm">Привязать</x-ui.button>
</form>
