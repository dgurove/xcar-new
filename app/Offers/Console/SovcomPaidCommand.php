<?php

namespace App\Offers\Console;

use App\Offers\Actions\ShowContactFromLetter;
use App\Offers\Deal;
use App\Offers\SovcomPaid;
use App\Vendors\DealFormat;
use Illuminate\Console\Command;

/**
 * Поставщик по комиссии (Совкомбанк, 30.11.2026): деньги пришли — ТС забрали и договор подписан (`SovcomPaid`), контакт из письма —
 * менеджеру сам (`ShowContactFromLetter`). Разово по прошлому и раз в час подстраховкой (`routes/console.php`). Без `--apply` —
 * только список: что будет сделано по каждой сделке.
 */
class SovcomPaidCommand extends Command
{
    protected $signature = 'deals:sovcom-paid {--apply}';

    protected $description = 'Совкомбанк: деньги пришли — забрали и подписали; контакт из письма — менеджеру';

    public function handle(SovcomPaid $paid, ShowContactFromLetter $contact): int
    {
        $apply = (bool) $this->option('apply');
        $count = 0;
        $deals = Deal::active()->whereHas('offer.vendor', fn ($q) => $q->where('deal_format', DealFormat::Commission))
            ->with(['offer.vendor', 'buyer'])->orderBy('id')->get();
        foreach ($deals as $deal) {
            $todo = SovcomPaid::plan($deal);
            [$letter, $items] = ShowContactFromLetter::pick($deal);
            if ($letter) {
                $todo[] = 'контакт менеджеру: '.collect($items)->pluck('value')->implode(', ');
            }
            if ($todo === []) {
                continue;
            }
            $count++;
            $this->line(implode(' | ', array_filter([$deal->offer->number, $deal->offer->claim_ref, $deal->offer->title(), $deal->buyer?->shortName(), implode('; ', $todo)])));
            if ($apply) {
                $paid($deal);
                $letter && $contact($deal->fresh(['offer.vendor']), $letter);
            }
        }
        $this->info(($apply ? 'Сделано по сделкам: ' : 'Будет сделано по сделкам: ').$count);

        return self::SUCCESS;
    }
}
