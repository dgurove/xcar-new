<?php

namespace App\Offers\Console;

use App\Offers\Actions\OwnGarage;
use App\Offers\Deal;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Console\Command;

/**
 * Идущие гаражи «Себе» — под новые правила (13.12.2026, `OwnGarage`, `Deal::noManager`): ход на шагах менеджера — наш (позиция
 * пересохраняется, `Position::booted`), стоящие на «Согласии менеджера», «Оплате подбора» и её проверке проходят их. Без `--apply` —
 * только список.
 */
final class OwnGarageCommand extends Command
{
    protected $signature = 'deals:own-garage {--apply}';

    protected $description = 'Гаражи «Себе»: ход наш, согласие и подбор без менеджера';

    public function handle(OwnGarage $own): int
    {
        $apply = (bool) $this->option('apply');
        $deals = Deal::active()->whereNull('buyer_id')->whereNotNull('garage_payer')->with('offer')->orderBy('id')->get()
            ->filter(fn (Deal $d) => OwnGarage::applies($d));
        foreach ($deals as $deal) {
            $position = $deal->offer?->position(Track::Sale);
            if (! $position) {
                continue;
            }
            $was = $position->waitsFor();
            $exit = OwnGarage::exitOf($position->stage, $deal);
            $plan = array_filter([
                $was === WaitsFor::Manager ? 'ход наш' : null,
                $exit ? '«'.$exit->label.'» → «'.$exit->to?->name.'»' : null,
            ]);
            $this->line($deal->id.' '.$deal->offer->number.' «'.$position->stage->name.'» ход '.$was->value.($plan ? ': '.implode(', ', $plan) : ''));
            if (! $apply) {
                continue;
            }
            if ($was === WaitsFor::Manager) {
                $position->forceFill(['waits_for' => null])->save();
            }
            // Прошли шаг — следующий мог тоже не ждать (подбор и проверка подряд): вход сам проведёт дальше (`OwnGarage::entered`).
            $exit && $own->pass($deal->offer, $position->stage, $deal);
        }

        return self::SUCCESS;
    }
}
