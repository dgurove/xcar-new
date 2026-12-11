<?php

namespace App\Offers\Console;

use App\Offers\Actions\NudgeSupplier;
use App\Offers\SupplierNudge;
use App\Offers\SupplierNudgeLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Напоминания поставщикам по рабочим дням в 12:00 (30.11.2026, владелец: «каждый рабочий день автоматически письма с напоминанием
 * отправить счёт, и так же — подтвердить оплату»; 01.12.2026 — и «Письмо о покупке», раз в месяц «Дублирую»; правила — «Настройки
 * → Напоминания поставщикам», `Offers\SupplierNudge`). Шаги, где наше письмо ушло, а ответа нет, — самые давние первыми; пора ли —
 * `SupplierNudge::wait`; сегодня поставщику по машине уже писали — пропуск; писем в день одному поставщику — не больше `cap`
 * правила (остальные — завтра). `--dry` — только показать.
 */
class NudgeSuppliersCommand extends Command
{
    protected $signature = 'offers:nudge-suppliers {--dry : только показать, кому ушло бы} {--quiet-skips : без строк «не пора»}';

    protected $description = 'Напомнить поставщикам: счёт, договор, подтверждение оплаты (письмо о покупке — только кнопкой)';

    public function handle(NudgeSupplier $nudge): int
    {
        $dry = (bool) $this->option('dry');
        $sent = [];
        // Сколько само ушло сегодня каждому поставщику по каждому правилу — потолок `cap`.
        $today = SupplierNudgeLog::whereNull('by_id')->where('sent_at', '>=', now()->startOfDay())
            ->selectRaw('kind, vendor_id, count(*) as n')->groupBy('kind', 'vendor_id')->get()
            ->mapWithKeys(fn ($r) => [$r->kind.':'.$r->vendor_id => (int) $r->n])->all();
        // Сначала шаги по письмам (`SyncSupplierStep`): счёт уже пришёл или поставщик ответил — напоминать нечего (11.12.2026, Prado).
        $dry || $this->callSilently('offers:supplier-steps');
        foreach (SupplierNudge::candidates() as ['offer' => $offer, 'position' => $position, 'kind' => $kind]) {
            $line = $offer->number.' '.$offer->title().' ('.SupplierNudge::TITLES[$kind].')';
            if ($why = SupplierNudge::wait($position, $kind)) {
                $this->option('quiet-skips') || $this->line("— {$line}: {$why}");

                continue;
            }
            if (SupplierNudge::wroteToday($offer)) {
                $this->line("— {$line}: сегодня уже писали");

                continue;
            }
            $key = $kind.':'.$offer->vendor_id;
            $cap = SupplierNudge::rule($kind)['cap'];
            if ($cap > 0 && ($today[$key] ?? 0) >= $cap) {
                $this->line("— {$line}: сегодня поставщику уже {$cap}, завтра");

                continue;
            }
            $this->line(($dry ? '· ' : '✓ ').$line.': '.SupplierNudge::ASKS[$kind]);
            if ($dry) {
                $today[$key] = ($today[$key] ?? 0) + 1;
                $sent[$kind] = ($sent[$kind] ?? 0) + 1;

                continue;
            }
            try {
                if ($nudge($offer)) {
                    $today[$key] = ($today[$key] ?? 0) + 1;
                    $sent[$kind] = ($sent[$kind] ?? 0) + 1;
                }
            } catch (\Throwable $e) {
                Log::warning('Напоминание поставщику не ушло', ['offer' => $offer->id, 'error' => $e->getMessage()]);
                $this->error("  не ушло: {$e->getMessage()}");
            }
        }
        $summary = collect($sent)->map(fn ($n, $k) => SupplierNudge::TITLES[$k].' '.$n)->implode(', ') ?: 'никому';
        $this->info(($dry ? 'Ушло бы: ' : 'Напомнили: ').$summary);

        return self::SUCCESS;
    }
}
