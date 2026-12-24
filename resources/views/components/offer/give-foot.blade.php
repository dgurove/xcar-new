{{-- Подвал шторки «Принять» / «Отдать» / «В гараж» (18.11.2026, владелец: «должен явно указывать — отправить письмо или не
     отправлять, пока явно не нажмёт, дальше нельзя»): маршрут после принятия попросит письмо вендору (`Offer::dealAsksLetter`)
     — две кнопки, выбор уходит полем `letter` (`GiveController::done`): «и написать письмо» — редактор над той же машиной,
     «без письма» — шаг закрыт как «сообщили сами» (поставщик уже знает). Письма не будет — одна кнопка, как раньше. --}}
{{-- `off` — НДС поставщика ещё не выбран (07.12.2026, `x-offer.money-form` `is-vat-wait`): кнопки неактивны, главная говорит, чего
     не хватает; `commission#vat` включает. --}}
@props(['offer', 'label', 'letter' => true, 'off' => false])
@if ($letter && $offer->dealAsksLetter())
    <div class="sheet-foot flex flex-col gap-2">
        <x-ui.button block type="submit" variant="primary" name="letter" value="write" :disabled="$off"><span class="vat-off">Нужен НДС поставщика</span><span class="vat-on"><span class="inline-flex items-center gap-2"><x-ui.icon name="send" class="size-4"/>{{ $label }} и написать письмо</span></span></x-ui.button>
        <x-ui.button block type="submit" variant="quiet" name="letter" value="skip" :disabled="$off">{{ $label }} без письма</x-ui.button>
    </div>
@else
    <x-ui.sheet-foot type="submit" variant="primary" :disabled="$off"><span class="vat-off">Нужен НДС поставщика</span><span class="vat-on">{{ $label }}</span></x-ui.sheet-foot>
@endif
