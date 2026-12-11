<?php

namespace App\Offers\Console;

use App\Garage\CarState;
use App\Garage\GaragePayer;
use App\Offers\Actions\Give;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Track;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Гаражные менеджеров «платим мы» — на «покупатель потом» (03.12.2026, владелец по Camry 2611304926: «все гаражные сделки, где
 * указан менеджер, а плательщик якобы мы, — неправда, форма была сделана неверно»; окно «Принять» ставило «Мы» само). Плательщик —
 * `Manager` с `buyer_later` (`Deal::buyerLater`): покупателя и цену назовут потом, вознаграждение — руками. Ветка маршрута: до
 * развилки — ничего; на «Согласии менеджера» — тот же шаг тихо (кнопки своей ветки); на гаражной ветке, пока поставщику не платили,
 * — на согласие (`Give::handOver`). Где мы уже платили или деньги были — только в список, разбирают руками. Без уведомлений.
 * Прежние «платит менеджер» с ДКП собственника и «страховой напрямую» (05.12.2026, владелец по Geely Coolray, сделка 578: «почему я не
 * могу указать покупателя», «не могу вписать цену продажи») — туда же, пока доли нет: покупатель там всегда сам менеджер, цены
 * продажи в CRM нет. Прежние ПРАЙМ «платит менеджер» — нет: у них счёт ПРАЙМ на закупочную.
 */
final class GarageBuyerLaterCommand extends Command
{
    protected $signature = 'deals:garage-buyer-later {--apply} {--by= : кто переносит (id сотрудника), для «Истории»} {--only= : номера сделок через запятую}';

    protected $description = 'Гаражные менеджеров «платим мы» — на «покупатель и цена потом»';

    public function handle(EnterStage $enter, Give $give, SyncDealInvoices $sync): int
    {
        $apply = (bool) $this->option('apply');
        $by = User::find($this->option('by'));
        if ($apply && ! $by) {
            $this->error('--by=<id сотрудника>');

            return self::FAILURE;
        }
        $only = array_filter(array_map('intval', explode(',', (string) $this->option('only'))));
        $deals = Deal::active()->whereNotNull('buyer_id')
            ->where(fn ($q) => $q->where('garage_payer', GaragePayer::Us)->orWhere(fn ($q) => $q->where('garage_payer', GaragePayer::Manager)
                ->where('buyer_later', false)->whereIn('scheme', [DealScheme::OwnerDkp, DealScheme::Insurer])))
            ->when($only, fn ($q) => $q->whereIn('id', $only))
            ->with(['offer.vendor', 'buyer', 'garageCar'])->orderBy('id')->get()
            ->reject(fn (Deal $d) => $d->isCommission() || $d->buyer?->holdsAsBuyer());
        foreach ($deals as $deal) {
            $offer = $deal->offer;
            $stage = $offer->position(Track::Sale)?->stage;
            $car = $deal->garageCar;
            $line = $offer->number.' сделка '.$deal->id.' '.$offer->title().' | '.($offer->vendor?->name ?? '—').' | '.$deal->buyer?->shortName()
                .' | '.($stage?->name ?? '—').' | гараж '.($car?->state?->label() ?? '—');
            $why = match (true) {
                $deal->garage_payer === GaragePayer::Manager && $deal->share !== null => 'доля вписана',
                $deal->supplier_paid_at !== null || $deal->prepaid_at !== null => 'поставщику уже платили',
                $deal->credited() > 0 => 'по сделке пришли деньги',
                $deal->issuedInvoices()->where('state', '!=', \App\Billing\InvoiceState::Void)->exists() => 'есть наш счёт',
                $car && ($car->invoice_id !== null || in_array($car->state, [CarState::Sold, CarState::Settled], true)) => 'машина продана или расчёт выставлен',
                $offer->deal()->value('id') !== $deal->id => 'у машины другая идущая сделка',
                default => null,
            };
            if ($why) {
                $this->warn('разобрать руками ('.$why.'): '.$line);

                continue;
            }
            $garageStep = $stage && (str_ends_with($stage->name, ', в гараж') || str_contains(mb_strtolower($stage->name), 'документы на нас'));
            $consent = $stage?->asksConsent();
            $this->info(($apply ? 'перевёл' : 'переведу').': '.$line.($garageStep ? ' → на согласие менеджера' : ($consent ? ' → согласие заново' : '')));
            if (! $apply) {
                continue;
            }
            DB::transaction(function () use ($deal, $offer, $stage, $car, $garageStep, $consent, $enter, $give, $sync, $by) {
                $was = clone $deal;
                $deal->update(['garage_payer' => GaragePayer::Manager, 'buyer_later' => true, 'share' => null]);
                $car?->log($by, ['do' => 'holder', 'payer' => GaragePayer::Manager->value, 'later' => true,
                    'note' => $was->garage_payer === GaragePayer::Us
                    ? 'Поставщику платит покупатель, которого назовут потом (окно «Принять» ставило «Мы» само)'
                    : 'Покупателя и цену продажи назовут потом, вознаграждение вписано руками (прежняя схема «платит менеджер с долей»)']);
                $deal = $deal->fresh(['offer']);
                if ($garageStep) {
                    $give->handOver($offer->fresh(), $was, $deal, $by);
                } elseif ($consent) {
                    $enter($offer->fresh(), $stage, $by, ['quiet' => true, 'label' => 'Платит покупатель, его назовут потом']);
                }
                $sync($deal->fresh(), $by);
            });
        }
        $apply || $this->line('Прогон без записи: --apply --by=<id>, чтобы перевести');

        return self::SUCCESS;
    }
}
