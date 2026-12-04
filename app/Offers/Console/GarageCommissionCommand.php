<?php

namespace App\Offers\Console;

use App\Garage\CarState;
use App\Garage\GaragePayer;
use App\Users\User;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Actions\UpdateDealMoney;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Track;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Гаражные комиссионного поставщика «платим мы» — с гаражной ветки на ветку покупателя (28.11.2026, владелец по BMW
 * 120742/2026: «оплата поставщику только после оплаты покупателя»). Шаг «Оплата поставщику, в гараж» (или «Документы на нас»,
 * пока поставщику не платили) → «Оплата счёта» тихо; у проданной цена сделки — из цены продажи, как при «Продано»
 * (`MarkGarageSold`). Расчёт по машине закрыт — не трогаем, только в список.
 */
final class GarageCommissionCommand extends Command
{
    protected $signature = 'deals:garage-commission {--apply} {--by= : кто переносит (id сотрудника), для «Истории»} {--clear-paid=* : номера сделок, у которых снять случайную отметку «Поставщику оплачено»}';

    protected $description = 'Гаражные Совкомбанка «платим мы» — на оплату счёта покупателем';

    public function handle(EnterStage $enter, SyncDealInvoices $sync, UpdateDealMoney $money): int
    {
        $apply = (bool) $this->option('apply');
        $by = User::find($this->option('by'));
        if ($apply && ! $by) {
            $this->error('--by=<id сотрудника>');

            return self::FAILURE;
        }
        $clear = array_map('intval', (array) $this->option('clear-paid'));
        $deals = Deal::active()->where('garage_payer', GaragePayer::Us)->with(['offer.vendor', 'garageCar'])->get()
            ->filter(fn (Deal $d) => $d->isCommission());
        foreach ($deals as $deal) {
            $offer = $deal->offer;
            $position = $offer->position(Track::Sale);
            $stage = $position?->stage;
            $car = $deal->garageCar;
            $line = $offer->number.' deal '.$deal->id.' '.$offer->title().' | '.($stage?->name ?? '—').' | гараж '.($car?->state?->value ?? '—')
                .($deal->buyer_id ? ' | менеджер '.$deal->buyer?->shortName() : ' | под себя').($deal->supplier_paid_at ? ' | поставщику оплачено '.$deal->supplier_paid_at : '');
            if (! $stage || ! str_ends_with($stage->name, ', в гараж')) {
                $this->line('пропуск (не гаражный шаг): '.$line);

                continue;
            }
            if ($car?->state === CarState::Settled) {
                $this->warn('расчёт закрыт, не трогаю: '.$line);

                continue;
            }
            if ($deal->supplier_paid_at && ! in_array($deal->id, $clear, true)) {
                $this->warn('поставщику уже оплачено, не трогаю: '.$line);

                continue;
            }
            $to = $stage->workflow->stages()->where('workflow_stages.name', 'Оплата счёта')->first();
            if (! $to) {
                $this->error('нет «Оплаты счёта» в маршруте: '.$line);

                continue;
            }
            $sold = $car?->isSold() && $car->sold_price && $deal->amount === null;
            $this->info(($apply ? 'перенёс' : 'перенесу').': '.$line.($sold ? ' | цена '.$car->sold_price : ''));
            if (! $apply) {
                continue;
            }
            DB::transaction(function () use ($deal, $offer, $to, $enter, $sync, $money, $car, $sold, $clear, $by) {
                if (in_array($deal->id, $clear, true)) {
                    $deal->forceFill(['supplier_paid_at' => null])->save();
                }
                $enter($offer, $to, $by, ['quiet' => true, 'label' => 'Оплата поставщику — после оплаты покупателя']);
                $deal = $deal->fresh();
                if ($sold) {
                    // Перенос считает долю навара — вознаграждение в сумме (04.12.2026, `Deal::rewardOnTop`; умолчание гаража Совкомбанка — сверху).
                    $deal->update(['amount' => (int) $car->sold_price, 'reward_on_top' => false]);
                    DealContract::for($deal)->update(['price' => DealContract::priceFor($deal->fresh())]);
                    $deal = $deal->fresh();
                    $fee = $deal->suggestedCommission();
                    $fee !== null && $deal->moneyEditable()
                        ? $money($deal, $by, $fee, note: 'Вознаграждение '.$fee.' ₽ — перенос гаражной на оплату покупателем')
                        : $sync($deal, $by);
                }
            });
        }
        $apply || $this->line('Прогон без записи: --apply, чтобы перенести');

        return self::SUCCESS;
    }
}
