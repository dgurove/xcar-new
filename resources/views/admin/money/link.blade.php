{{-- Карточка ссылки на оплату — строка «По ссылкам» (09.10.2026, владелец: «должно чувствоваться как приложение»), как
     запрос на оплату в банке:
     — сумма крупно по центру, под ней что со ссылкой словом и кто платит (ТС — строкой ниже, один раз);
     — круглые кнопки с подписью: «Отправить» (лайм; без системного листа на ПК лайм у «Скопировать»), «Скопировать»
       (текст «ФИО, ТС, сумма» и адрес, `PayLink::message`), «QR-код»; у оплаченной — «Вернуть», если есть что;
     — строки: ТС (у ручной — шторка с полем «ТС» и подсказкой машин, `x-billing.car-field`), сделка или гараж и что с
       зачётом, счёт, чек;
     — история лентой: создал, что делал плательщик, оплачено или отменена;
     — «Отменить ссылку» красной строкой внизу. В «···» — только «Другая сумма». --}}
@php
    use App\Support\Money; use App\Http\Admin\MoneyLinks as L; use App\Billing\Acquiring\PayLinkState; use App\Billing\Acquiring\PayMethod; use App\Billing\InvoiceState;
    $i = $invoice;
    $id = $link->id;
    $live = $link->isOpen();
    $manual = $link->origin() === 'manual';
    $offer = $i->carOffer();
    $car = $i->carLine();
    [$state, $tone] = L::state($link);
    $paidAttempt = $link->state === PayLinkState::Paid ? $link->attempts->firstWhere('payment_id', $link->payment_id) : null;
    if ($paidAttempt?->method) { $state = 'оплачено '.mb_strtolower(PayMethod::label($paidAttempt->method)).' '.\App\Support\Ago::day($link->paid_at); }
    // Ссылку отменили, а счёт оплачен мимо неё (переводом, наличными): в шапке — что с деньгами, а не «отменена» (22.11.2026: оплаченную
    // переводом ссылку читали как несостоявшуюся).
    if ($link->state === PayLinkState::Canceled && $link->invoice->state === InvoiceState::Paid) {
        $way = \App\Http\Admin\MoneyRows::paidWays(collect([$link->invoice->loadMissing('payments')]), collect());
        [$state, $tone] = [implode(' ', array_filter(['оплачено', $way, $link->invoice->paid_at ? \App\Support\Ago::day($link->invoice->paid_at) : null])), ''];
    }
    $deal = $i->deal ?? $i->creditDeal;
    $dealUrl = $deal?->offer ? '/offers/'.$deal->offer->number.($deal->isGarage() ? '#garage' : '') : null;
    $by = L::creator($link);
    // Возврат эквайринга и машина ручной ссылки — админу (`canManageCrm`, `isAdmin`); модератору «Оплаты» открыты с 22.11.2026.
    $admin = (bool) auth()->user()?->canManageCrm();
    $refund = $admin ? $link->attempts->first(fn ($a) => $a->succeeded() && $a->refundable() > 0) : null;
    $editCar = $manual && $i->state !== InvoiceState::Void && $admin;
    $other = $live && $i->state === InvoiceState::Issued;
    // Засчитано в сделку и сверх неё (09.10.2026, владелец: сверх — «просто доплата», не красным).
    $applied = $i->creditDeal ? app(\App\Offers\Actions\ApplyDealCredits::class)->applied($i) : 0;
    $creditWord = match (true) {
        ! $i->creditDeal => null,
        $i->paid <= 0 => 'засчитаем, когда оплатят',
        \App\Offers\DealCredit::room($i->creditDeal) === null && $applied <= 0 => 'засчитаем, когда выставим счёт',
        $applied >= $i->paid - 0.005 => 'в зачёт '.Money::rub($applied),
        $applied > 0 => 'в зачёт '.Money::rub($applied).', сверх '.Money::rub($i->paid - $applied),
        default => 'сверх сделки '.Money::rub($i->paid),
    };
    $open = fn (string $name) => 'data-controller="emit" data-action="emit#send" data-emit-event-param="link-'.$id.'-'.$name.':open"';
    // Время без часов (оплату отметили датой) — только день, а не «00:00».
    $at = fn ($t) => $t->format('H:i:s') === '00:00:00' ? \App\Support\Ago::day($t) : \App\Support\Ago::stamp($t, true);
    // История: создал, попытки плательщика, оплачено или отменена — по времени.
    $history = collect([['created' => $link->created_at, 'text' => match (true) { (bool) $by => 'Создал '.$by->shortName(), $link->origin() === 'deal' => 'Создана сделкой', $link->origin() === 'garage' => 'Создана гаражом', default => 'Создана вручную' }, 'tone' => null]]);
    foreach ($link->attempts as $a) {
        [$what, $aTone] = match (true) {
            $a->succeeded() => ['Оплатили', 'open'],
            $a->isPending() => ['Открыли оплату', 'urgent'],
            $a->cancel_reason === 'expired_on_confirmation' => ['Открыли и не оплатили', 'urgent'],
            default => ['Не прошла: '.($a->cancelLabel() ?? 'отклонено'), 'danger'],
        };
        $history->push(['created' => $a->created_at, 'text' => $what.($a->method ? ', '.mb_strtolower(PayMethod::label($a->method)) : ''), 'tone' => $aTone]);
    }
    if ($link->state === PayLinkState::Paid && ! $paidAttempt) { $history->push(['created' => $link->paid_at, 'text' => 'Оплачено', 'tone' => 'open']); }
    if ($link->state === PayLinkState::Canceled && $link->canceled_at) { $history->push(['created' => $link->canceled_at, 'text' => 'Отменена', 'tone' => null]); }
    if ($link->error_at) { $history->push(['created' => $link->error_at, 'text' => 'Оплата не открылась', 'tone' => 'danger']); }
    $history = $history->sortBy('created')->values();
@endphp
<x-ui.detail>
    <x-ui.row-card :title="$link->title()" :head="false" :photo="false" :action="false">
        @if ($other)
            <x-slot:tools>
                <x-ui.more :id="'link-more-'.$id" bar>
                    <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="link-{{ $id }}-amount:open"><x-ui.icon name="edit" class="size-5"/>Другая сумма</button>
                </x-ui.more>
            </x-slot:tools>
        @endif

        <div class="money-hero">
            <div class="money-hero-sum nums">{{ Money::nums($link->amount, fmod($link->amount, 1) ? 2 : 0) }}<small> ₽</small></div>
            <div class="money-hero-state {{ $tone ?: 'text-ink-muted' }}">{{ $state }}</div>
            <div class="money-hero-who">{{ $link->title() }}</div>
        </div>

        @if ($live)
            <x-ui.share-link :url="$link->url()" title="Оплата по ссылке" :text="$link->message()">
                <button type="button" class="act" {!! $open('qr') !!}><span class="btn btn-quiet btn-round"><x-ui.icon name="qr"/></span>QR-код</button>
            </x-ui.share-link>
        @elseif ($refund)
            <div class="acts acts-hero">
                <form method="post" action="/work/money/acquiring/{{ $refund->id }}/refund" class="contents" data-turbo-confirm="Вернуть {{ Money::exact($refund->refundable()) }} плательщику? Оплата по счёту отменится">
                    @csrf<button class="act"><span class="btn btn-danger btn-round"><x-ui.icon name="undo"/></span>Вернуть</button>
                </form>
            </div>
        @endif

        <div class="list mt-6">
            @if ($editCar)
                <button type="button" class="row w-full text-left" {!! $open('car') !!}>
                    <span class="shrink-0 text-ink-muted">ТС</span>
                    <span @class(['min-w-0 flex-1 truncate text-right', 'text-accent-text' => ! $car])>{{ $car ?? 'Указать' }}</span>
                    <x-ui.chevron/>
                </button>
            @elseif ($car)
                <a @if ($offer) {!! \App\Support\DealSheet::crmLink($offer->crmPath()) !!} @endif class="row">
                    <span class="shrink-0 text-ink-muted">ТС</span>
                    <span class="min-w-0 flex-1 truncate text-right nums">{{ $car }}</span>
                    @if ($offer)<x-ui.chevron/>@endif
                </a>
            @endif
            {{-- Чья ручная ссылка без сделки (22.11.2026): «Назначить» — менеджер и, по желанию, ТС его сделки. --}}
            @if ($editCar && ! $i->creditDeal && auth()->user()?->isAdmin())
                <x-money.assign-sheet :invoice="$i" row/>
            @endif
            @if ($manual && $i->creditDeal)
                <a @if ($dealUrl) {!! \App\Support\DealSheet::crmLink($dealUrl) !!} @endif class="row">
                    <span class="shrink-0 text-ink-muted">Сделка</span>
                    <span class="min-w-0 flex-1 text-right">
                        <span class="block truncate">{{ $i->creditDeal->buyer?->shortName() ?? 'есть' }}</span>
                        @if ($creditWord)<span class="block text-sm text-ink-muted">{{ $creditWord }}</span>@endif
                    </span>
                    @if ($dealUrl)<x-ui.chevron/>@endif
                </a>
            @elseif (! $manual)
                <a @if ($dealUrl) {!! \App\Support\DealSheet::crmLink($dealUrl) !!} @elseif ($offer) {!! \App\Support\DealSheet::crmLink($offer->crmPath()) !!} @endif class="row">
                    <span class="shrink-0 text-ink-muted">{{ $link->origin() === 'deal' ? 'Сделка' : 'Гараж' }}</span>
                    <span class="min-w-0 flex-1 truncate text-right nums">{{ $i->manager()?->shortName() ?? ($offer ? '№ '.$offer->number : '') }}</span>
                    <x-ui.chevron/>
                </a>
            @endif
            {{-- Комиссия без счёта (18.11.2026) — строки «Счёт» нет: машина и сделка — строкой выше. --}}
            @if ($i->isDocument())
            <a {!! \App\Support\DealSheet::crmLink($i->crmHref()) !!} class="row">
                <span class="shrink-0 text-ink-muted">Счёт</span>
                <span class="min-w-0 flex-1 truncate text-right nums">{{ $i->label() }}@if ($i->issued_at) от {{ \App\Support\Ago::html($i->issued_at, words: false) }}@endif</span>
                <x-ui.chevron/>
            </a>
            @endif
            {{-- Почта для чека (05.11.2026): обычно её вписывает плательщик на странице оплаты; знаем заранее — можно вписать
                 тут, пока ссылка жива. Не обязательна: нет — «при оплате». --}}
            @if ($live)
                <button type="button" class="row w-full text-left" {!! $open('email') !!}>
                    <span class="shrink-0 text-ink-muted">Почта для чека</span>
                    <span @class(['min-w-0 flex-1 truncate text-right', 'text-ink-muted' => ! $link->payer_email])>{{ $link->payer_email ?: 'при оплате' }}</span>
                    <x-ui.chevron/>
                </button>
            @elseif ($link->payer_email)
                <div class="row"><span class="shrink-0 text-ink-muted">Чек</span><span class="min-w-0 flex-1 truncate text-right"><x-ui.email :value="$link->payer_email"/></span></div>
            @endif
        </div>

        <div class="list-cap mt-5">История</div>
        <div class="timeline">
            @foreach ($history as $h)
                <div @class(['timeline-item', 'timeline-'.$h['tone'] => $h['tone']])><span>{{ $h['text'] }}</span><span class="nums">{{ $at($h['created']) }}</span></div>
            @endforeach
        </div>

        @if ($live)
            <form method="post" action="/work/money/links/{{ $id }}" class="list mt-5" data-turbo-confirm="Отменить ссылку? Оплатить по ней будет нельзя">
                @csrf @method('delete')
                <button class="row row-danger">Отменить ссылку</button>
            </form>
        @endif

        @if ($live)
            <div data-controller="sheet" data-action="link-{{ $id }}-qr:open@window->sheet#open" class="contents">
                <x-ui.sheet :id="'link-qr-'.$id" title="QR-код">
                    <x-billing.pay-qr :link="$link" size="w-56"/>
                </x-ui.sheet>
            </div>
        @endif
        @if ($live)
            <div data-controller="sheet" data-action="link-{{ $id }}-email:open@window->sheet#open" class="contents">
                <x-ui.sheet :id="'link-email-'.$id" title="Почта для чека">
                    <form method="post" action="/work/money/links/{{ $id }}/email" class="flex flex-col gap-3">
                        @csrf @method('put')
                        <div class="fields"><x-ui.field name="email" :id="'link-email-field-'.$id" label="Почта" type="email" :value="old('email', $link->payer_email)" placeholder="name@mail.ru"/></div>
                        <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            </div>
        @endif
        @if ($other)
            <div data-controller="sheet" data-action="link-{{ $id }}-amount:open@window->sheet#open" class="contents">
                <x-ui.sheet :id="'link-amount-'.$id" title="Другая сумма">
                    {{-- Ручная перевыставляется новым счётом (`ReissueServiceInvoice`) — открывается уже новая ссылка. --}}
                    <form method="post" action="/work/money/invoices/{{ $i->id }}/links" class="flex flex-col gap-4" @if ($manual) data-turbo-frame="_top" @endif>
                        @csrf
                        <label class="flex items-baseline justify-center gap-2">
                            <x-billing.amount :value="Money::nums($link->amount, fmod($link->amount, 1) ? 2 : 0)"/>
                            <span class="text-2xl text-ink-muted">₽</span>
                        </label>
                        @error('amount')<div class="text-center text-sm text-danger">{{ $message }}</div>@enderror
                        <x-ui.sheet-foot>Новая ссылка на эту сумму</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            </div>
        @endif
        @if ($editCar)
            {{-- Машина и есть сделка (владелец 09.10.2026): поле «ТС» с подсказкой машин системы (`x-billing.car-field`), у ТС со
                 сделкой оплата идёт в её зачёт — исход на кнопке и строкой под полем (`DealCredit::outcome`). Поле ставит
                 палец (без autofocus): программный фокус iOS сдвигал лист. --}}
            <div data-controller="sheet" data-action="link-{{ $id }}-car:open@window->sheet#open" class="contents">
                <x-ui.sheet :id="'link-car-'.$id" title="ТС" class="sheet-steady">
                    <form method="post" action="/work/money/links/{{ $id }}/car" class="flex flex-1 flex-col gap-3">
                        @csrf @method('put')
                        <x-billing.car-field group :offer-id="$i->offer_id" :text="$i->offer ? trim($i->offer->title().' '.$i->offer->year) : $i->car_title" :preview="'/work/money/links/'.$id.'/attach'">
                            <p class="px-1 text-sm text-accent-text" data-car-field-target="note" hidden></p>
                            @if ($car)<div class="list"><button class="row row-danger" name="clear" value="1">Отвязать</button></div>@endif
                            <x-ui.sheet-foot foot="mt-auto" data-car-field-target="submit">Сохранить</x-ui.sheet-foot>
                        </x-billing.car-field>
                    </form>
                </x-ui.sheet>
            </div>
        @endif
    </x-ui.row-card>
    {{-- Действие в карточке меняет список «По ссылкам» (новая сумма, отмена, ТС): страница перечитывается морфом. --}}
    @if (session('toast'))<turbo-stream action="reload"></turbo-stream>@endif
</x-ui.detail>
