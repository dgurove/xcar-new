<?php

namespace App\Offers\Debts\Listeners;

use App\Billing\Events\InvoiceVoided;
use App\Billing\Events\PaymentConfirmed;
use App\Billing\Events\PaymentRecorded;
use App\Offers\Debts\Actions\SettleFreezes;
use App\Offers\Debts\DebtFreeze;
use App\Workflow\Events\StageEntered;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Сделка сдвинулась (вход в шаг) или по ней пришли деньги — её заморозки проверяются сразу после коммита (01.12.2026, владелец:
 * «сделал — моментально снимается»). Действия без своих событий (ответ про цену, договор, данные покупателя) ловит запрос самого
 * менеджера (`DebtFreezeGate`, после его POST — сразу) и раз в минуту `tabs:index`.
 */
final class SettleOnDealChange
{
    public function subscribe(Dispatcher $events): array
    {
        return [
            StageEntered::class => 'entered',
            PaymentRecorded::class => 'invoice',
            InvoiceVoided::class => 'invoice',
            PaymentConfirmed::class => 'payment',
        ];
    }

    public function entered(StageEntered $e): void
    {
        self::later(($e->deal ?? $e->offer->deal)?->id);
    }

    public function invoice(object $e): void
    {
        self::later($e->invoice->deal_id);
    }

    public function payment(PaymentConfirmed $e): void
    {
        self::later($e->payment->invoice?->deal_id);
    }

    private static function later(?int $deal): void
    {
        if ($deal && DebtFreeze::open()->where('deal_id', $deal)->exists()) {
            DB::afterCommit(fn () => rescue(fn () => app(SettleFreezes::class)->forDeal($deal), report: true));
        }
    }
}
