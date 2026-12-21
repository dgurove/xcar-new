<?php

namespace App\Offers\Console;

use App\Billing\Robot;
use App\Offers\Actions\UpdateOffer;
use App\Offers\Binding;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\SaleTerm;
use App\Offers\Slots;
use App\Support\Ago;
use App\Workflow\Position;
use Illuminate\Console\Command;

/**
 * Разово (21.12.2026, владелец: «раз он публикует на 3 дня — пусть на 3 дня», «не „без срока“, а 2 недели»): открытые машины без
 * срока приёма (с 06.12 так продавалась Альфа на нашей стоянке) получают срок. Выставленные сегодня — 3 дня с выхода
 * (`SaleTerm::publishAt`), остальные — 2 недели от сегодня (`SaleTerm::PARK_DAYS`), не позже срока обязывающего. Срок — через
 * модель (шаг «Приём подтверждений» берёт его часами), маршрут — `UpdateOffer::bidsCloseChanged` (из «Выбора подтверждения» — обратно
 * в приём); строка «Истории» от «XCAR», без уведомлений. Первый прогон 21.12 писал срок мимо модели, и шаги остались без срока —
 * машины, где срок приёма есть, а шаг с ним не сходится, команда чинит тем же путём. Без `--apply` — список, `--only=` — номера.
 */
final class EndlessTermCommand extends Command
{
    protected $signature = 'offers:endless-term {--apply} {--only=}';

    protected $description = 'Открытым без срока приёма — 3 дня с сегодняшнего выхода или 2 недели; шаг — по сроку';

    public function handle(): int
    {
        $only = array_filter(explode(',', (string) $this->option('only')));
        $offers = Offer::with('vendor')->where('state', OfferState::Open)
            ->when($only, fn ($q) => $q->whereIn('number', $only))
            ->where(fn ($q) => $q->whereNull('bids_close_at')->orWhere(fn ($q) => $q->where('bids_close_at', '>', now())
                ->whereHas('positions', fn ($p) => $p->where('track', 'sale')->where(fn ($p) => $p->whereNull('deadline_at')->orWhereColumn('deadline_at', '!=', 'offers.bids_close_at')))))
            ->orderBy('published_at')->get();
        $robot = Robot::user();
        [$set, $steps, $skipped] = [0, 0, 0];
        foreach ($offers as $offer) {
            $endless = $offer->bids_close_at === null;
            $today = $offer->published_at?->isToday();
            $until = ! $endless ? $offer->bids_close_at
                : ($today ? SaleTerm::publishAt($offer, $offer->published_at) : Binding::clampClose($offer, Slots::closeFor(now(), SaleTerm::PARK_DAYS)));
            $step = Position::where('offer_id', $offer->id)->where('track', 'sale')->with('stage')->first();
            $this->line($offer->number.' '.$offer->titleWithYear().' | '.($endless ? 'без срока → до '.$until->format('d.m H:i').($today ? ' (3 дня)' : ' (2 недели)') : 'шаг «'.($step?->stage?->name ?? '—').'» '.($step?->deadline_at?->format('d.m H:i') ?? 'без срока').' → по сроку приёма '.$until->format('d.m H:i')));
            if (! $until->isFuture()) {
                $this->warn('  пропущено: срок обязывающего прошёл');
                $skipped++;

                continue;
            }
            if (! $this->option('apply')) {
                continue;
            }
            if ($endless) {
                $offer->forceFill(['bids_close_at' => $until])->save();
                $offer->log(OfferEventType::Note, $robot, ['text' => 'Срок приёма: до '.Ago::day($until, true)]);
                $set++;
            }
            UpdateOffer::bidsCloseChanged($offer->refresh(), $robot);
            $steps++;
        }
        $this->info($offers->count().' машин'.($this->option('apply') ? ': срок записан '.$set.', шаг по сроку '.$steps : ' (--apply — записать)').($skipped ? ', пропущено '.$skipped : ''));

        return self::SUCCESS;
    }
}
