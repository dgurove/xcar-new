{{-- «···» документа: «Отменить отправку» — только у отправленного, по которому не платили (05.11.2026, владелец: «нужна,
     только если отправлен», красная кнопка внизу — «расположение неудачное»). Отмена — `VoidInvoice`: номер освобождается,
     документ снова живой; при более позднем отправленном по тем же ТС не даёт.
     «Убрать машину из документа…» (17.12.2026, СОГАЗ Москва: «убрать временно из списка за ноябрь мерс CLA») — у живого и у
     отправленного без оплат, хранения: шторка с ТС документа, «Убрать» — `ClosingHolds` (вернуть — плашкой «Убрана из документа»). --}}
@php
    $i = $invoice;
    $d = $doc ?? null;
    $manage = auth()->user()->canManagePark();
    $voidable = $i && $i->state === \App\Billing\InvoiceState::Issued && (float) $i->paid === 0.0;
    $holdable = $manage && $d?->group && ! str_starts_with($d->group, 'tow:') && ($d->live() || $voidable) && ($composition['cars'] ?? collect())->isNotEmpty();
    $menuId = 'doc-menu-'.($i?->id ?? $d?->key);
@endphp
@if ($manage && ($voidable || $holdable))
    {{-- В полосе окна — значком полосы, в карточке — пилюлей; меню — шторкой действий (`x-ui.more`, 12.11.2026). --}}
    <x-ui.more :id="$menuId" :bar="! isset($button)">
        @if ($holdable)
            <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="hold-{{ $d->key }}:open"><x-ui.icon name="remove" class="size-5"/>Убрать машину из документа</button>
        @endif
        @if ($voidable)
            <form method="post" action="/money/invoices/{{ $i->id }}/void" data-turbo-confirm="Отменить отправку {{ $i->label() }}? Документ снова станет неотправленным, номер освободится">
                @csrf<button class="menu-item text-danger" role="menuitem"><x-ui.icon name="cancel" class="size-5"/>Отменить отправку</button>
            </form>
        @endif
    </x-ui.more>
@endif
@if ($holdable)
    <div data-controller="sheet" data-action="hold-{{ $d->key }}:open@window->sheet#open" class="contents">
        <x-ui.sheet :id="'hold-'.$d->key" title="Убрать машину из документа" tall>
            <p class="text-sm text-ink-muted">Сутки машины за этот месяц останутся невыставленными, вернуть её можно плашкой над документом@if ($voidable). Отправленный документ уйдёт исправленным@endif</p>
            <div class="list mt-3">
                @foreach ($composition['cars'] as $car)
                    {{-- Строка и есть действие (кнопки справа в строке не ставим), с вопросом перед уходом. --}}
                    <form method="POST" action="/money/closing/{{ $d->key }}/hold" class="contents"
                        data-turbo-confirm="Убрать {{ $car['vehicle']->titleWithYear() }} из документа?" data-turbo-confirm-label="Убрать">
                        @csrf
                        <input type="hidden" name="vehicle" value="{{ $car['vehicle']->id }}">
                        <button type="submit" class="row w-full text-left">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate">{{ $car['vehicle']->titleWithYear() }}</span>
                                <span class="row-sub nums">@if ($car['vehicle']->vin){{ $car['vehicle']->vin }}, @endif{{ $car['days'] }} {{ \App\Support\Plural::of($car['days'], ['сутки', 'суток', 'суток']) }}, {{ \App\Support\Money::rub($car['amount']) }}</span>
                            </span>
                        </button>
                    </form>
                @endforeach
            </div>
        </x-ui.sheet>
    </div>
@endif
