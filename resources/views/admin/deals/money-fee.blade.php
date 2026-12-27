{{-- Подбор строкой «К оплате» в «Продаже» CRM (кусок `x-deal.money`): способы, ссылка, счёт-договор и наличные — в шторке строки
     (`x-deal.pay-row`, 27.12.2026, вариант Б). `i` — счёт подбора, `pdf`, `cash` — можно ли записать наличные; `group` — вместе со счётом за ТС
     (`admin.deals.money-pair`): отправка и напоминание там общие, отсюда только строка. --}}
@php
    use App\Billing\Actions\IssueFeeContract; use App\Billing\InvoiceState; use App\Support\Money;
    $me = auth()->user();
    $group ??= false;
    $bills ??= null;
    $contract = $i->isFeeContract();
    $paid = $i->state === InvoiceState::Paid;
    $can = $me->canEditDeals() && ! $paid && $i->remaining() > 0;
    $ways = $can ? IssueFeeContract::ways($i, $me, cash: $cash) : [$contract ? 'bill' : 'link' => $contract ? 'По счёту на ИП или ООО' : 'СБП или картой'];
    $way = (int) old('fee_contract') === $i->id || $contract ? 'bill' : 'link';
    $shown = $i->isShownToManager();
    $nudge = $can && $shown && \App\Billing\Actions\NudgeInvoice::allows($i);
    $id = 'pay-fee-'.$i->id;
    $copy = $can ? $i->openLink() : null;
    // Заголовок строки — что со ссылкой, под ним сама ссылка (02.12.2026, владелец).
    $linkWord = match (true) {
        $deal->awaitsSupplier() && ! $shown => 'Поставщик не согласовал',
        ! $shown || ! $link => 'Ссылка не отправлена',
        default => match ($link->status()[0]) {
            'paid' => 'Подбор оплачен',
            'canceled' => 'Ссылка отменена',
            'error' => 'Оплата не открылась',
            'new' => 'Ссылку не открывали',
            'pending' => 'Ссылку открыли',
            'abandoned' => 'Открыли, не оплатили',
            'declined' => 'Оплата не прошла',
            default => 'Ждём оплату по ссылке',
        },
    };
    ob_start();
@endphp
<x-deal.pay-row :id="$id" name="Услуги подбора" title="Оплата услуг подбора" :ways="$ways" :way="$way" :done="$paid" :left="$paid ? (float) $i->total : $i->remaining()" :total="(float) $i->total"
    got="Получено" :paid="(float) $i->paid" :open="session('open-pay') === 'fee' || $i->payments->contains(fn ($p) => old('_sheet') === 'pay-'.$p->id) || (int) old('fee_contract') === $i->id" :state="$paid ? 'оплачено' : ($i->claimed() >= $i->remaining() ? 'ждём подтверждения' : null)">
    <x-slot:link>
        @if ($copy)
            <div class="list"><x-ui.share-link variant="row" :url="$copy->url()" :title="$copy->title()" :label="$linkWord" done="Ссылка на подбор в буфере" :share="false"/></div>
        @elseif ($can && $shown)
            <div class="list"><x-billing.pay-status :invoice="$i" staff/></div>
        @elseif ($can)
            <div class="list"><div class="row"><x-ui.row-icon name="link" tile/><span class="min-w-0 flex-1">{{ $linkWord }}</span></div></div>
        @endif
    </x-slot:link>
    <x-slot:bill>
        @if ($contract)
            <div class="list">
                <x-deal.fee-contract-file :deal="$deal" :invoice="$i" :href="$pdf ?? \App\Http\Admin\MoneyController::url($i)" :download="(bool) $pdf"/>
                <x-deal.fee-act :invoice="$i"/>
            </div>
        @elseif ($can)
            <div class="sheet-foot"><x-deal.fee-contract :deal="$deal" :invoice="$i" button="btn btn-accent w-full"/></div>
        @endif
    </x-slot:bill>
    <x-slot:cash>
        {{-- Остаток платят по ссылке (`KeepPayLink` ставит её на остаток). --}}
        @if ($can && $cash)<x-deal.cash-form :id="$id" :action="'/work/money/invoices/'.$i->id.'/payments'" :left="$i->remaining()" :fields="['source' => 'cash']" date="Когда" done="Записать наличные"/>@endif
    </x-slot:cash>
    <x-slot:history><x-deal.receipts :invoice="$i" :deal="$deal" :bills="$bills"/></x-slot:history>
</x-deal.pay-row>
@php $payRow = trim(ob_get_clean()); @endphp
@if ($group)
    {!! $payRow !!}
@else
    <div class="list">
        {!! $payRow !!}
        @if ($contract && ! $shown)
            <x-deal.send-row :deal="$deal" :action="'/work/deals/'.$deal->id.'/invoices/'.$i->id.'/show'"/>
        @elseif (! $shown)
            <div class="send-under empty:hidden"><x-deal.issue-button :deal="$deal" :invoice="$i" block reward/></div>
        @elseif ($nudge)
            <div class="send-under"><x-deal.nudge-sheet :deal="$deal" :invoice="$i" icon="notifications" class="w-full"/></div>
        @endif
    </div>
@endif
