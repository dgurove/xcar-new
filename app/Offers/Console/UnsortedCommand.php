<?php

namespace App\Offers\Console;

use App\Mail\Actions\PromoteCandidate;
use App\Mail\CandidateState;
use App\Mail\Chains\ChainBuilder;
use App\Mail\Reading\ReadLetter;
use App\Mail\Threads;
use App\Offers\Actions\AutoOffer;
use Illuminate\Console\Command;

/**
 * Разово (14.12.2026): цепочки, что висели в «Из писем» CRM, — в «Неразобранное» (`AutoOffer::unsure`), машина уже в CRM — письма к
 * ней. Письма цепочки перечитываются нынешней читалкой (номер BKS Т-Страхования, Tenet → черновик 2610212509), метка «черновик
 * удалили руками» снимается: разберёт человек во вкладке. Возраст письма не в счёт. Без `--apply` только показывает.
 */
class UnsortedCommand extends Command
{
    protected $signature = 'offers:unsorted {--apply : завести, а не только показать} {--only= : номера цепочек через запятую}';

    protected $description = 'Ждущие цепочки «Из писем» CRM — в «Неразобранное» или к машине в CRM';

    public function handle(AutoOffer $auto, ReadLetter $reader, Threads $threads, ChainBuilder $chains, PromoteCandidate $promote): int
    {
        $apply = (bool) $this->option('apply');
        $only = array_filter(array_map('intval', explode(',', (string) $this->option('only'))));
        foreach ($auto->waiting(fn ($q) => $q->when($only, fn ($w) => $w->whereIn('id', $only))) as $candidate) {
            $line = "{$candidate->id} {$candidate->code} {$candidate->title()}";
            if (! $apply) {
                $why = $auto->blocker($candidate->load('messages'), true);
                $owner = $promote->existing($candidate);
                $this->line($line.': '.match (true) {
                    (bool) $owner => "письма к № {$owner->number}",
                    $why === null => 'в рабочие вкладки',
                    AutoOffer::unsure($why) || $why === 'черновик по ней удалили руками' => "в «Неразобранное» ({$why})",
                    default => "остаётся ({$why})",
                }.' (номер после перечитки может найтись)');

                continue;
            }
            foreach ($candidate->messages()->with(['account', 'attachments'])->whereNull('frozen_at')->get() as $m) {
                $reader->apply($m);
                $m->thread && $threads->refresh($m->thread);
            }
            $chains->fold($candidate->refresh());
            // Черновик по ней уже удаляли — правилам не верим, решит человек во вкладке.
            $declined = AutoOffer::wasDeclined($candidate->id);
            AutoOffer::undecline($candidate->id);
            $candidate->refresh();
            if ($candidate->state !== CandidateState::New) {
                $this->line($line.': после перечитки уже не ждёт ('.$candidate->state->value.($candidate->offer?->number ? ', № '.$candidate->offer->number : '').')');

                continue;
            }
            if ($owner = $promote->existing($candidate)) {
                $promote->attach($candidate, $owner);
                $this->line($line.": письма к № {$owner->number}");

                continue;
            }
            $offer = $auto($candidate, true, $declined ? 'черновик по ней уже удаляли' : null);
            $candidate->refresh();
            $this->line($line.': '.match (true) {
                (bool) $offer => "№ {$offer->number}".($offer->unsorted_at ? ' в «Неразобранное»' : ' в рабочие вкладки'),
                $candidate->state === CandidateState::Promoted => 'письма к № '.$candidate->offer?->number,
                default => 'остаётся: '.($auto->blocker($candidate, true) ?? 'не завелось'),
            });
        }

        return self::SUCCESS;
    }
}
