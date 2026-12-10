<?php

namespace App\Billing\Console;

use App\Billing\ClosingDoc;
use App\Billing\DocNumbers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Разово при переходе на единую базу номеров (10.12.2026): места страховых по порядку владельца (`--slots=p2:park,p77:prime,…` —
 * Альфа Москва -01, Альфа СПб -02, СОГАЗ -03…) и номера всем документам месяца, что ещё не ушли (владелец: «те, которые пока
 * только на согласовании, тоже на 1 число»), — по месяцам, в порядке мест. Ушедшие и подписанные — как есть. Без `--apply` —
 * список.
 */
final class DocNumbersBackfill extends Command
{
    protected $signature = 'billing:doc-numbers {--slots= : группы через запятую по местам} {--apply}';

    protected $description = 'Места страховых и номера неотправленных документов месяца';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        // Без `--apply` — тот же проход в транзакции и откат: в списке ровно те номера, что встанут.
        DB::beginTransaction();
        try {
            foreach (array_values(array_filter(array_map('trim', explode(',', (string) $this->option('slots'))))) as $i => $group) {
                $have = DocNumbers::slot($group);
                $this->line('место '.($have ?? (DB::table('doc_slots')->where('slot', $i + 1)->exists() ? DocNumbers::lastSlot() + 1 : $i + 1)).': '.MonthNumbers::title($group).' ('.$group.')'.($have ? ', уже было' : ''));
                if (! $have) {
                    // Место по списку занято другой группой (повторный запуск с другим порядком) — в конец, а не ошибка уникальности.
                    $slot = DB::table('doc_slots')->where('slot', $i + 1)->exists() ? DocNumbers::lastSlot() + 1 : $i + 1;
                    DB::table('doc_slots')->insert(['group' => $group, 'slot' => $slot, 'title' => MonthNumbers::title($group), 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $current = now()->startOfMonth();
            $docs = ClosingDoc::window(120)->flatten(1)
                ->filter(fn (ClosingDoc $d) => $d->live() && $d->group && DocNumbers::slotted($d->group) && $d->month->lt($current))
                ->sortBy(fn (ClosingDoc $d) => [$d->month->format('Y-m'), DocNumbers::slot($d->group) ?? PHP_INT_MAX, $d->name])->values();
            foreach ($docs as $d) {
                $this->line(MonthNumbers::reserve($d->month, $d->group));
            }
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $this->info($docs->count().' документов'.($apply ? ' — номера закреплены' : ' — без --apply ничего не меняю'));

        return self::SUCCESS;
    }
}
