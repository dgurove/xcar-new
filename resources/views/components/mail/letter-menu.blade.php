{{-- «⋯» раскрытого письма — одно меню на все места (17.11.2026, владелец: «одна цепочка, везде одинаково»): справа во
     «Входящих», в окне писем предложения, сделки, ТС, ветки. Нижнего ряда под лентой больше нет — что было там, здесь:
     - «Не прочитано» (входящее); «В архив» — кнопкой плашки (`x-mail.dock`), форма тут же, вне меню (справа во «Входящих» — к
       следующему письму, фрейм detail);
     - «Привязать / Перепривязать» (форма привязки под шапкой письма, `unhide`), «Выбрать / Сменить вендора», «Страница ветки»;
     - по идущей сделке, у письма поставщика (перенесено из прежней кнопки ответа, 28.10–16.11.2026): «Показать менеджеру» (шторка
       `admin.deals.reply-review-sheet`, событием — «⋯» сначала закрывается), «Ответ не нужен» (ответ ждёт разбора или ветка
       ждёт ответа), «Поставщик продал другому» — опасное, последним; пока поставщик не подтвердил оплату.
     dismiss — письмо ждёт ответа в другой ветке того же дела (окно писем ТС). --}}
@props(['message', 'base', 'context' => 'window', 'park' => false, 'dismiss' => false])
@php
    $m = $message;
    $thread = $m->thread;
    $linked = $park ? $thread?->vehicle : $thread?->offer;
    $incoming = ! $m->isOurs() || $m->isForwardedByStaff();
    $pick = $thread ? \App\Mail\VendorPick::of(auth()->user(), $park ? \App\Mail\Scope::Park : \App\Mail\Scope::Offers, $base, $thread, $thread->messages, $thread->candidate) : null;
    $deal = ! $park && auth()->user()?->canEditDeals() && $incoming ? $thread?->offer?->deal : null;
    $deal = $deal?->isActive() ? $deal : null;
    $replied = $deal && $thread->offer->position(\App\Workflow\Track::Sale)?->letterStatus() === 'replied';
    $noReply = ($thread?->needs_reply_at || $replied || $dismiss) && \App\Mail\Threads::canAnswer(auth()->user());
    $declined = $deal && ! $deal->prepaid_at && auth()->user()->canEditDeals();
    $said = $declined ? trim(\Illuminate\Support\Str::limit(preg_replace('/\s+/u', ' ', (string) $m->shownText()), 60, '…')) : '';
    // Объявление поставщика («Предлагаем принять участие в оценке», «поступили на реализацию») менеджеру не предлагается (03.12.2026).
    $disclose = $deal?->buyer_id && $deal->isActive() && auth()->user()?->canEditDeals() && ! \App\Offers\InsurerReplies::announces($m) ? 'disclose-letter-'.$m->id : null;
@endphp
@if ($thread)
{{-- «В архив» — кнопкой плашки письма (`x-mail.dock`, 16.12.2026, владелец: «в архив вынес бы наружу»): форма здесь, плашка её
     отправляет; в «⋯» пункта нет. --}}
<form method="post" action="{{ $base }}/{{ $thread->id }}/archive" data-turbo-frame="{{ $context === 'pane' ? 'detail' : '_top' }}" class="contents" data-mail-act="archive" @if ($thread->archived_at) data-archived @endif>@csrf</form>
<x-ui.more :id="'letter-menu-'.$m->id">
    @if ($incoming)
    <div class="menu-group">
        <form method="post" action="{{ $base }}/messages/{{ $m->id }}/seen" data-turbo-frame="_top" class="contents">@csrf<input type="hidden" name="read" value="0"><button class="menu-item w-full" role="menuitem"><x-ui.icon name="mail" class="size-5"/>Не прочитано</button></form>
    </div>
    @endif
    <div class="menu-group">
        <button type="button" class="menu-item w-full" role="menuitem" data-action="unhide#show"><x-ui.icon name="link" class="size-5"/>{{ $linked ? 'Перепривязать' : ($park ? 'Привязать к ТС' : 'Привязать к предложению') }}</button>
        @if ($pick)<button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send"
            data-emit-event-param="vendor-pick:open" data-emit-url-param="{{ $pick['url'] }}" data-emit-sender-param="{{ $pick['sender'] }}" data-emit-name-param="{{ $pick['name'] }}" data-emit-domain-param="{{ $pick['domain'] }}"><x-ui.icon name="company" class="size-5"/>{{ $thread->vendor ? 'Сменить вендора' : 'Выбрать вендора' }}</button>@endif
        @unless ($park)<a href="{{ $base }}/{{ $thread->id }}" class="menu-item" role="menuitem" data-turbo-frame="_top"><x-ui.icon name="open-in" class="size-5"/>Страница ветки</a>@endunless
    </div>
    @if ($disclose || $noReply || $declined)
        <div class="menu-group">
            @if ($disclose)<button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $disclose }}:open"><x-ui.icon name="show" class="size-5"/>Показать менеджеру</button>@endif
            @if ($noReply)
                {{-- Вопрос решили иначе — разобрано, письмо не в архив (09.10.2026); по сделке — ждём поставщика дальше (28.10.2026). --}}
                <form method="post" action="{{ $base }}/{{ $thread->id }}/answered" data-turbo-frame="_top" class="contents">@csrf<button class="menu-item w-full" role="menuitem"><x-ui.icon name="done-circle" class="size-5"/>Ответ не нужен</button></form>
            @endif
            @if ($declined)
                <form method="post" action="/work/deals/{{ $deal->id }}/declined" data-turbo-frame="_top" class="contents"
                      data-turbo-confirm="Поставщик продал другому?" data-turbo-confirm-text="Сделка закроется с отказом поставщика, предложение уйдёт в архив с пометкой, менеджеру придёт уведомление" data-turbo-confirm-label="Закрыть сделку">
                    @csrf
                    <input type="hidden" name="note" value="Поставщик продал другому{{ $said !== '' ? ': «'.$said.'»' : '' }}">
                    <input type="hidden" name="pickup" value="{{ $deal->offer?->vendor?->pickup_on_arrival ? 'keep' : 'drop' }}">
                    <button class="menu-item w-full text-danger" role="menuitem"><x-ui.icon name="cancel" class="size-5"/>Поставщик продал другому</button>
                </form>
            @endif
        </div>
    @endif
</x-ui.more>
@if ($disclose)
    {{-- «Показать менеджеру» это письмо — окно «Что видит менеджер» из письма (`x-deal.manager-view`, 25.11.2026). --}}
    <x-deal.manager-view :deal="$deal" :id="$disclose" :letter="$m" top/>
@endif
@endif
