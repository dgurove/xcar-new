<?php

namespace App\Billing\Actions;

use App\Billing\ChargeKind;
use App\Billing\Closing;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Park\Vehicle;
use App\Users\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Поменялись даты приёма или выдачи ТС — отправленный реестр хранения её месяца исправляется сразу (30.11.2026, владелец по Kia
 * Совкомбанка: выдачу 29.07 → 28.07 поправили, а сумма счёта осталась прежней; «надо, чтобы пересчитывалась сразу», «и счёт тоже»).
 * Исправленный — тот же номер, следующая редакция, прежняя аннулирована «Исправлен» (`FixClosingDocument`, как кнопка «Исправить»),
 * но страховой он ещё не ушёл: `sent_at` пуст, в «Счетах и актах» — «отправить исправленный». Оплаченный (и частично) не трогается —
 * у него остаётся «Изменилось после отправки».
 *
 * Какие счета: месяцы, где сутки ТС могли поменяться (между старой и новой датой, месяц выдачи — у «по выбытию» он весь срок),
 * реестры хранения этих месяцев, где эта ТС есть или встанет, и только с расхождением (`Closing::drift`).
 */
final class ReviseAfterDates
{
    public function __construct(private FixClosingDocument $fix) {}

    /**
     * @param  array{accepted?: array{0: ?CarbonInterface, 1: ?CarbonInterface}, released?: array{0: ?CarbonInterface, 1: ?CarbonInterface}}  $changes  [было, стало]
     * @return list<array{invoice: Invoice, was: float}> новые редакции и сумма прежней
     */
    public function __invoke(Vehicle $vehicle, array $changes, User $by): array
    {
        $months = self::months($changes, $vehicle->released_at);
        if (! $months) {
            return [];
        }
        $out = [];
        $invoices = Invoice::ofPark()->where('direction', 'issued')->where('state', InvoiceState::Issued)->where('paid', 0)
            ->where('kind', ChargeKind::Storage)->whereIn('month', $months)->orderBy('id')->get();
        foreach ($invoices as $invoice) {
            $group = Closing::groupOfInvoice($invoice);
            if (! $group) {
                continue;
            }
            $mine = $invoice->charges()->where('vehicle_id', $vehicle->id)->exists()
                || Closing::rowsOf($invoice->month, $group, $invoice, [$vehicle->id])->isNotEmpty();
            if (! $mine || ! Closing::drift($invoice)) {
                continue;
            }
            $was = (float) $invoice->total;
            // Под замком счёта: две правки дат подряд не делают две редакции из одной.
            $new = Cache::lock('closing-fix:'.$invoice->id, 30)->block(10, function () use ($invoice, $group, $by) {
                $invoice->refresh();
                if ($invoice->state !== InvoiceState::Issued || (float) $invoice->paid > 0 || ! Closing::drift($invoice)) {
                    return null;
                }

                return ($this->fix)($invoice->month, $group, $by, $invoice, sent: false);
            });
            if ($new) {
                $out[] = ['invoice' => $new, 'was' => $was];
            }
        }
        // Тосту правки дат (`VehicleController::dates`): что исправилось.
        if ($out) {
            request()->attributes->set('closing-revised', [...request()->attributes->get('closing-revised', []), ...$out]);
        }

        return $out;
    }

    /**
     * Месяцы, где сутки могли поменяться: от меньшей даты до большей у каждой поменявшейся (новая приёмка — до выдачи или сегодня),
     * и месяцы выдачи — «по выбытию» выставляет весь срок в месяц выдачи.
     *
     * @return list<string> «Y-m-01»
     */
    public static function months(array $changes, ?CarbonInterface $released = null): array
    {
        $out = [];
        $span = function (?CarbonInterface $a, ?CarbonInterface $b) use (&$out) {
            if (! $a && ! $b) {
                return;
            }
            $from = Carbon::instance(min(array_filter([$a, $b])))->startOfMonth();
            $to = Carbon::instance(max(array_filter([$a, $b]) ?: [now()]))->startOfMonth();
            for ($m = $from->copy(); $m->lte($to) && $m->lte(now()); $m->addMonth()) {
                $out[] = $m->toDateString();
            }
        };
        [$acceptedWas, $acceptedNow] = $changes['accepted'] ?? [null, null];
        [$releasedWas, $releasedNow] = $changes['released'] ?? [null, null];
        if (isset($changes['accepted'])) {
            // Приняли впервые (или сняли приём) — весь срок от приёма до выдачи (или сегодня).
            $acceptedWas && $acceptedNow ? $span($acceptedWas, $acceptedNow) : $span($acceptedWas ?? $acceptedNow, $releasedNow ?? $released ?? now());
        }
        if (isset($changes['released'])) {
            $releasedWas && $releasedNow ? $span($releasedWas, $releasedNow) : $span($releasedWas ?? $releasedNow, now());
        }
        foreach ([$releasedWas, $releasedNow] as $day) {
            if ($day) {
                $out[] = Carbon::instance($day)->startOfMonth()->toDateString();
            }
        }

        return array_values(array_unique($out));
    }
}
