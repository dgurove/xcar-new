<?php

namespace App\Offers\Jobs;

use App\Offers\Actions\SendSigningLetter as Send;
use App\Offers\Deal;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Письмо записи на подписание — после входа в шаг (`Listeners\SigningLetterOnEntry`, `Actions\SendSigningLetter`). */
final class SendSigningLetter implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $deal, public int $stage) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(Send $send): void
    {
        ($deal = Deal::find($this->deal)) && $send($deal, $this->stage);
    }
}
