<?php

namespace App\Offers\Console;

use App\Offers\Actions\NudgeSupplier;
use App\Offers\Deal;
use App\Offers\SupplierNudge;
use App\Workflow\Track;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Напоминания поставщикам по рабочим дням в 12:00 (30.11.2026, владелец: «каждый рабочий день автоматически письма с напоминанием
 * отправить счёт, и так же — подтвердить оплату, долбить, пока не подтвердят»; `Offers\SupplierNudge`). Идущие сделки на «Письме с
 * реквизитами» и «Подтверждении оплаты», где наше письмо ушло, а ответа нет; сегодня поставщику по машине уже писали — пропуск.
 * `--dry` — только показать.
 */
class NudgeSuppliersCommand extends Command
{
    protected $signature = 'offers:nudge-suppliers {--dry : только показать, кому ушло бы}';

    protected $description = 'Напомнить поставщикам про счёт и подтверждение оплаты';

    public function handle(NudgeSupplier $nudge): int
    {
        $dry = (bool) $this->option('dry');
        $sent = 0;
        $deals = Deal::active()->whereHas('offer.positions', fn ($p) => $p->where('track', Track::Sale->value)
            ->whereHas('stage', fn ($s) => $s->whereIn('name', array_keys(SupplierNudge::STAGES))))->with('offer.vendor')->get();
        foreach ($deals as $deal) {
            $offer = $deal->offer;
            $kind = SupplierNudge::kindOf($offer->position(Track::Sale)?->setRelation('offer', $offer));
            if (! $kind) {
                continue;
            }
            if (SupplierNudge::wroteToday($offer)) {
                $this->line("— {$offer->number} {$offer->title()}: сегодня уже писали");

                continue;
            }
            $this->line(($dry ? '· ' : '✓ ').$offer->number.' '.$offer->title().': '.SupplierNudge::ASKS[$kind]);
            if ($dry) {
                continue;
            }
            try {
                $nudge($offer) && $sent++;
            } catch (\Throwable $e) {
                Log::warning('Напоминание поставщику не ушло', ['offer' => $offer->id, 'error' => $e->getMessage()]);
                $this->error("  не ушло: {$e->getMessage()}");
            }
        }
        $dry || $this->info("Напомнили: {$sent}");

        return self::SUCCESS;
    }
}
