{{-- «Отправить менеджеру» под счётом или договором сделки в «Продаже» CRM (16.11.2026, владелец: «чтобы сотрудники могли проверить
     всё ли верно, перед тем как отправляется»; вид — вариант Б: кнопка во всю ширину прямо под документом, без полосы между ними).
     Что менеджер ещё не видит, говорит сам документ второй строкой. Отправлено — кнопки нет, у документа серым «у менеджера с …».
     Без менеджера у сделки — нечего отправлять. `pill` — маленькой «Отправить» справа в строке документа (18.11.2026, владелец:
     «кнопку „Отправить счёт“ тоже маленькой справа», как «Выставить» у ссылки). --}}
{{-- then — что отправляем с реквизитами покупателя (`invoice:N`, `contract`): не проверены — «Проверить и …» (`x-deal.buyer-check`, 26.11.2026). --}}
@props(['action', 'deal', 'label' => 'Отправить менеджеру', 'pill' => false, 'then' => null])
@php($check = $then && $deal->contract?->needsBuyerCheck())
@if ($deal->viaSupplier() && ! $deal->buyer_id && auth()->user()?->canEditDeals())
    {{-- Сделка через поставщика (30.11.2026): «менеджер» — поставщик, счёт и договор — ему письмом со вложениями (`MailController`
         `deal_docs`), отправка письма отмечает их отправленными. --}}
    @php($url = '/work/mail/new?offer='.$deal->offer->number.'&deal_docs=1')
    @if ($pill)
        <button type="button" class="btn btn-accent btn-xs ml-1" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $url }}">Отправить</button>
    @else
        <div class="send-under"><button type="button" class="btn btn-accent btn-s w-full gap-2" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $url }}"><x-ui.icon name="send" class="size-4"/>Отправить поставщику</button></div>
    @endif
@elseif ($deal->buyer_id && $deal->awaitsSupplier())
    {{-- Поставщик не согласовал — отправлять рано (11.12.2026, `Deal::awaitsSupplier`): кнопки нет, слово «поставщик не согласовал» —
         у самого документа (`Billing\DocWord`, `DealContract::word`). --}}
@elseif ($deal->buyer_id && auth()->user()?->canEditDeals())
    @if (\App\Offers\PriceTalk::settling($deal))
        @if ($pill)<x-deal.price-hold :deal="$deal" pill/>@else<div class="send-under"><x-deal.price-hold :deal="$deal"/></div>@endif
    @elseif ($deal->rewardBlocks())
        @if ($pill)<x-deal.reward-first :deal="$deal" pill/>@else<div class="send-under"><x-deal.reward-first :deal="$deal"/></div>@endif
    @elseif ($check)
        <div class="send-under"><x-deal.buyer-check :deal="$deal" :then="$then" :label="$label" class="w-full"/></div>
    @elseif ($pill)
        <form method="post" action="{{ $action }}" class="contents" {!! \App\Offers\PriceTalk::sendConfirm($deal) !!}>@csrf<button type="submit" class="btn btn-accent btn-xs ml-1">Отправить</button></form>
    @else
    <form method="post" action="{{ $action }}" class="send-under" {!! \App\Offers\PriceTalk::sendConfirm($deal) !!}>
        @csrf
        <button type="submit" class="btn btn-accent btn-s w-full gap-2"><x-ui.icon name="send" class="size-4"/>{{ $label }}</button>
    </form>
    @endif
@endif
