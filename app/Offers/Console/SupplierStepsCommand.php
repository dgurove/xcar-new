<?php

namespace App\Offers\Console;

use App\Offers\Actions\TakeSupplierInvoice;
use App\Offers\Deal;
use App\Offers\Listeners\OnInsurerReply;
use App\Workflow\Outcome;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Facades\DB;
use App\Workflow\Actions\SyncSupplierStep;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Сторож шага по письмам поставщика (11.12.2026, Prado 8392/046/02875/26): идущие сделки пересчитываются `SyncSupplierStep` —
 * счёт, пришедший до того, как шаг был готов его принять (или до выкладки правила), наше письмо шага, не узнанное при отправке,
 * ответ поставщика на засчитанное письмо. Раз в 10 минут в фоне, только сделки на этапах с письмом или счётом; `--dry` — только показать.
 * Заодно — письма поставщика без разбора (`OnInsurerReply::sweep`, 11.12.2026) и разборы ушедших сделок.
 */
class SupplierStepsCommand extends Command
{
    protected $signature = 'offers:supplier-steps {--dry : только показать, что сдвинется}';

    protected $description = 'Пересчитать шаги сделок по письмам поставщика';

    public function handle(SyncSupplierStep $sync): int
    {
        $apply = ! $this->option('dry');
        // Только сделки на этапах, где сторожу есть что делать: письмо поставщику ждёт ответа или у этапа выход «счёт получен»
        // (11.12.2026: по всем идущим сделкам прогон шёл 11 с). Остальные не грузим.
        $stages = Stage::whereNotNull('template_id')->where('waits_for', WaitsFor::Supplier->value)->pluck('id')
            ->merge(Outcome::whereIn(DB::raw('lower(trim(label))'), TakeSupplierInvoice::EXITS)->pluck('stage_id'))->unique()->values()->all();
        $deals = Deal::active()->whereHas('offer.positions', fn ($p) => $p->where('track', Track::Sale->value)->whereIn('stage_id', $stages))
            ->with('offer.vendor')->get();
        foreach ($deals as $deal) {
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
        // Письма поставщика без разбора (11.12.2026, `OnInsurerReply::sweep`): пришли до разбора или в ветку, привязанную позже.
        foreach (OnInsurerReply::sweep(dry: ! $apply) as ['deal' => $deal, 'message' => $m]) {
            $this->line(($apply ? '✓ ' : '· ').'в разбор: '.$deal->offer?->number.' '.$deal->offer?->title().', письмо '.$m->date_at?->format('d.m H:i')
                .', '.\Illuminate\Support\Str::limit(\App\Offers\InsurerReplies::words($m), 90));
        }

        return self::SUCCESS;
    }
}
