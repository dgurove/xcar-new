<?php

namespace App\Offers\Listeners;

use App\Offers\Actions\MarkContractSigned;
use App\Workflow\Events\StageEntered;
use App\Workflow\Track;
use Illuminate\Events\Dispatcher;

/**
 * Сделка дошла до шагов подписания, а ТС уже выдали покупателю (28.12.2026, 0790/046/09216/26: выдали 01.12, а 24.12 менеджера
 * спросили «в какой день покупатель сможет подписать договор», он ответил «уже давно подписано»): шаги проходятся сразу
 * (`MarkContractSigned::byRelease`). Только входом вперёд: вернули шаг руками — стоит. Первым из слушателей входа: запись и вопрос о
 * дне (`SkipSigningBooking`, `ApplySigningWish`, `Notify`) уже ни к чему.
 */
final class SignedOnRelease
{
    public function subscribe(Dispatcher $events): array
    {
        return [StageEntered::class => 'entered'];
    }

    public function entered(StageEntered $e): void
    {
        $deal = $e->deal ?? $e->offer->deal;
        if ($e->back || ! $e->exit || $e->track !== Track::Sale || ! $deal?->isActive() || ! $e->to->aboutContract()) {
            return;
        }
        if ($e->offer->fresh()->position(Track::Sale)?->stage_id !== $e->to->id) {
            return;
        }
        MarkContractSigned::byRelease($deal->fresh());
    }
}
