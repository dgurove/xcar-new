<?php

namespace App\Offers\Console;

use App\Billing\Robot;
use App\Offers\OfferEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Прошлые автоматические записи «Истории» — на системного «XCAR» (21.12.2026, владелец: «в истории пишется моё имя, якобы я это вручную
 * сделал»). До переезда робот был первым админом — владельцем, поэтому берём только записи, где автомат виден по самим словам: правка НДС
 * «НДС поставщика по …», шаг «…, по письму поставщика dd.mm», выписка («из выписки», «по выписке»); и то, что записано той же секундой по
 * той же машине от того же имени (место машины, «Счёт №…: НДС …», шаг после поступления). Без `--apply` — сколько и каких.
 */
final class AutoAuthorCommand extends Command
{
    protected $signature = 'history:auto-author {--apply}';

    protected $description = 'Автоматические записи «Истории» под именем владельца — на системного XCAR';

    private const SEED = "(payload->>'why' ilike 'НДС поставщика по%' or payload->>'label' ilike '%по письму поставщика%'
        or payload->>'text' ~* '(из выписки|по выписке|по VIN из выписки)')";

    public function handle(): int
    {
        $system = Robot::user();
        $legacy = Robot::legacy();
        if (! $system->isSystem() || $legacy->is($system)) {
            $this->error('Системного пользователя нет — сначала миграции');

            return self::FAILURE;
        }
        $seeds = OfferEvent::query()->where('user_id', $legacy->id)->whereRaw(self::SEED)->get(['id', 'offer_id', 'created_at']);
        $ids = $seeds->pluck('id')->all();
        foreach ($seeds->groupBy('offer_id') as $offerId => $events) {
            $seconds = $events->map(fn ($e) => $e->created_at->format('Y-m-d H:i:s'))->unique()->values()->all();
            $ids = [...$ids, ...OfferEvent::query()->where('offer_id', $offerId)->where('user_id', $legacy->id)
                ->whereIn(DB::raw("to_char(created_at, 'YYYY-MM-DD HH24:MI:SS')"), $seconds)->pluck('id')->all()];
        }
        $ids = array_values(array_unique($ids));
        $kinds = OfferEvent::query()->whereIn('id', $ids)->get()
            ->groupBy(fn ($e) => $e->type->value.' '.mb_substr((string) ($e->payload['why'] ?? $e->payload['label'] ?? $e->payload['text'] ?? ''), 0, 40))
            ->map->count()->sortDesc();
        $this->table(['Запись', 'Сколько'], $kinds->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->info(count($ids).' записей'.($this->option('apply') ? ' переписано на «XCAR»' : ', ничего не записано (--apply — записать)'));
        if ($this->option('apply') && $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                OfferEvent::query()->whereIn('id', $chunk)->update(['user_id' => $system->id]);
            }
        }

        return self::SUCCESS;
    }
}
