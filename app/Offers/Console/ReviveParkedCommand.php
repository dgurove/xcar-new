<?php

namespace App\Offers\Console;

use App\Offers\Actions\ReviveClosed;
use App\Offers\Offer;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Разово (09.12.2026, Zeekr 0830/046/01121/26): машины со стоянки в «Без подтверждений», у которых заявка на приём пришла после
 * показа, — в «Без продажной цены» (`ReviveClosed::onIntake`). Владелец: «только те, что в ноябре и декабре поступили» —
 * `--since=2026-11-01`. Без `--apply` — списком; `--only=` — номер предложения (прогнать одну).
 */
class ReviveParkedCommand extends Command
{
    protected $signature = 'offers:revive-parked {--since=2026-11-01} {--only=} {--apply}';

    protected $description = 'Вернуть из «Без подтверждений» машины со стоянки, у которых заявка на приём пришла после показа';

    public function handle(): int
    {
        $n = 0;
        $offers = ReviveClosed::sleeping(Carbon::parse($this->option('since'), 'Europe/Moscow'))->with('vendor')
            ->when($this->option('only'), fn ($q, $only) => $q->where('number', $only))->get();
        foreach ($offers as $offer) {
            $intake = ReviveClosed::intakeOf($offer);
            if (! $intake) {
                continue;
            }
            $n++;
            $closed = ReviveClosed::closedAt($offer)?->format('d.m');
            $this->line("{$offer->claim_ref} {$offer->title()} (№ {$offer->number}, {$offer->vendor?->name}): показ {$offer->published_at->format('d.m')}–{$closed} за "
                .number_format((int) $offer->asking_price, 0, '', ' ')." ₽, заявка на приём {$intake->created_at->format('d.m H:i')}");
            if ($this->option('apply') && ! ReviveClosed::onIntake($offer)) {
                $this->warn('  не вернулась');
            }
        }
        $this->info(($this->option('apply') ? 'Вернули: ' : 'Вернём: ').$n);

        return self::SUCCESS;
    }
}
