<?php

namespace App\Offers\Actions;

use App\Billing\Bank\Transaction;
use App\Billing\Invoice;
use App\Billing\PaymentState;
use App\Offers\Deal;
use App\Offers\DealDates;
use App\Offers\DealState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «Продано» и «Оплачено» сделки — из денег (14.11.2026, владелец: «почему нигде не проставлены даты — связь со СберБизнесом
 * же есть»; «дата — первого платежа»). Одна дверь: зовут оплата счёта (`StampPaidIn`), привязка строки выписки к машине
 * (`ImportStatement`, `bank:link`, `bank:history`).
 * — «Продано» (`DealDates::soldColumn`, через нас — `paid_in_at`) — первый день, когда за машину пришли деньги: оплаты счетов
 *   сделки и зачётов (`credit_deal_id`) и входящие выписки, привязанные к сделке (`CarMatch`);
 * — «Оплачено» (платим мы — `supplier_paid_at`) — первый исходящий платёж выписки по машине поставщику: ИНН вендора или
 *   «платим за поставщика» (`xcar.bank.supplier_inns`). Сделка на шаге нашей оплаты поставщику — шаг проходит сам
 *   (`SetDealDate`, «по выписке Сбера»).
 * Вписанное руками (`deals.dates_by_hand`) не трогается.
 */
final class StampDealMoney
{
    public function __construct(private SetDealDate $set) {}

    /** @param  bool  $supplier  и «Оплачено» с проходом шага; оплата счёта (`StampPaidIn`) шаг поставщика не двигает */
    public function __invoke(Deal $deal, bool $supplier = true): Deal
    {
        if (! in_array($deal->state, [DealState::Active, DealState::Done], true)) {
            return $deal;
        }
        $deal->loadMissing('offer.vendor.party');
        $hand = $deal->dates_by_hand ?? [];
        $sold = DealDates::soldColumn($deal);
        if ($sold === 'paid_in_at' && ! in_array('paid_in_at', $hand, true)) {
            $first = self::firstIn($deal);
            if ($first?->toDateString() !== $deal->paid_in_at?->toDateString()) {
                $deal->forceFill(['paid_in_at' => $first])->saveQuietly();
            }
        }
        $paid = DealDates::paidColumn($deal);
        if ($supplier && $paid === 'supplier_paid_at' && ! in_array('supplier_paid_at', $hand, true) && ($tx = self::firstOut($deal))) {
            $at = Carbon::parse($tx->booked_at)->setTime(12, 0);
            if (! $deal->supplier_paid_at || $deal->supplier_paid_at->gt($at)) {
                // Сделка на шаге нашей оплаты — пройдёт (`SetDealDate`), иначе только дата.
                $deal = ($this->set)($deal, DealDates::PAID, $at, null, 'по выписке Сбера'.($tx->doc_number ? ', платёжное поручение № '.$tx->doc_number : ''), $tx->doc_number);
            }
        }
        // Деньги за машину пришли без нашего счёта — шаг оплаты проходит сам (`MoneyIn`, 17.11.2026).
        $deal = $deal->fresh();
        if ($deal->isActive() && ! MarkSoldDeal::paying($deal->id)) {
            app(MoneyIn::class)($deal);
            // Поставщик по комиссии: деньги пришли — ТС забрали, договор подписан (`SovcomPaid`, 30.11.2026).
            $deal = $deal->fresh();
            if (\App\Offers\SovcomPaid::applies($deal)) {
                app(\App\Offers\SovcomPaid::class)($deal);
            }
        }

        return $deal->fresh();
    }

    /** Первая оплата за машину: счета сделки и зачёты, входящие выписки этой сделки. */
    public static function firstIn(Deal $deal): ?Carbon
    {
        $invoices = Invoice::where('direction', 'issued')
            ->where(fn ($q) => $q->where('deal_id', $deal->id)->orWhere('credit_deal_id', $deal->id))->pluck('id');
        $payments = $invoices->isEmpty() ? null : DB::table('billing_payments')->whereIn('invoice_id', $invoices)
            ->where('state', PaymentState::Confirmed->value)->whereNull('voided_at')->min('paid_at');
        // Выписка — не раньше месяца до сделки (сделки заводили и задним числом) и не от самого поставщика (возврат): деньги
        // за прежнюю продажу этой машины или возврат страховой продажей не считаются.
        // «Не наше» — не продажа (17.11.2026: строка «Не наше» с машиной ставила «Продано»), «Вне системы» — продажа.
        $bank = Transaction::where('deal_id', $deal->id)->where('direction', 'in')->carMoney()->whereDate('booked_at', '>=', self::since($deal))
            ->where(fn ($q) => $q->whereNull('counterparty_inn')->orWhereNotIn('counterparty_inn', self::supplierInns($deal)))->min('booked_at');
        $first = collect([$payments, $bank])->filter()->map(fn ($d) => Carbon::parse($d))->min();

        return $first?->setTime(12, 0);
    }

    /** Первый наш платёж поставщику за эту машину из выписки. */
    public static function firstOut(Deal $deal): ?Transaction
    {
        return Transaction::where('deal_id', $deal->id)->where('direction', 'out')->whereIn('counterparty_inn', self::supplierInns($deal))
            ->whereDate('booked_at', '>=', self::since($deal))->orderBy('booked_at')->orderBy('id')->first();
    }

    /** С какого дня выписка — про эту сделку: месяц до неё. */
    private static function since(Deal $deal): string
    {
        return $deal->created_at->copy()->subDays(30)->toDateString();
    }

    /** Кому мы платим за машину этой сделки: ИНН вендора и «платим за поставщика» (`xcar.bank.supplier_inns`). */
    public static function supplierInns(Deal $deal): array
    {
        $inns = array_map('strval', array_keys(config('xcar.bank.supplier_inns', [])));
        if ($inn = $deal->offer?->vendor?->party?->inn) {
            $inns[] = $inn;
        }

        return $inns;
    }

    /** Все сделки, к которым привязана выписка или есть оплаты, — пересчёт (`bank:link`). */
    public static function dealsWithMoney(): Collection
    {
        return Deal::held()->where(fn ($q) => $q
            ->whereIn('id', Transaction::whereNotNull('deal_id')->select('deal_id'))
            ->orWhereIn('id', Invoice::whereNotNull('deal_id')->select('deal_id'))
            ->orWhereIn('id', Invoice::whereNotNull('credit_deal_id')->select('credit_deal_id')))->get();
    }
}
