<?php

namespace App\Billing\Console;

use App\Billing\Closing;
use App\Billing\ClosingDoc;
use App\Billing\ClosingText;
use App\Mail\Direction;
use App\Mail\Message;
use Illuminate\Console\Command;

/**
 * Разово: документам месяца, что уже уходили на сверку без номера (с 04.12.2026), — номер и дата 1-го числа следующего месяца
 * (`ClosingText::reserve`, 10.12.2026), по порядку первой сверки. Без `--apply` — список.
 */
final class ReviewNumbers extends Command
{
    protected $signature = 'billing:review-numbers {--apply}';

    protected $description = 'Закрепить номер за документами месяца, ушедшими на сверку';

    public function handle(): int
    {
        $first = Message::query()->where('mail_messages.direction', Direction::Out)
            ->join('mail_threads', 'mail_threads.id', '=', 'mail_messages.thread_id')->whereNotNull('mail_threads.closing_key')
            ->groupBy('mail_threads.closing_key')->selectRaw('mail_threads.closing_key as k, min(mail_messages.created_at) as at')
            ->pluck('at', 'k');
        $docs = ClosingDoc::window(120)->flatten(1)
            ->filter(fn (ClosingDoc $d) => $d->live() && $d->group && isset($first[$d->talkKey()]))
            ->reject(fn (ClosingDoc $d) => filled(ClosingText::for($d->month, $d->group)?->act_no))
            ->sortBy(fn (ClosingDoc $d) => (string) $first[$d->talkKey()])->values();
        foreach ($docs as $d) {
            $line = $d->month->translatedFormat('F Y').', '.$d->name.', '.$d->what.', сверка '.substr((string) $first[$d->talkKey()], 0, 10);
            if ($this->option('apply') && ($draft = Closing::draft($d->month, $d->group, null))) {
                $t = ClosingText::reserve($d->month, $d->group, $draft->seller);
                $line .= ' → № '.$t->act_no.' от '.$t->act_at->format('d.m.Y');
            }
            $this->line($line);
        }
        $this->info($docs->count().($this->option('apply') ? ' — закреплено' : ' — без --apply ничего не меняю'));

        return self::SUCCESS;
    }
}
