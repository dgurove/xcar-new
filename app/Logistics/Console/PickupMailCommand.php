<?php

namespace App\Logistics\Console;

use App\Logistics\PickupMail;
use App\Logistics\Transport;
use App\Mail\Direction;
use App\Mail\Message;
use App\Offers\InsurerReplies;
use Illuminate\Console\Command;

/**
 * Разово (01.12.2026): письма поставщика о вывозе, что пришли до `Logistics\PickupMail` (Совкомбанк «ждёт звонка» по 696962),
 * — отметить их открытые вывозы делом «Поставщик написал», без пуша. Без `--apply` — только список.
 */
final class PickupMailCommand extends Command
{
    protected $signature = 'logistics:pickup-mail {--days=14 : за сколько дней письма} {--apply : отметить, без него — только список}';

    protected $description = 'Отметить вывозы по прошлым письмам поставщика о вывозе';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];
        Message::where('direction', Direction::In)->where('date_at', '>', now()->subDays((int) $this->option('days')))
            ->whereHas('thread', fn ($q) => $q->whereNotNull('offer_id'))->with(['thread.offer', 'account'])->orderBy('date_at')
            ->chunk(200, function ($messages) use ($apply, &$rows) {
                foreach ($messages as $m) {
                    $offer = $m->thread->offer;
                    if (! $offer || ! PickupMail::concerns($m) || ! ($t = Transport::openFor($offer)) || ! in_array($t->state, Transport::WROTE_STATES, true)
                        || ($t->created_at && $m->date_at?->lte($t->created_at->copy()->addMinutes(10)))) {
                        continue;
                    }
                    if ($apply) {
                        PickupMail::onLetter($offer, $m, quiet: true);
                    }
                    $rows[$offer->number] = [$offer->number, $t->id, $m->date_at?->format('d.m H:i'), mb_substr(InsurerReplies::words($m), 0, 70)];
                }
            });
        $this->table(['№', 'Вывоз', 'Письмо', 'Слова'], array_values($rows));
        $this->info(($apply ? 'Отмечено' : 'Будет отмечено').': '.count($rows));

        return self::SUCCESS;
    }
}
