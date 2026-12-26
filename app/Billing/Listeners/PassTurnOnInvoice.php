<?php

namespace App\Billing\Listeners;

use App\Billing\Events\InvoiceIssued;
use App\Billing\Events\InvoiceRecalled;
use App\Billing\Events\InvoiceShown;
use App\Billing\Events\InvoiceVoided;
use App\Billing\Events\PaymentRecorded;
use App\Billing\FeeGate;
use App\Chats\StepAsk;
use App\Offers\Deal;
use App\Workflow\Position;
use App\Workflow\Requirement;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Carbon;

/**
 * Ход на этапе оплаты идёт за счётом (05.10.2026, владелец: без счёта обе стороны ждали друг друга). Выставили счёт
 * сделке, что ждёт нас на этапе оплаты, — ход менеджера: позиция без своего хода, часы этапа от сейчас, просьба
 * «Оплатите счёт» со сроком. Сам менеджер узнаёт о счёте уведомлением `invoiceIssued`. Аннулировали последний —
 * ход снова наш: просьба снята, часов нет.
 */
final class PassTurnOnInvoice
{
    public function handle(InvoiceIssued|InvoiceShown|InvoiceVoided|InvoiceRecalled|PaymentRecorded $e): void
    {
        $invoice = $e->invoice;
        if ($invoice->isOwed() || ! $invoice->deal_id) {
            return;
        }
        // Ход менеджеру — когда счёт ему отправили (`InvoiceShown`, 16.11.2026); вставший, но не отправленный — ход наш
        // («Отправить счёт менеджеру», `Deal::invoiceGap`).
        // Отозвали (`InvoiceRecalled`, 19.11.2026) — как аннулировали: ход снова наш, пока счёт не отправят снова.
        $back = $e instanceof InvoiceVoided || $e instanceof InvoiceRecalled;
        // По счёту заплатили, хоть его и не отправляли (выписка, 30.11.2026, JAC 1142118/2025) — менеджер о нём знает: ход его,
        // как после «Отправить» (`Invoice::isShownToManager`).
        if (! $back && ! $invoice->shown_at && ! ($e instanceof PaymentRecorded && $invoice->isShownToManager())) {
            return;
        }
        $deal = Deal::with('buyer')->find($invoice->deal_id);
        $position = Position::where('offer_id', $deal?->offer_id)->where('track', Track::Sale)->with('stage.exits')->first();
        // Покупатель с гаражом платит свою цену долгом (20.10.2026): его счёт с нашим маршрутом со страховой не связан. Счёт за ТС
        // его клиенту — другое (04.12.2026, 2611053633: отправили 30.11, а ход остался наш, сделка в «Не распределено»): по нему
        // ждём оплату, как у всех, оплатят — «Продана» сама (`CloseWhenPaid::soldToClient`).
        if (! $deal?->isActive() || ! $position?->stage->isPayStep() || ($deal->forGarageBuyer() && ! self::toClient($invoice, $deal))) {
            return;
        }
        // Менеджер платит поставщику по его счёту, а счёт ему ещё не показали (ход наш — «Показать счёт менеджеру», `EnterStage`
        // `$noBill`, 10.12.2026): наш счёт (подбор по ссылке) шагу не хозяин — оплата подбора ход менеджеру не отдаёт, платить ему пока нечего.
        if (! $back && $position->waits_for === WaitsFor::Us && $deal->paysSupplierOn($position->stage)
            && \App\Offers\SupplierInvoice::shown($deal->offer)->isEmpty()) {
            return;
        }

        // Стоим на «Оплате подбора», а показали или оплатили счёт за ТС: ссылка на подбор ещё не у менеджера — ход наш (25.12.2026).
        $feeGap = FeeGate::isStep($position->stage) && FeeGate::gap($deal) !== null;
        if (! $back && $feeGap) {
            return;
        }

        // Ход наш (выставить) или менеджера «Укажите покупателя» (ПРАЙМ) — счёт встал: «Оплатите счёт» с часами. Часы
        // менеджера уже шли — не сбрасываются: 14 дней от «Забрал», указал он покупателя или нет (27.10.2026); мы выставили
        // поздно — от счёта.
        if (! $back && in_array($position->waits_for, [WaitsFor::Us, WaitsFor::Manager], true)) {
            $keep = $position->waits_for === WaitsFor::Manager && $position->deadline_at;
            $position->update($keep ? ['waits_for' => null] : [
                'waits_for' => null, 'deadline_at' => $position->stage->deadlineFor($deal->offer, Carbon::now()),
                'reminded_at' => null, 'overdue_at' => null,
            ]);
            $open = Requirement::where('deal_id', $deal->id)->where('stage_id', $position->stage_id)->whereNull('done_at')->exists();
            // Оплачен целиком — просить «Оплатите» нечего: шаг проходит своей дверью.
            if (! $open && $deal->buyer_id && $position->stage->awaitsManager($deal) && $invoice->fresh()->state !== \App\Billing\InvoiceState::Paid) {
                // Уведомления здесь нет (о счёте говорит своё), а в чат сделки — «Оплатите…» с кнопкой шага (`StepAsk`).
                StepAsk::post(Requirement::askFor($deal, $position->stage, $position));
            }
        } elseif ($back && $position->waits_for === null && ($feeGap || ! $deal->hasManagerInvoice()) && ! $deal->paysSupplierOn($position->stage)) {
            // Ход снова менеджера («Укажите покупателя») — часы оплаты от «Забрал» (`Deal::payDue`), наш — без часов.
            $gap = $deal->invoiceGap();
            $position->update(['waits_for' => $deal->managerGap() && ! $deal->staffLed() ? WaitsFor::Manager : WaitsFor::Us,
                'deadline_at' => in_array($gap, ['buyer', 'passport'], true) ? $deal->payDue() : null, 'reminded_at' => null, 'overdue_at' => null]);
            Requirement::where('deal_id', $deal->id)->where('stage_id', $position->stage_id)->whereNull('done_at')->get()->each->delete();
        }
    }

    /** Счёт за ТС клиенту покупателя с гаражом, а не ему самому (тем же правилом, что `CloseWhenPaid::soldToClient`). */
    private static function toClient(\App\Billing\Invoice $invoice, Deal $deal): bool
    {
        return $invoice->kind === \App\Billing\ChargeKind::Sale && $deal->buyer
            && $invoice->party_id !== \App\Billing\Party::forUser($deal->buyer, create: false)->id;
    }
}
