<?php

namespace App\Logistics\Console;

use App\Logistics\Actions\Cancel;
use App\Logistics\Actions\OpenPickup;
use App\Logistics\Channel;
use App\Logistics\Transport;
use App\Logistics\TransportState;
use App\Offers\Offer;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Чистка завалов логистики (01.12.2026, владелец: «масштабно доделать логистику»; на проде «Без исполнителя» 124 вывоза, 86 —
 * дольше двух недель, «Забирает менеджер» 146, 86 — дольше двух недель; списку не верят). Без `--apply` — только отчёт:
 * - вывоз не нужен (`OpenPickup::blocker`: продажа закрыта, ТС на нашей парковке или уже не у владельца) — с `--apply`
 *   отменяется с этой причиной, пачкой (`Cancel`, без уведомлений по каждому);
 * - «Забирает менеджер» дольше 14 дней — только список: решает владелец;
 * - адрес осмотра — ссылка на вложение («о вложении к данному письму») — с `--apply` стирается.
 */
final class TidyCommand extends Command
{
    protected $signature = 'logistics:tidy {--apply : отменить ненужные вывозы и стереть мусорные адреса, без него — только отчёт}';

    protected $description = 'Отчёт и чистка зависших вывозов';

    public function handle(Cancel $cancel): int
    {
        $apply = (bool) $this->option('apply');
        $open = Transport::query()->where('transports.origin', 'sale')->where('transports.kind', 'pickup')->where('transports.current', true)
            ->whereIn('transports.state', array_map(fn ($s) => $s->value, TransportState::OPEN))
            ->with(['car', 'executor'])->orderBy('id')->get();

        // 1. Вывоз не нужен.
        $needless = $open->map(fn (Transport $t) => [$t, $t->saleOffer()])
            ->filter(fn ($p) => $p[1] && OpenPickup::blocker($p[1]))
            ->map(fn ($p) => ['t' => $p[0], 'offer' => $p[1], 'why' => OpenPickup::blocker($p[1])]);
        $this->info('Вывоз не нужен: '.$needless->count());
        $this->table(['Вывоз', 'Машина', '№', 'Шаг', 'С', 'Почему'], $needless->groupBy('why')->flatMap(fn (Collection $rows) => $rows)->map(fn ($r) => [
            $r['t']->id, $r['t']->title(), $r['offer']->number, $r['t']->state->label(), $r['t']->created_at?->format('d.m'), $r['why'],
        ])->all());
        $byWhy = $needless->countBy('why');
        foreach ($byWhy as $why => $n) {
            $this->line("  {$why}: {$n}");
        }

        // 2. «Забирает менеджер» дольше двух недель.
        $stale = $open->filter(fn (Transport $t) => $t->channel === Channel::Manager && ($t->assigned_at ?? $t->created_at)?->lt(now()->subDays(14)))
            ->reject(fn (Transport $t) => $needless->contains(fn ($r) => $r['t']->id === $t->id));
        $this->info('Забирает менеджер дольше 14 дней: '.$stale->count());
        $this->table(['Вывоз', 'Машина', '№', 'Менеджер', 'С', 'Этап сделки'], $stale->map(fn (Transport $t) => [
            $t->id, $t->title(), $t->saleOffer()?->number, $t->executor?->name, ($t->assigned_at ?? $t->created_at)?->format('d.m'),
            $t->saleOffer()?->position()?->stage?->name,
        ])->values()->all());

        // 3. Мусорный адрес осмотра.
        $junk = Offer::query()->whereNotNull('inspection_address')->whereRaw("inspection_address ~* '(письм|вложени|приложени)'")->get(['id', 'number', 'inspection_address']);
        $this->info('Адрес осмотра — ссылка на вложение: '.$junk->count());
        $junk->take(20)->each(fn (Offer $o) => $this->line("  {$o->number}: {$o->inspection_address}"));

        if (! $apply) {
            $this->comment('Отчёт. Отменить ненужные и стереть адреса — с --apply');

            return self::SUCCESS;
        }
        $done = 0;
        foreach ($needless as $r) {
            try {
                $cancel($r['t'], null, $r['why'], system: true, batch: true);
                $done++;
            } catch (\Throwable $e) {
                $this->warn("  {$r['t']->id}: ".$e->getMessage());
            }
        }
        Offer::whereIn('id', $junk->pluck('id'))->update(['inspection_address' => null]);
        $this->info("Отменено вывозов: {$done}, адресов стёрто: {$junk->count()}");

        return self::SUCCESS;
    }
}
