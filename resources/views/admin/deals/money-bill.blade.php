{{-- Строки одного нашего счёта в «Продаже» (`x-deal.money`, кусок `admin.deals.money-bill`): документ (без суммы — она в шапке блока, `withSum` — у прочих
     счетов, у которых шапки нет), «Отправить менеджеру», ссылка на оплату, «Деньги пришли?» и заявки менеджера с ответами.
     Комиссия ПРАЙМ без документа (18.11.2026, «счёт на комиссию мы больше не формируем») — только ссылка и отметки; «оплачено» —
     словом шапки (`Billing\PayWord`), строкой не повторяется. --}}
{{-- `joint` (25.11.2026) — группа «Счёт и подбор» строки и кнопки рисует сама (`x-deal.money`): отсюда — только заявки менеджера. --}}
@php use App\Support\Money; use App\Billing\InvoiceState; $joint ??= false; @endphp
@if ($joint)
@elseif (! $i->isDocument())
    {{-- Ссылка на оплату подбора — строкой, как документ (18.11.2026, владелец выбрал вариант В): серый значок ссылки (не кружком —
         «кажется, что это кнопка»), под названием состояние, справа «Выставить» пилюлей; выставлена — «Скопировать» / «Отправить». --}}
    @if ($i->state !== InvoiceState::Paid)
        @if (! $i->isShownToManager())
            <div class="row">
                <x-ui.row-icon name="link" tile/>
                <span class="min-w-0 flex-1"><span class="block">Ссылка на оплату</span><span class="row-sub">{{ $deal->awaitsSupplier() ? 'поставщик не согласовал' : 'не выставлена' }}@if ($i->paid > 0), на <span class="nums">{{ Money::rub($i->remaining()) }}</span>@endif</span></span>
                <x-deal.issue-button :deal="$deal" :invoice="$i" reward/>
            </div>
        @elseif ($link && $link->isOpen())
            {{-- Ссылка уже у менеджера — вместо «Отправить» лаймовая «🔔 Напомнить» (11.12.2026, владелец). --}}
            @php $nudge = \App\Billing\Actions\NudgeInvoice::allows($i); @endphp
            <x-ui.share-link variant="row" :url="$link->url()" title="Оплата по ссылке" :text="$link->message()" done="Ссылка на оплату в буфере" label="Ссылка на оплату" :sub="$linkState" :share="false">
                @if ($nudge)
                    <x-slot:action><x-deal.nudge-sheet :deal="$deal" :invoice="$i" icon="notifications" pill/></x-slot:action>
                @endif
            </x-ui.share-link>
        @endif
        {{-- «Оплатили наличными…» под ссылкой — выставлена она или нет (22.11.2026, владелец: «где нажать, что уже наличными оплатил»;
             пункт «⋯» не находили; 11.12.2026 — тем же словом, что везде): шторка — дата и сумма, остаток платят по ссылке
             (`KeepPayLink` ставит её на остаток). «Напомнить» — в строке ссылки. --}}
        @if ($paidBy->contains('id', $i->id))
            <div class="send-under send-pair">
                <button type="button" class="btn btn-quiet btn-s" data-controller="emit" data-action="emit#send" data-emit-event-param="paid-{{ $i->id }}:open">Оплатили наличными…</button>
            </div>
        @endif
    @endif
@else
    {{-- Счёт — файлом, как документ (15.11.2026, владелец: «счёт должен быть не страницей, а кнопкой „Скачать PDF“»). --}}
    <x-deal.doc-row :href="$pdf ?? \App\Http\Admin\MoneyController::url($i)" :title="\App\Billing\PayOffer::invoiceName($i)" :date="\App\Support\Ago::day($i->issued_at)" name="schet.pdf" :download="(bool) $pdf">
        @if ($withSum && (! $payerRow || $i->party_id !== $payerId))<span>{{ $i->party?->title() }}</span>@endif
        @if ($withSum)<span class="nums whitespace-nowrap">{{ $i->isPartial() && $i->remaining() > 0 ? 'осталось '.Money::rub($i->remaining()).' из '.Money::rub($i->total) : Money::rub($i->total) }}</span>@endif
        {{-- Отправлен ли — словом подписи «Счёт» над блоком (`x-deal.doc-cap`, 19.11.2026); у прочих счетов без подписи — здесь. --}}
        @if ($withSum)<span @class(['text-ink-muted' => $i->isShownToManager(), 'text-danger' => ! $i->isShownToManager()])>{{ \App\Billing\DocWord::staff($i)[0] }}</span>@endif
        @if ($i->isShownToManager() && \App\Offers\Actions\ShowToManager::canRecallInvoice($i))
            {{-- Отправлен и не оплачен — «Отозвать» (19.11.2026): поправить и отправить снова. --}}
            <x-slot:acts><x-deal.recall-row :deal="$deal" :action="'/work/deals/'.$deal->id.'/invoices/'.$i->id.'/recall'" :what="'счёт '.$i->label()"/></x-slot:acts>
        @endif
    </x-deal.doc-row>
    @if ($link && $link->isOpen())
        @php $nudge = $i->isShownToManager() && \App\Billing\Actions\NudgeInvoice::allows($i); @endphp
        <x-ui.share-link variant="row" :url="$link->url()" title="Оплата по ссылке" :text="$link->message()" label="Ссылка на оплату" :sub="$linkState" done="Ссылка на оплату в буфере" :share="! $i->isShownToManager()">
            @if ($nudge)
                <x-slot:action><x-deal.nudge-sheet :deal="$deal" :invoice="$i" icon="notifications" pill/></x-slot:action>
            @endif
        </x-ui.share-link>
    @endif
    {{-- Под счётом кнопками, без черты (19.11.2026, владелец: «как у договора»): не отправлен — «Отправить менеджеру»; отправлен —
         «Оплатили наличными…» (шторка оплаты `paid-{id}`; 11.12.2026 вместо «✅ Оплата получена» — владелец: «выглядит как статус, а не
         кнопка») и «Приложить за менеджера»; «Напомнить» — в строке ссылки, без ссылки — отдельной кнопкой (`x-deal.nudge-sheet`);
         заявка менеджера — её «Поступила / Не поступила» ниже вместо них; оплачен — без кнопок. --}}
    @if (! $i->isShownToManager())
        <x-deal.send-row :deal="$deal" :action="'/work/deals/'.$deal->id.'/invoices/'.$i->id.'/show'" :then="\App\Offers\Actions\CheckBuyer::onInvoice($deal, $i) ? 'invoice:'.$i->id : null"/>
    @elseif ($paidBy->contains('id', $i->id) && $i->claims->isEmpty())
        <div class="send-under send-pair">
            <button type="button" class="btn btn-quiet btn-s" data-controller="emit" data-action="emit#send" data-emit-event-param="paid-{{ $i->id }}:open">Оплатили наличными…</button>
            {{-- Документ об оплате за менеджера (04.12.2026): заявка за него на остаток с этим документом. --}}
            <x-deal.slip-attach :invoice="$i" label="Приложить за менеджера" button="btn btn-quiet btn-s gap-2"/>
        </div>
        @if (! ($link && $link->isOpen()) && \App\Billing\Actions\NudgeInvoice::allows($i))<div class="send-under send-pair"><x-deal.nudge-sheet :deal="$deal" :invoice="$i" icon="notifications"/></div>@endif
    @endif
@endif
@if (! $joint && ! $i->openLink() && ($i->isDocument() || $i->isShownToManager()))<x-billing.pay-status :invoice="$i" staff/>@endif
{{-- Что уже пришло — строками (23.11.2026, начальник: «видно поступления и сколько осталось»). --}}
@unless ($joint)<x-deal.receipts :invoice="$i"/>@endunless
@foreach ($i->claims as $p)
    <x-money.payment :payment="$p" :slip="'/work/money/invoices/'.$i->id.'/payments/'.$p->id.'/slip'" staff>
        @unless ($inStep)
            <x-slot:acts>
                <x-deal.claim-acts :payment="$p"/>
            </x-slot:acts>
        @endunless
    </x-money.payment>
@endforeach
