{{-- Счёт за ТС и ссылка на подбор — одной группой «Счёт и подбор» (25.11.2026, владелец: «объединить и у обоих одну кнопку
     „Отправить“, которая и то и то отправляет»; «„Отозвать“ — и то и то»; «„Скачать“ убери — по клику по строке и так могут»;
     «„Оплата получена…“ без галочки, там выбор, за что, в какой форме и сколько», «редактировать можно», «„Получено“ под кнопками»;
     «справа — что осталось, в подписи — полная»; «перед „Напомнить“ колокольчик»). Кусок `x-deal.money`: `deal`, `sale`, `selection`,
     `billRows` (заявки менеджера), `last` (живая ссылка счёта), `canEdit`. --}}
@php
    use App\Support\Money; use App\Billing\InvoiceState;
    $pair = ['sale' => $sale, 'selection' => $selection];
    $sent = $sale->isShownToManager() && $selection->isShownToManager();
    $open = collect($pair)->filter(fn ($i) => $i->state === InvoiceState::Issued && $i->remaining() > 0);
    $left = $open->sum(fn ($i) => $i->remaining());
    $claims = $sale->claims->isNotEmpty() || $selection->claims->isNotEmpty();
    // Поставщик не согласовал — отправлять рано (11.12.2026, `Deal::awaitsSupplier`): слово серым, кнопки «Отправить» нет.
    $early = ! $sent && $deal->awaitsSupplier();
    $word = match (true) {
        $early => ['поставщик не согласовал', 'muted'],
        ! $sent => ['не отправлены', 'bad'],
        $open->isEmpty() => ['оплачены', 'ok'],
        $claims => ['ждём подтверждения', 'muted'],
        $sale->paid > 0 || $selection->paid > 0 => ['осталось '.Money::rub($left), 'due'],
        default => ['отправлены '.\App\Support\Ago::day(max($sale->shown_at, $selection->shown_at)), 'ok'],
    };
    $pdf = $sale->hasPdf() ? '/work/money/invoices/'.$sale->id.'/pdf'.$sale->pdfStamp() : \App\Http\Admin\MoneyController::url($sale);
    $recall = $canEdit && collect($pair)->contains(fn ($i) => \App\Offers\Actions\ShowToManager::canRecallInvoice($i));
    $nudge = $canEdit && collect($pair)->contains(fn ($i) => \App\Billing\Actions\NudgeInvoice::allows($i));
    // Подбор отмечает только принимающий оплату подбора (08.12.2026, `FeeTakers`): остальным «Наличными» — только за ТС.
    $feeOk = \App\Billing\FeeTakers::allows(auth()->user());
    // Правка оплаты не прошла — её шторка стоит внутри шторки суммы: открыть обе.
    $editing = fn ($i) => $i->payments->contains(fn ($p) => old('_sheet') === 'pay-'.$p->id);
@endphp
<x-deal.doc-cap :label="$open->isEmpty() ? 'Оплата' : 'К оплате'" :state="$word[0]" :tone="$word[1]"/>
<div class="flex flex-col gap-2 mb-3 last:mb-0">
    {{-- ТС и услуги подбора строками, счёт, ссылка и наличные — в шторке своей строки (27.12.2026, вариант Б, `x-deal.pay-row`). --}}
    <div class="list">
        @php
            $saleOpen = $canEdit && $open->has('sale');
            $saleDone = $sale->state === InvoiceState::Paid;
            // «Приложить за менеджера» документ об оплате (04.12.2026, владелец: прислал мимо сайта): заявка за него на остаток, дальше как его «Оплатил».
            $slipHere = $saleOpen && \App\Billing\Actions\AttachPaymentSlip::opensFor($sale);
        @endphp
        <x-deal.pay-row :id="'pay-car-'.$deal->id" name="ТС" title="Оплата ТС" :ways="array_filter(['bill' => 'По счёту', 'cash' => $saleOpen ? 'Наличными' : null])" :done="$saleDone"
            :left="$saleDone ? (float) $sale->total : $sale->remaining()" :total="(float) $sale->total" :state="$saleDone ? 'оплачено' : ($sale->claimed() >= $sale->remaining() ? 'ждём подтверждения' : null)" got="Получено" :paid="(float) $sale->paid" :open="$editing($sale)">
            <x-slot:bill>
                <div class="list"><x-deal.doc-row :href="$pdf" title="Счёт за ТС" name="schet.pdf" :download="$sale->hasPdf()"><span>{{ $sale->seller?->config()['name'] }}</span></x-deal.doc-row></div>
                @if ($slipHere)<div class="sheet-foot"><x-deal.slip-attach :invoice="$sale"/></div>@endif
            </x-slot:bill>
            <x-slot:cash>
                @if ($saleOpen)<x-deal.cash-form :id="'pay-car-'.$deal->id" :action="'/work/money/invoices/'.$sale->id.'/payments'" :left="$sale->remaining()" :fields="['source' => 'cash']" date="Когда" done="Записать наличные"/>@endif
            </x-slot:cash>
            <x-slot:history><x-deal.receipts :invoice="$sale" :deal="$deal" :bills="$canEdit ? $pair : null"/></x-slot:history>
        </x-deal.pay-row>
        {!! $feeWays($selection, true, $canEdit && $feeOk, $canEdit && $feeOk ? $pair : null) !!}
    </div>
    @if ($canEdit && $open->isNotEmpty())
        {{-- Реквизиты покупателя в счёте не проверены — «Проверить и отправить менеджеру» (26.11.2026, `x-deal.buyer-check`). --}}
        @if ($early)
        @elseif (! $sent && \App\Offers\PriceTalk::settling($deal))
            <x-deal.price-hold :deal="$deal"/>
        @elseif (! $sent && $deal->rewardBlocks())
            <x-deal.reward-first :deal="$deal"/>
        @elseif (! $sent && \App\Offers\Actions\CheckBuyer::onInvoice($deal, $sale) && $deal->contract?->needsBuyerCheck())
            <x-deal.buyer-check :deal="$deal" then="bills" class="w-full"/>
        @elseif (! $sent)
            <form method="post" action="/work/deals/{{ $deal->id }}/bills/send" class="contents" {!! \App\Offers\PriceTalk::sendConfirm($deal) !!}>@csrf
                <button type="submit" class="btn btn-accent btn-s w-full gap-2"><x-ui.icon name="send" class="size-4"/>Отправить менеджеру</button>
            </form>
        @endif
        @if ($sent && ($nudge || $recall))
            <div @class(['grid gap-2', 'grid-cols-2' => $nudge && $recall])>
                @if ($nudge)<x-deal.nudge-sheet :deal="$deal" :invoice="$sale->isShownToManager() ? $sale : $selection" :action="'/work/deals/'.$deal->id.'/bills/nudge'" what="счёт и ссылку на подбор" icon="notifications" class="w-full"/>@endif
                @if ($recall)
                    <form method="post" action="/work/deals/{{ $deal->id }}/bills/recall" class="contents" {!! \App\Offers\Warnings::html('Менеджер перестанет видеть счёт и ссылку на подбор, их можно будет поправить и отправить снова', 'Да, отозвать') !!}>@csrf
                        <button type="submit" class="btn btn-quiet btn-s w-full">Отозвать</button>
                    </form>
                @endif
            </div>
        @endif
    @endif
    {{-- Заявки менеджера «Оплатил…» — со своими «Поступила / Не поступила». --}}
    @foreach ($pair as $i)
        @if ($i->claims->isNotEmpty())<div class="list">{!! $billRows($i, false, true) !!}</div>@endif
    @endforeach
</div>
