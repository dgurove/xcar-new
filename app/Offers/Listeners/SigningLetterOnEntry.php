<?php

namespace App\Offers\Listeners;

use App\Offers\Jobs\SendSigningLetter;
use App\Offers\Signing;
use App\Workflow\Events\StageEntered;
use App\Workflow\Track;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Вход вперёд на «Запись на подписание» (01.12.2026, `Actions\SendSigningLetter`): письмо поставщику — само, заданием после
 * коммита (вход, ответ менеджера и письмо — разные транзакции и почта). Откат («Отменить шаг») — нет: шаг возвращается, каким был.
 */
final class SigningLetterOnEntry
{
    public function subscribe(Dispatcher $events): array
    {
        return [StageEntered::class => 'entered'];
    }

    public function entered(StageEntered $e): void
    {
        if ($e->track !== Track::Sale || ! $e->exit || $e->back || ! Signing::confirmable($e->to->loadMissing('exits'))) {
            return;
        }
        $deal = $e->deal ?? $e->offer->deal()->first();
        if (! $deal?->isActive()) {
            return;
        }
        $id = $deal->id;
        $stage = $e->to->id;
        DB::afterCommit(fn () => SendSigningLetter::dispatch($id, $stage));
    }
}
