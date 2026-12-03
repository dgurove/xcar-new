<?php

namespace App\Offers\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Сверка указателя машины (`offers.deal_id`) с фактами сделок: указатель на сорванную снимается, идущей, кому его не
 * поставили, ставится. Состояние сделки — только факты (`closed_at`, `cancelled_at`, `parallel`); прежняя колонка
 * `deals.state` снята 04.12.2026 (`drop_deals_state`) — сверку по ней (`--apply` верил колонке и оживил бы отменённую
 * сделку второй идущей той же машины) убрали вместе с ней. Безопасно гонять сколько угодно. Без `--apply` — только числа.
 */
class DealReconcileCommand extends Command
{
    protected $signature = 'deals:reconcile {--apply}';

    protected $description = 'Сверить указатели машин (offers.deal_id) с фактами сделок';

    public function handle(): int
    {
        $fixes = [
            'указатель на сорванную снят' => 'update offers o set deal_id = null from deals d where d.id = o.deal_id and d.cancelled_at is not null',
            'указатель на идущую' => 'update offers o set deal_id = d.id from deals d where d.offer_id = o.id and d.closed_at is null and not d.parallel
                and o.deal_id is distinct from d.id',
        ];
        $apply = (bool) $this->option('apply');
        DB::transaction(function () use ($fixes, $apply) {
            foreach ($fixes as $what => $sql) {
                $n = $apply ? DB::affectingStatement($sql) : $this->count($sql);
                $this->line(($apply ? 'исправлено' : 'к исправлению').": {$what} — {$n}");
            }
        });

        return self::SUCCESS;
    }

    /** Сколько строк задел бы `update` — тем же условием в `select` внутри отменённой транзакции. */
    private function count(string $sql): int
    {
        DB::beginTransaction();
        try {
            return DB::affectingStatement($sql);
        } finally {
            DB::rollBack();
        }
    }
}
