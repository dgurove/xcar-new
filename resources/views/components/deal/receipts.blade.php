{{-- Поступления по нашему счёту сделки — строками под документом в «Продаже» (`admin.deals.money-bill`, 23.11.2026, начальник:
     «видно, что пришло и сколько осталось»; владелец: «как принято — „Оплата от 12.11.2026 (ООО «ПРАЙМ», Сбербанк)“, и нажимается»).
     Строка — как операция в банке (27.12.2026, владелец: «нормально, как строки транзакций»): чем заплатили, под ним день и откуда (перевод — банк
     нашего юрлица, у ссылки — куда ЮKassa перечислила), справа сумма. Вписанную руками (`bills` — ['sale' => счёт, 'selection' => ссылка] группы) нажатие
     правит (`x-deal.payment-sheet`); остальные — нажатие открывает
     сама операция выписки в «Настройки → Выписка» (у ссылки — перечисление ЮMoney, куда она вошла); операции нет — окно счёта (у
     засчитанной ссылки — её счёт). Остаток — словом подписи группы, здесь не повторяется. Только подтверждённые деньги
     (`Invoice::payments`); заявки менеджера — своими строками с ответами ниже. --}}
@props(['invoice', 'deal' => null, 'bills' => null])
@php
    use App\Billing\PaymentSource;
    $payments = $invoice->payments;
    $ids = $payments->pluck('id');
    // Операции выписки и перечисления ЮMoney — одним запросом на счёт.
    $txs = $ids->isEmpty() ? collect() : \App\Billing\Bank\Transaction::whereIn('payment_id', $ids)->pluck('id', 'payment_id');
    $payouts = $ids->isEmpty() ? collect() : \App\Billing\Acquiring\AcquiringPayment::whereIn('payment_id', $ids)->whereNotNull('payout_tx_id')->pluck('payout_tx_id', 'payment_id');
    // Засчитанная ручная ссылка: её деньги пришли своим платежом — операция выписки или перечисление ЮMoney этой ссылки.
    $links = $payments->where('source', PaymentSource::Credit)->pluck('credit_invoice_id')->filter()->unique();
    $linkTx = collect();
    $linkPay = collect();
    if ($links->isNotEmpty()) {
        // Как и когда пришли деньги ссылки (перевод 31.10, а в счёт сделки легли зачётом 12.11) — её первая настоящая оплата.
        $linkAll = \App\Billing\Payment::whereIn('invoice_id', $links)->whereNull('voided_at')->where('state', \App\Billing\PaymentState::Confirmed)
            ->orderBy('paid_at')->get()->groupBy('invoice_id');
        // Ссылку оплатили частями — дата последней части, способ словом «частями», нажатие — окно самой ссылки (все части там).
        $linkParts = $linkAll->map->count();
        $linkPay = $linkAll->map->last();
        $own = $linkAll->flatten()->mapWithKeys(fn ($lp) => [$lp->id => $lp->invoice_id]);
        $byPay = \App\Billing\Bank\Transaction::whereIn('payment_id', $own->keys())->pluck('id', 'payment_id')
            ->union(\App\Billing\Acquiring\AcquiringPayment::whereIn('payment_id', $own->keys())->whereNotNull('payout_tx_id')->pluck('payout_tx_id', 'payment_id'));
        $linkTx = $byPay->mapWithKeys(fn ($tx, $pid) => [$own[$pid] => $tx]);
    }
    // Настоящий платёж строки: у зачёта ручной ссылки — платёж самой ссылки.
    $real = fn ($p) => $p->source === PaymentSource::Credit ? ($linkPay[$p->credit_invoice_id] ?? $p) : $p;
    $seller = $invoice->seller?->config() ?? [];
    $bank = (string) ($seller['bank'] ?? '');
    $bank = match (true) {
        $bank === '' => null,
        str_contains(mb_strtoupper($bank), 'СБЕР') => 'Сбербанк',
        str_contains(mb_strtoupper($bank), 'АЛЬФА') => 'Альфа-Банк',
        default => trim(preg_replace('/^(ПАО|АО|ООО)\s+/u', '', str_replace(['«', '»', '"'], '', $bank))),
    };
    $what = fn ($p) => match ($real($p)->source) {
        PaymentSource::Acquiring, PaymentSource::Credit => ['card', 'По ссылке'],
        PaymentSource::Cash => ['cash', 'Наличные'],
        PaymentSource::Offset => ['offset', 'Вознаграждение'],
        default => ['bank', 'Перевод'],
    };
    $from = fn ($p) => implode(', ', array_filter([
        ($at = $real($p)->paid_at ?? $real($p)->created_at) ? \App\Support\Ago::day($at) : null,
        in_array($real($p)->source, [PaymentSource::Cash, PaymentSource::Offset], true) ? null : $bank,
        $p->source === PaymentSource::Credit && ($linkParts[$p->credit_invoice_id] ?? 1) > 1 ? 'частями' : null]));
    // Куда ведёт строка: операция выписки (`?peek=`), у засчитанной ссылки без операции — её счёт; наличные и вознаграждение
    // смотреть негде — строка не нажимается.
    // Выписка — в Настройках CRM: из XCAR Pay (сделка шторкой) — адресом CRM.
    $bankAt = fn ($id) => \App\Support\Surface::Crm->url('/settings/bank/statement?preset=all&peek='.$id);
    $href = fn ($p) => match (true) {
        $txs->has($p->id) => $bankAt($txs[$p->id]),
        $payouts->has($p->id) => $bankAt($payouts[$p->id]),
        $p->source === PaymentSource::Credit && ($linkParts[$p->credit_invoice_id] ?? 1) === 1 && $linkTx->has($p->credit_invoice_id) => $bankAt($linkTx[$p->credit_invoice_id]),
        $p->source === PaymentSource::Credit && $p->credit_invoice_id => '/work/money/invoices/'.$p->credit_invoice_id,
        default => null,
    };
@endphp
@foreach ($payments as $p)
    @php $to = $href($p); [$icon, $title] = $what($p); @endphp
    @if (! $to && $bills && \App\Http\Admin\DealContractController::manualPayment($p))
        <div class="contents" data-controller="sheet">
            <x-money.line :icon="$icon" :title="$title" :sub="$from($p)" :amount="$p->amount" :opens="'pay-'.$p->id"/>
            <x-deal.payment-sheet :deal="$deal" :bills="$bills" :payment="$p" :id="'pay-'.$p->id"/>
        </div>
    @elseif ($to)
        <x-money.line :icon="$icon" :title="$title" :sub="$from($p)" :amount="$p->amount" :href="$to" data-turbo-frame="_top" chevron/>
    @else
        <x-money.line :icon="$icon" :title="$title" :sub="$from($p)" :amount="$p->amount"/>
    @endif
@endforeach
