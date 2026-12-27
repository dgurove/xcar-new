{{-- «Приложить документ об оплате» — одна на все места (27.12.2026: было шесть копий со своими словами): менеджер к счёту и на шаге
     оплаты, сотрудник за него (`staff`). Вид — `x-ui.attach`, выбор и отправка одним документом — `x-ui.photo-pdf`. `more` — документ уже
     есть. Остальное (`fields`, `button`, слоты `with` и `trigger`) уходит в `x-ui.photo-pdf`. --}}
@props(['id', 'url', 'deal' => null, 'more' => false, 'staff' => false, 'label' => null, 'what' => 'Документ об оплате', 'inputId' => null])
<x-ui.photo-pdf :id="$id" :url="$url" :input-id="$inputId" title="Документ об оплате" :name="trim($what.' '.($deal?->offer?->title() ?? ''))"
    :label="$label ?? ($more ? 'Приложить ещё' : ($staff ? 'Приложить' : 'Приложить документ об оплате')).($staff ? ' за менеджера' : '')" {{ $attributes }}>
    @isset($with)
        <x-slot:with>{{ $with }}</x-slot:with>
    @endisset
    @isset($trigger)
        <x-slot:trigger>{{ $trigger }}</x-slot:trigger>
    @endisset
</x-ui.photo-pdf>
