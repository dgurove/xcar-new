<?php

namespace App\Offers\Console;

use App\Billing\Robot;
use App\Offers\Binding;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\SaleTerm;
use App\Offers\Slots;
use App\Support\Ago;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Разово (21.12.2026, владелец: «раз он публикует на 3 дня — пусть на 3 дня», «не „без срока“, а 2 недели»): открытые машины без
 * срока приёма (с 06.12 так продавалась Альфа на нашей стоянке) получают срок. Выставленные сегодня — 3 дня с выхода
 * (`SaleTerm::publishAt`), остальные — 2 недели от сегодня (`SaleTerm::PARK_DAYS`), не позже срока обязывающего. Запись срока и
 * строка «Истории» от «XCAR», без уведомлений. Без `--apply` — список.
 */
final class EndlessTermCommand extends Command
{
    protected $signature = 'offers:endless-term {--apply}';

    protected $description = 'Открытым без срока приёма — 3 дня с сегодняшнего выхода или 2 недели';

    public function handle(): int
    {
        $offers = Offer::with('vendor')->where('state', OfferState::Open)->whereNull('bids_close_at')->orderBy('published_at')->get();
        $robot = Robot::user();
        foreach ($offers as $offer) {
            $today = $offer->published_at?->isToday();
            $until = $today ? SaleTerm::publishAt($offer, $offer->published_at) : Binding::clampClose($offer, Slots::closeFor(now(), SaleTerm::PARK_DAYS));
            $this->line($offer->number.' '.$offer->titleWithYear().' | вышла '.($offer->published_at?->format('d.m H:i') ?? '—').' → до '.$until->format('d.m H:i').($today ? ' (3 дня)' : ' (2 недели)'));
            if ($this->option('apply') && $until->isFuture()) {
                Offer::whereKey($offer->id)->update(['bids_close_at' => $until]);
                $offer->log(OfferEventType::Note, $robot, ['text' => 'Срок приёма: до '.Ago::day($until, true)]);
            }
        }
        $this->info($offers->count().' без срока'.($this->option('apply') ? ', срок записан' : ' (--apply — записать)'));

        return self::SUCCESS;
    }
}
