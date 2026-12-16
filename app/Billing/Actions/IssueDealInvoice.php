<?php

namespace App\Billing\Actions;

use App\Billing\ChargeKind;
use App\Billing\Invoice;
use App\Billing\Party;
use App\Billing\Seller;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Support\Money;
use App\Users\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Счёт по сделке руками («Ещё счёт» в CRM): одной строкой — «Подбор ТС» или прочее на сумму, что вписал
 * сотрудник (форма подставляет цену минус вознаграждение менеджера, у подбора — подбор). Строки «Агентское вознаграждение»
 * и зачёта нет (18.11.2026: вознаграждения мы не выплачиваем, наш счёт — сразу за вычетом его).
 * НДС — ставкой продавца (`IssueInvoice`): в сумме, а у контрагента с «НДС сверху» — прибавлен к строке. Счёт за ТС (сейчас — только
 * продажа на аукционе вне системы, `SellAtAuction`) — ставкой договора, как у `SyncDealInvoices` (`DealContract::vatRate`: по комиссии —
 * НДС поставщика, а не 5 % ПРАЙМ).
 */
final class IssueDealInvoice
{
    public function __construct(private IssueInvoice $issue) {}

    public function __invoke(Deal $deal, User $by, Party $party, ChargeKind $kind, float $amount, CarbonInterface $dueAt, ?string $notes = null, ?string $title = null): Invoice
    {
        $offer = $deal->offer;
        $car = $offer->titleWithYear();
        $title ??= match ($kind) {
            ChargeKind::Sale => $offer->invoiceTitle(),
            ChargeKind::Selection => 'Услуги подбора ТС',
            default => $car,
        };
        $lines = [['title' => $title, 'qty' => 1, 'unit' => 'pc', 'price' => round($amount, 2), 'kind' => $kind->value]];

        return DB::transaction(function () use ($deal, $by, $party, $kind, $dueAt, $notes, $lines, $offer) {
            // Счёт за машину — от продавца сделки (Альфа с НДС — Р.О.С.), подбор — продавцом услуг подбора сделки.
            $seller = match ($kind) {
                ChargeKind::Sale => $deal->seller(),
                ChargeKind::Selection => $deal->feeSeller(),
                default => Seller::Prime,
            };
            // Договора может не быть (аукцион без ДКП) — ставка по той же двери, но без записи договора.
            $vat = $kind === ChargeKind::Sale ? ($deal->contract ?? (new \App\Offers\DealContract)->setRelation('deal', $deal))->vatRate() : null;
            $invoice = ($this->issue)($party, $by, 'issued', $kind, $dueAt, lines: $lines, dealId: $deal->id, offerId: $offer->id, notes: $notes, seller: $seller, vatRate: $vat);
            $offer->log(OfferEventType::Note, $by, ['text' => \App\Billing\PayOffer::invoiceName($invoice).' на '.Money::rub($invoice->total).', платит '.$party->name]);

            return $invoice;
        });
    }
}
