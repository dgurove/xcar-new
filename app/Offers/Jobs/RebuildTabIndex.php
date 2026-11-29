<?php

namespace App\Offers\Jobs;

use App\Offers\TabIndex;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Пересчитать раскладку вкладок (`TabIndex`) после события. Одна ждущая задача на сервер: пачка событий за 5 с — один
 * пересчёт; события во время пересчёта ставят следующую.
 */
final class RebuildTabIndex implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 2;

    public int $uniqueFor = 120;

    public function __construct(public float $since)
    {
        $this->onConnection('database')->onQueue('default')->delay(now()->addSeconds(5))->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'tab-index';
    }

    public function handle(): void
    {
        TabIndex::rebuild($this->since);
    }
}
