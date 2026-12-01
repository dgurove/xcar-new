<?php

namespace App\Offers\Console;

use App\Offers\Actions\SellToOutsideBuyer;
use App\Offers\AuctionWinner;
use App\Offers\Offer;
use App\Offers\OfferState;
use Illuminate\Console\Command;

/**
 * Разово (01.12.2026, владелец: «аукцион — лишь свойство сделки»): черновики, переданные на аукцион до того, как передача стала
 * заводить сделку, — сделка через поставщика без покупателя на шаге «Запрос покупателя у поставщика» (`SellToOutsideBuyer::open`).
 * Без `--apply` — списком; `--only=` — номера убытка через запятую.
 */
class AuctionDealsCommand extends Command
{
    protected $signature = 'offers:auction-deals {--apply} {--only=}';

    protected $description = 'Завести сделки черновикам, переданным на аукцион';

    public function handle(SellToOutsideBuyer $sell): int
    {
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));
        $offers = Offer::where('state', OfferState::Draft)->whereNotNull('auction_at')->with(['vendor', 'car'])->orderBy('auction_at')->get()
            ->filter(fn (Offer $o) => ! $only || in_array($o->claim_ref, $only, true));
        $n = 0;
        foreach ($offers as $offer) {
            if (! SellToOutsideBuyer::allows($offer) || ! SellToOutsideBuyer::askStage($offer)) {
                $this->line("— {$offer->claim_ref} {$offer->title()}: нельзя (вендор не по комиссии, сделка или гараж уже есть)");

                continue;
            }
            $winner = AuctionWinner::of($offer);
            $this->line("{$offer->claim_ref} {$offer->title()}: на аукционе с {$offer->auction_at->format('d.m')}, закупочная "
                .($offer->floor_price ? number_format((int) $offer->floor_price, 0, '', ' ') : 'нет').($winner ? ", победитель {$winner->email}" : ''));
            if ($this->option('apply')) {
                $sell->open($offer, null);
            }
            $n++;
        }
        $this->info(($this->option('apply') ? 'Завели: ' : 'Заведём: ').$n);

        return self::SUCCESS;
    }
}
