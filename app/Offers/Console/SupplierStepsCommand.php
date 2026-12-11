<?php

namespace App\Offers\Console;

use App\Offers\Actions\TakeSupplierInvoice;
use App\Offers\Deal;
use App\Workflow\Outcome;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Workflow\Actions\SyncSupplierStep;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Сторож шага по письмам поставщика (11.12.2026, Prado 8392/046/02875/26): идущие сделки пересчитываются `SyncSupplierStep` —
 * счёт, пришедший до того, как шаг был готов его принять (или до выкладки правила), наше письмо шага, не узнанное при отправке,
 * ответ поставщика на засчитанное письмо. Раз в 10 минут в фоне, только сделки на этапах с письмом или счётом и только машины, где с
 * прошлого прогона было письмо или сменился шаг (11.12.2026); все — `--all`, ночью. `--dry` — только показать.
 */
class SupplierStepsCommand extends Command
{
    protected $signature = 'offers:supplier-steps {--dry : только показать, что сдвинется} {--all : все сделки, а не только где с прошлого прогона что-то было}';

    /** Отметка прошлого прогона: дальше — только машины, где с неё пришло или ушло письмо или сменился шаг. */
    private const LAST = 'supplier-steps:last';

    protected $description = 'Пересчитать шаги сделок по письмам поставщика';

    public function handle(SyncSupplierStep $sync): int
    {
        $apply = ! $this->option('dry');
        // Только сделки на этапах, где сторожу есть что делать: письмо поставщику ждёт ответа или у этапа выход «счёт получен»
        // (11.12.2026: по всем идущим сделкам прогон шёл 11 с). Остальные не грузим.
        $stages = Stage::whereNotNull('template_id')->where('waits_for', WaitsFor::Supplier->value)->pluck('id')
            ->merge(Outcome::whereIn(DB::raw('lower(trim(label))'), TakeSupplierInvoice::EXITS)->pluck('stage_id'))->unique()->values()->all();
        // Только машины, где с прошлого прогона пришло или ушло письмо или сменился шаг (11.12.2026: по всем сделкам шло 5,4 с и
        // 2 360 запросов каждые 10 минут, а сдвигало почти всегда ноль). Все — `--all` (ночью) и первый прогон без отметки.
        $started = now();
        $since = $this->option('all') ? null : Cache::get(self::LAST);
        $deals = Deal::active()->whereHas('offer.positions', fn ($p) => $p->where('track', Track::Sale->value)->whereIn('stage_id', $stages))
            ->when($since, fn ($q) => $q->where(fn ($w) => $w
                ->whereExists(fn ($e) => $e->from('mail_messages')->join('mail_threads', 'mail_threads.id', '=', 'mail_messages.thread_id')
                    ->whereColumn('mail_threads.offer_id', 'deals.offer_id')->where('mail_messages.created_at', '>=', $since))
                ->orWhereExists(fn ($e) => $e->from('offer_positions')->whereColumn('offer_positions.offer_id', 'deals.offer_id')
                    ->where('offer_positions.updated_at', '>=', $since))))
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
        // Отметка — начало прогона: письмо, пришедшее пока шёл прогон, попадёт в следующий.
        $apply && Cache::forever(self::LAST, $started->subMinute()->toDateTimeString());

        return self::SUCCESS;
    }
}
