<?php

namespace App\Offers;

use App\Billing\ChargeKind;
use App\Billing\DocNumbers;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Seller;
use Illuminate\Support\Carbon;

/**
 * Договор и счёт за ТС сделки — одним номером (10.12.2026, владелец: «договоры за тачки тоже должны с номерами счёта совпадать»).
 * Номер выдаёт то, что нумеруется первым, из единой базы (`Billing\DocNumbers`), второе берёт его; дата документа — день номера
 * (владелец: «датой номера, и срок оплаты тоже»). Счёт перевыставили — новый счёт с новым номером, и договор вместе с ним
 * (владелец: «новый номер и договору»), если договор ещё не подписан: подписанная бумага остаётся со своим номером.
 * Подбор и прочие счета сделки — свои номера (`Numbering::codeFor`). ДКП собственника (`owner`) номера не имеет.
 *
 * Звать в транзакции нумерации документа.
 */
final class DealNumber
{
    /** @return array{0: string, 1: Carbon} номер и день для нового номера счёта за ТС */
    public static function forInvoice(int $dealId, Seller $seller): array
    {
        $deal = Deal::find($dealId);
        $contract = $deal && $deal->hasContract() ? DealContract::where('deal_id', $dealId)->lockForUpdate()->first() : null;
        $numbered = $contract && $contract->form() !== 'owner';
        // Договор уже с номером, а счёта с этим номером ещё не было — счёт берёт номер договора и его день.
        if ($numbered && $contract->code && ! Invoice::where('code', $contract->code)->exists()) {
            DocNumbers::link($contract->code, ['deal_id' => $dealId, 'seller' => $seller->value]);

            return [$contract->code, $contract->numbered_on ? Carbon::parse($contract->numbered_on)->startOfDay() : (DocNumbers::dayOf($contract->code) ?? now()->startOfDay())];
        }
        $code = DocNumbers::take(now(), 'deal', ['seller' => $seller->value, 'deal_id' => $dealId]);
        if ($numbered && ! self::signed($deal)) {
            $was = $contract->code;
            $contract->forceFill(['code' => $code, 'numbered_on' => now()->toDateString()])->save();
            if ($was) {
                $deal->offer?->log(OfferEventType::Note, null, ['text' => 'Договор № '.$was.' → № '.$code.': перевыставлен счёт за ТС']);
            }
        }

        return [$code, now()->startOfDay()];
    }

    /** @return array{0: string, 1: Carbon} номер и день договора: живого пронумерованного счёта за ТС, иначе новый */
    public static function forContract(DealContract $contract): array
    {
        $invoice = Invoice::where('deal_id', $contract->deal_id)->where('direction', 'issued')->where('kind', ChargeKind::Sale)
            ->where('state', '!=', InvoiceState::Void)->whereNotNull('code')->latest('id')->first();
        if ($invoice && ! DealContract::where('code', $invoice->code)->whereKeyNot($contract->id)->exists()) {
            return [$invoice->code, ($invoice->issued_at ?? DocNumbers::dayOf($invoice->code) ?? now())->copy()->startOfDay()];
        }

        return [DocNumbers::take(now(), 'deal', ['deal_id' => $contract->deal_id]), now()->startOfDay()];
    }

    /** Подписанный договор (отметка или файл) номер не меняет: бумага уже с ним. */
    private static function signed(Deal $deal): bool
    {
        return $deal->contract_signed_at !== null || $deal->getMedia('signed_contract')->isNotEmpty();
    }
}
