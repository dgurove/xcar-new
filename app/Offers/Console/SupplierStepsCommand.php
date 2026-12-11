<?php

namespace App\Offers\Console;

use App\Offers\Deal;
use App\Workflow\Actions\SyncSupplierStep;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Сторож шага по письмам поставщика (11.12.2026, Prado 8392/046/02875/26): идущие сделки пересчитываются `SyncSupplierStep` —
 * счёт, пришедший до того, как шаг был готов его принять (или до выкладки правила), наше письмо шага, не узнанное при отправке,
 * ответ поставщика на засчитанное письмо. Раз в 10 минут; `--dry` — только показать.
 */
class SupplierStepsCommand extends Command
{
    protected $signature = 'offers:supplier-steps {--dry : только показать, что сдвинется}';

    protected $description = 'Пересчитать шаги сделок по письмам поставщика';

    public function handle(SyncSupplierStep $sync): int
    {
        $apply = ! $this->option('dry');
        foreach (Deal::active()->with('offer.vendor')->get() as $deal) {
            try {
                $did = $sync($deal, $apply);
            } catch (\Throwable $e) {
                Log::warning('Пересчёт шага по письмам поставщика', ['deal' => $deal->id, 'error' => $e->getMessage()]);
                $this->error('! '.$deal->offer?->number.': '.$e->getMessage());

                continue;
            }
            if ($did) {
                $this->line(($apply ? '✓ ' : '· ').$deal->offer?->number.' '.$deal->offer?->title().': '.$did);
            }
        }

        return self::SUCCESS;
    }
}
