<?php

namespace App\Billing\Console;

use App\Billing\FeeGate;
use App\Billing\FeeState;
use App\Offers\Deal;
use Illuminate\Console\Command;

/**
 * Пересчитать оплату подбора всех сделок (`FeeState`): после выкладки — заполнить, раз в 10 минут — подстраховка, если запись
 * мимо моделей (SQL, импорт) не позвала пересчёт. `--dry` — показать, что поменялось бы.
 */
class FeeStateCommand extends Command
{
    protected $signature = 'deals:fee-state {--dry}';

    protected $description = 'Оплата подбора по сделкам: пересчитать deals.fee_state';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry');
        $changed = 0;
        $tally = [];
        Deal::query()->with(['invoices.payments', 'contract', 'buyer', 'offer'])->orderBy('id')->chunkById(200, function ($deals) use ($dry, &$changed, &$tally) {
            foreach ($deals as $deal) {
                [$state, $link] = FeeState::of($deal);
                $tally[$state.($link ? ' ссылкой' : '')] = ($tally[$state.($link ? ' ссылкой' : '')] ?? 0) + 1;
                if ($deal->fee_state === $state && (bool) $deal->fee_link === $link) {
                    continue;
                }
                $changed++;
                if ($dry) {
                    $this->line("{$deal->id} {$deal->offer?->number}: {$deal->fee_state} → {$state}".($link ? ' ссылкой' : ''));
                } else {
                    FeeState::sync($deal);
                }
            }
        });
        // Подбор оплачен, а сделка всё стоит на его шаге (запись мимо моделей, сбой в `FeeState::touch`) — закрыть (`FeeGate`).
        foreach (FeeGate::ready() as $id) {
            if ($dry) {
                $this->line("{$id}: подбор оплачен, шаг пройдёт");
            } elseif (rescue(fn () => FeeGate::release($id), false)) {
                $this->line("{$id}: подбор оплачен, шаг пройден");
            }
        }
        ksort($tally);
        foreach ($tally as $k => $n) {
            $this->line("{$k}: {$n}");
        }
        $this->info(($dry ? 'Поменялось бы: ' : 'Поменялось: ').$changed);

        return self::SUCCESS;
    }
}
