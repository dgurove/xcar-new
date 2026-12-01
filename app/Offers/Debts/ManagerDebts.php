<?php

namespace App\Offers\Debts;

use App\Billing\ChargeKind;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Offers\Deal;
use App\Offers\ExtraAsk;
use App\Offers\Original;
use App\Offers\Originals;
use App\Offers\RepriceAsk;
use App\Support\Money;
use App\Users\User;
use App\Workflow\WaitsFor;
use Illuminate\Support\Collection;

/**
 * Долги менеджера — одна дверь (01.12.2026, владелец: «всё, где ход сделки пишет „Ждём менеджера“», и «Ждём оплату подбора»).
 * Долг — идущая сделка этого менеджера (`deals.buyer_id`), где ждём его:
 * - ход сделки (`Deal::managerTask` — тот же «Ваш ход», что видит он сам): просьба шага, переоценка, доп. просьба, реквизиты,
 *   время подписания, шаг без просьбы;
 * - оплата: показанный неоплаченный счёт подбора (`FEE`) или счёт за ТС на шаге оплаты (`CAR`) — гаснут только деньгами;
 * - оригиналы документов у него (`ORIGINALS`).
 *
 * Отпечаток (`anchor`) — та самая просьба, счёт или позиция: сделка ушла из «Ждём менеджера» без его действия (согласие просрочено —
 * «Спросить менеджера», пришло письмо — «Поставщик ответил»), а просьба та же — долг тот же. Погашен — `settled`.
 */
final class ManagerDebts
{
    /** Связи, что нужны `managerTask` и счетам. */
    public const WITH = ['offer.vendor', 'offer.positions.stage.block', 'offer.positions.stage.exits.to', 'openRequirement.stage', 'invoices.claims', 'contract', 'buyer'];

    /**
     * Все долги менеджера, сначала самые долгие (шторка «Заморозить доступ» на его странице).
     *
     * @return Collection<int, Debt>
     */
    public static function of(User $manager): Collection
    {
        return Deal::active()->where('buyer_id', $manager->id)->with(self::WITH)->get()
            ->flatMap(fn (Deal $d) => self::ofDeal($d))
            ->sortBy(fn (Debt $d) => $d->since?->getTimestamp() ?? PHP_INT_MAX)->values();
    }

    /**
     * Долги одной сделки сейчас (кнопка «Заморозить доступ» в её шаге). Заявленная оплата — уже наша проверка, нового долга нет.
     *
     * @return Collection<int, Debt>
     */
    public static function ofDeal(Deal $deal): Collection
    {
        if (! $deal->isActive() || ! $deal->buyer_id || $deal->staffLed()) {
            return collect();
        }
        $out = collect();
        // Заявленная оплата («Оплатил наличными», документ об оплате) — уже наша проверка: счёт есть, долга по нему нет.
        $feeBill = self::openInvoice($deal, ChargeKind::Selection);
        $carBill = self::openInvoice($deal, ChargeKind::Sale);
        $fee = $feeBill && $feeBill->claimed() <= 0 ? $feeBill : null;
        $car = $carBill && $carBill->claimed() <= 0 ? $carBill : null;
        $position = $deal->offer?->position();
        $task = rescue(fn () => $deal->managerTask(), null, report: true);
        if ($task) {
            $req = $deal->openRequirement;
            $onPay = $req && $req->stage?->isPayStep();
            if ($onPay && $feeBill && str_contains(mb_strtolower((string) $req->title), 'подбор')) {
                // Шаг «Оплатить подбор» (Т-Страхование) — тот же долг, что и счёт подбора: ниже.
            } elseif ($onPay && $carBill) {
                if ($car) {
                    $out->push(new Debt($deal, Debt::CAR, 'inv:'.$car->id, $task['title'], $car->shown_at ?? $req->created_at));
                }
            } else {
                [$anchor, $since] = self::anchor($deal, $task['kind']);
                $out->push(new Debt($deal, Debt::STEP, $anchor, $task['title'], $since));
            }
        }
        if ($fee) {
            $out->push(new Debt($deal, Debt::FEE, 'inv:'.$fee->id, 'Оплатить подбор '.Money::rub($fee->remaining()), $fee->shown_at));
        }
        // Счёт за ТС показан, шаг оплаты ждёт менеджера, а просьбы нет (маршрут без «Оплатите»).
        if ($car && ! $out->contains(fn (Debt $d) => $d->key === Debt::CAR) && $position?->stage?->isPayStep() && $position->waitsFor() === WaitsFor::Manager) {
            $out->push(new Debt($deal, Debt::CAR, 'inv:'.$car->id, 'Оплатить счёт '.Money::rub($car->remaining()), $car->shown_at));
        }
        if (Originals::applies($position?->stage)) {
            $docs = Originals::of($deal)->filter(fn (Original $o) => $o->waitsManager());
            if ($docs->isNotEmpty()) {
                $out->push(new Debt($deal, Debt::ORIGINALS, 'orig:'.$deal->id, 'Отправить оригиналы документов', $docs->map->since()->filter()->min()));
            }
        }

        return $out;
    }

    /**
     * Погашен ли долг заморозки: `DebtFreeze::CLOSED` — сделка закрыта, `DONE` — ждём уже не этого, null — ждём.
     * Оплата — только деньгами (заявленная оплата — ещё не деньги): счёт оплачен. Аннулирован — долг переезжает на счёт, что
     * выставили вместо него (`invoiceOf`; деньги сделки изменены, сменили покупателя); замены нет — подбор сняли (погашен), а
     * за ТС ждём, пока сделка на шаге оплаты: новый счёт встанет, когда будут данные покупателя (сам менеджер не разморозится
     * сменой покупателя).
     */
    public static function settled(DebtFreeze $freeze): ?string
    {
        $deal = $freeze->deal;
        if (! $deal || ! $deal->isActive()) {
            return DebtFreeze::CLOSED;
        }
        if (in_array($freeze->key, [Debt::FEE, Debt::CAR], true)) {
            $invoice = self::invoiceOf($freeze);
            if ($invoice && $invoice->state !== InvoiceState::Void) {
                return $invoice->state === InvoiceState::Issued && $invoice->remaining() > 0 ? null : DebtFreeze::DONE;
            }

            return $freeze->key === Debt::CAR && $deal->offer?->position()?->stage?->isPayStep() ? null : DebtFreeze::DONE;
        }
        $deal->loadMissing(self::WITH);

        return self::ofDeal($deal)->contains(fn (Debt $d) => $d->key === $freeze->key && $d->anchor === $freeze->anchor) ? null : DebtFreeze::DONE;
    }

    /**
     * Счёт заморозки оплаты: её счёт, а аннулирован — выставленный после него счёт того же вида по сделке (перевыставили).
     * Не оплата — null.
     */
    public static function invoiceOf(DebtFreeze $freeze): ?Invoice
    {
        if (! in_array($freeze->key, [Debt::FEE, Debt::CAR], true)) {
            return null;
        }
        $id = (int) substr($freeze->anchor, 4);
        $invoice = Invoice::find($id);
        if ($invoice && $invoice->state !== InvoiceState::Void) {
            return $invoice;
        }

        return Invoice::where('deal_id', $freeze->deal_id)->where('direction', 'issued')
            ->where('kind', $freeze->key === Debt::FEE ? ChargeKind::Selection : ChargeKind::Sale)
            ->where('id', '>', $id)->where('state', '!=', InvoiceState::Void)->latest('id')->first() ?? $invoice;
    }

    /** Текущий долг сделки этого вида (строка шага, окно). */
    public static function find(Deal $deal, string $key): ?Debt
    {
        return self::ofDeal($deal)->first(fn (Debt $d) => $d->key === $key);
    }

    /** Показанный менеджеру неоплаченный счёт сделки этого вида. */
    private static function openInvoice(Deal $deal, ChargeKind $kind): ?Invoice
    {
        $invoices = $deal->relationLoaded('invoices') ? $deal->invoices : $deal->invoices()->with('claims')->get();

        return $invoices->filter(fn (Invoice $i) => $i->kind === $kind && $i->direction === 'issued' && $i->state === InvoiceState::Issued
            && $i->shown_at !== null && $i->remaining() > 0)->sortBy('shown_at')->first();
    }

    /**
     * Отпечаток хода сделки и с какого времени ждём: открытая просьба шага, иначе переоценка, доп. просьба, реквизиты, подписание,
     * иначе сама позиция (шаг и вход в него).
     *
     * @return array{0: string, 1: ?\Carbon\CarbonInterface}
     */
    private static function anchor(Deal $deal, string $kind): array
    {
        if ($kind === 'reprice' && ($ask = RepriceAsk::where('deal_id', $deal->id)->whereIn('state', RepriceAsk::HIS_TURN)->latest('id')->first())) {
            return ['reprice:'.$ask->id, $ask->created_at];
        }
        if ($kind === 'extra' && ($ask = ExtraAsk::holding($deal))) {
            return ['extra:'.$ask->id, $ask->shown_at ?? $ask->created_at];
        }
        // Вид дела — в отпечатке: шаг тот же, а дело сменилось («Указать покупателя» сделано, теперь «Оплатить счёт») — то, чего ждали,
        // сделано, заморозка гаснет. Просьба — шагом и входом в него, а не записью: её заводят заново, не дождавшись ответа
        // (договор отозвали и отправили снова, счёт перевыставили, показали письмо), а ждём того же.
        if ($req = $deal->openRequirement) {
            $entered = $deal->isParallel() ? 0 : ($deal->offer?->position()?->entered_at?->getTimestamp() ?? 0);

            return ['req:'.$req->stage_id.'@'.$entered.':'.$kind, $req->created_at];
        }
        if (in_array($kind, ['buyer', 'passport'], true) && $deal->buyer_asked_at) {
            return ['buyer:'.$deal->buyer_asked_at->getTimestamp().':'.$kind, $deal->buyer_asked_at];
        }
        if ($kind === 'signing' && $deal->signing_asked_at) {
            return ['signing:'.$deal->signing_asked_at->getTimestamp(), $deal->signing_asked_at];
        }
        $position = $deal->offer?->position();

        return ['pos:'.($position?->stage_id ?? 0).'@'.($position?->entered_at?->getTimestamp() ?? 0).':'.$kind, $position?->block_entered_at ?? $position?->entered_at];
    }
}
