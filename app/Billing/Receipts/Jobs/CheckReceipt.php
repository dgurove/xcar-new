<?php

namespace App\Billing\Receipts\Jobs;

use App\Billing\Receipts\Actions\Fiscalize;
use App\Billing\Receipts\Receipt;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Итог кассы сразу после регистрации чека (05.12.2026, владелец: оплата в 02:00, «Чек пробит» в 02:05 — «он что, не
 * сформировался?»). Эвотор отвечает на регистрацию «wait», а `acquiring:sync` спрашивает раз в 5 минут. Здесь — через 10, 20,
 * 30 с, дальше раз в минуту, всего около 5 минут; не дождались — остаётся `acquiring:sync`. Сообщение владельцу шлёт `settle`
 * только при смене статуса, гонка с `acquiring:sync` второго не даст.
 */
final class CheckReceipt implements ShouldQueue
{
    use Queueable;

    /** Задержки до следующей проверки, секунды. */
    public const STEPS = [10, 20, 30, 60, 60, 60, 60];

    public int $tries = 1;

    public function __construct(public int $receiptId, public int $step = 0)
    {
        $this->afterCommit();
    }

    public static function soon(Receipt $receipt): void
    {
        self::dispatch($receipt->id)->delay(self::STEPS[0]);
    }

    public function handle(Fiscalize $fiscalize): void
    {
        $receipt = Receipt::find($this->receiptId);
        // Только ждущий ответа кассы: «new» (запрос не ушёл) отправит снова `acquiring:sync`.
        if (! $receipt || $receipt->status !== 'wait' || ! $receipt->uuid) {
            return;
        }
        $receipt = $fiscalize->check($receipt);
        $next = $this->step + 1;
        if ($receipt->status === 'wait' && isset(self::STEPS[$next])) {
            self::dispatch($receipt->id, $next)->delay(self::STEPS[$next]);
        }
    }
}
