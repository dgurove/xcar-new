{{-- Счёт или договор сделки в шаге оплаты хода сделки (16.11.2026, владелец: «в ходе сделки тоже кнопки „Отправить договор“ и
     „Отправить счёт“, но только в этапе оплаты — а то сотрудники могут не заметить, что они не отправлены, и удивляться, почему
     не платят»). Не отправлен — рыжая строка дела «Менеджер не видит …», нажатие — шторка: документ (проверить PDF) и «Отправить
     менеджеру» (`x-deal.send-row`, тот же маршрут, что в «Продаже»). С 07.12.2026 — кнопкой «Отправить счёт 650 000 ₽» / «Отправить
     договор», а не строкой «Менеджер не видит …» (владелец по 819056). Отправлен — строкой файла, кто видит и с какого времени.
     `invoice` — счёт сделки; без него — договор. Счёт со ссылкой — «Ссылка на оплату подбора N ₽»; счёта за подбор нет (18.11.2026,
     владелец: «только либо по ссылке либо наличкой») — в шторке «К оплате» и сумма; запрошенный счёт — строкой-документом. --}}
{{-- main — договор и есть дело шага (`Workflow\Now`): его кнопки лаймовые, иначе серые (сначала счёт). calm — счёт не дело шага: кнопка
     серая, лаймовая в шаге одна. --}}
@props(['deal', 'invoice' => null, 'label' => null, 'main' => false, 'calm' => false])
@php
    if ($invoice) {
        $sent = $invoice->isShownToManager();
        $at = $invoice->shown_at ?? $invoice->paid_at;
        $linked = \App\Billing\PayOffer::linked($invoice);
        $name = mb_lcfirst(\App\Billing\PayOffer::name($invoice));
        $media = $invoice->hasPdf();
        $href = $media ? '/work/money/invoices/'.$invoice->id.'/pdf'.$invoice->pdfStamp() : \App\Http\Admin\MoneyController::url($invoice);
        $action = '/work/deals/'.$deal->id.'/invoices/'.$invoice->id.'/show';
        $sub = \App\Support\Money::rub(\App\Billing\PayOffer::amount($invoice));
        $sheet = 'send-invoice-'.$invoice->id;
    } else {
        $contract = \App\Offers\DealContract::for($deal);
        $doc = new \App\Offers\DkpDocument($contract);
        $sent = $contract->shown_at !== null;
        $at = $contract->shown_at;
        $name = 'договор'.($contract->code ? ' № '.$contract->code : '');
        $href = '/work/deals/'.$deal->id.'/dkp.pdf';
        $action = '/work/deals/'.$deal->id.'/contract/show';
        $sub = null;
        $sheet = 'send-contract-'.$deal->id;
    }
@endphp
@php
    // Отправленная комиссия (18.11.2026, владелец: «скопировать ссылку нигде нельзя, нажать, что наличными оплачено»): живая ссылка —
    // строкой со «Скопировать» / «Отправить», под ней «Оплатили наличными…» — шторка оплаты с наличными.
    $openLink = $invoice && $sent && $invoice->state === \App\Billing\InvoiceState::Issued ? $invoice->openLink() : null;
    $cash = $invoice && $sent && ! $invoice->isDocument() && $invoice->state === \App\Billing\InvoiceState::Issued && $invoice->remaining() > 0 && auth()->user()?->canEditDeals();
@endphp
@if ($sent && ($openLink || $cash))
    <div class="list">
        @if ($openLink)
            @php [$linkState] = \App\Http\Admin\MoneyLinks::short($openLink); @endphp
            <x-ui.share-link variant="row" :url="$openLink->url()" :title="$openLink->title()" :text="$openLink->message()" label="Ссылка на оплату" :sub="$linkState.', '.\App\Support\Money::rub($openLink->amount)" done="Ссылка на оплату в буфере"/>
        @endif
        @if ($cash)
            <div class="contents" data-controller="sheet">
                {{-- Одной строкой, нажимается слово справа (04.12.2026, владелец: «строка ваще супер сломанная», «Отметить логичнее справа»;
                     была `x-deal.sale-row`: в шаге её подпись уходит своей строкой мельче, а наведение красило прямоугольник). --}}
                <div class="flex min-h-9 items-center justify-between gap-3">
                    <span class="min-w-0 text-ink-muted">Оплатили наличными?</span>
                    <button type="button" class="shrink-0 text-accent-text" data-action="sheet#open">Отметить</button>
                </div>
                <x-ui.sheet :id="'cash-'.$invoice->id" :title="$invoice->isDocument() ? 'Оплата по счёту '.$invoice->label() : 'Оплата подбора'">
                    <x-billing.pay-form :invoice="$invoice" :action="'/work/money/invoices/'.$invoice->id.'/payments'" :source="$invoice->isDocument() ? null : 'cash'" sheet/>
                </x-ui.sheet>
            </div>
        @endif
    </div>
@elseif ($sent && (! $invoice || ($invoice->isDocument() && $media)))
    {{-- Отправленный счёт или договор — самим файлом (05.12.2026, владелец: «не галку отображать, а сам файл нормально»), под именем
         кто видит и с какого времени, как счёт поставщика выше. --}}
    <x-ui.file :name="($invoice ? \App\Billing\PayOffer::invoiceName($invoice) : \Illuminate\Support\Str::ucfirst($name)).'.pdf'" :href="$href" mime="application/pdf">
        <x-slot:under><span class="paper-access is-open"><span class="flex items-center gap-1"><x-ui.icon name="show" class="size-3.5 shrink-0"/>видит {{ $deal->buyer?->name ?? 'менеджер' }}@if ($at), {!! \App\Support\Ago::html($at, true, words: false) !!}@endif</span></span></x-slot:under>
    </x-ui.file>
@elseif ($sent)
    {{-- Счёт без PDF — номером («№ 20261205-04 у менеджера»): за что он, уже сказано заголовком секции (`PayOffer::heading`). --}}
    @php
        $what = $invoice && $invoice->isDocument() ? $invoice->label() : $name;
        $when = $at ? \App\Support\Ago::html($at, true, words: false)->toHtml() : '';
        // `label` — за что счёт строкой, «№ … у менеджера» и время — второй; без него — как было.
        $sentSub = $label ? e($what).' у менеджера'.($when !== '' ? ' '.$when : '') : $when;
    @endphp
    <x-route.task-row icon="done" static>
        {{ $label ?? (($invoice && $invoice->isDocument() ? $what : \Illuminate\Support\Str::ucfirst($name)).' у менеджера') }}
        @if ($sentSub !== '')
            <x-slot:sub>{!! $sentSub !!}</x-slot:sub>
        @endif
    </x-route.task-row>
@elseif ($deal->awaitsSupplier())
    {{-- Поставщик не согласовал — отправлять рано (11.12.2026, `Deal::awaitsSupplier`): словом вместо кнопки. --}}
    <p class="text-sm text-ink-muted">Поставщик не согласовал</p>
@elseif (! $invoice)
    {{-- Договор — самим файлом с «Заполнить…» и «Отправить как есть» (22.12.2026, владелец: «вниз листать неудобно»; до того кнопка шага
         была якорем к строке договора в «Продаже»); та строка его тогда не повторяет (`lead`). --}}
    <div class="list step-check-bare"><x-deal.contract-doc :deal="$deal" note="не отправлен" note-tone="need" lead :calm="! $main"/></div>
@else
    <div class="contents" data-controller="sheet">
        {{-- `label` — за что счёт (пункт шага без подписи над строкой, 05.12.2026, вид В3): им строка, «не видит» — второй строкой. --}}
        {{-- Кнопкой действия с суммой, а не рыжей строкой «Менеджер не видит счёт» (07.12.2026, владелец по 819056); за что счёт — заголовок
             пункта (`label`). Нажатие — та же шторка: PDF и «Отправить менеджеру». --}}
        <div class="claim-acts"><button type="button" class="btn btn-s {{ $calm ? 'btn-quiet' : 'btn-accent' }} w-full" data-action="sheet#open" aria-controls="{{ $sheet }}">{{ \App\Billing\PayOffer::sendLabel($invoice) }}{{ $sub ? ' '.$sub : '' }}</button></div>
        <x-ui.sheet :id="$sheet" :title="$invoice ? \App\Billing\PayOffer::name($invoice) : 'Договор'">
            <div class="list">
                @if ($invoice && $linked)
                    <div class="row justify-between gap-3">
                        <span class="min-w-0">К оплате</span>
                        <span class="nums whitespace-nowrap">{{ $sub }}</span>
                    </div>
                    @if ($invoice->isDocument())
                    <x-deal.doc-row :href="$href" :title="\App\Billing\PayOffer::invoiceName($invoice)" :date="\App\Support\Ago::day($invoice->issued_at)" name="schet.pdf" :download="$media">
                        <span>или оплатить по счёту</span>
                    </x-deal.doc-row>
                    @endif
                @elseif ($invoice && ! $invoice->isDocument())
                    <div class="row justify-between gap-3">
                        <span class="min-w-0">К оплате</span>
                        <span class="nums whitespace-nowrap">{{ $sub }}</span>
                    </div>
                @elseif ($invoice)
                    <x-deal.doc-row :href="$href" :title="\App\Billing\PayOffer::invoiceName($invoice)" :date="\App\Support\Ago::day($invoice->issued_at)" name="schet.pdf" :download="$media">
                        <span>{{ $invoice->party?->title() }}</span><span class="nums whitespace-nowrap">{{ \App\Support\Money::rub($invoice->total) }}</span>
                    </x-deal.doc-row>
                @endif
                @if ($invoice && ! $invoice->isDocument())
                    <div class="send-under"><x-deal.issue-button :deal="$deal" :invoice="$invoice" block/></div>
                @else
                    <x-deal.send-row :deal="$deal" :action="$action" :label="$invoice ? \App\Billing\PayOffer::sendLabel($invoice) : 'Отправить менеджеру'" :then="$invoice ? (\App\Offers\Actions\CheckBuyer::onInvoice($deal, $invoice) ? 'invoice:'.$invoice->id : null) : 'contract'"/>
                @endif
            </div>
        </x-ui.sheet>
    </div>
@endif
