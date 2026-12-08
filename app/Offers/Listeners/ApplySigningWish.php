<?php

namespace App\Offers\Listeners;

use App\Offers\Actions\SaveSigningWish;
use App\Offers\Signing;
use App\Users\User;
use App\Workflow\Events\StageEntered;
use App\Workflow\Track;
use Illuminate\Events\Dispatcher;

/**
 * «Время подписания» проходит само, если менеджер назвал дни и время заранее, пока поставщик готовил договор (11.11.2026,
 * `SaveSigningWish`, `deals.signing_wish`): «Время согласовано» — шаг сразу на «Запись», ход наш, письмо «запишите …» — окном
 * письма (само не уходит с 08.12.2026). Названное только на сегодня и раньше не проходит (`Signing::ahead`).
 * Не после «Поставщик предложил другое время» (у сделки слоты — выбирает менеджер) и не откатом (`exit` пуст). Стоит до `Notify`: просьба
 * уже закрыта, «Ваш ход» и сообщение в чат менеджеру не уходят.
 */
final class ApplySigningWish
{
    public function subscribe(Dispatcher $events): array
    {
        return [StageEntered::class => 'entered'];
    }

    public function entered(StageEntered $e): void
    {
        $deal = $e->deal ?? $e->offer->deal;
        // Только входом вперёд (исход есть): откат «Отменить» (`StepBack`, исхода нет) не проходим — иначе он тут же отменялся
        // (11.11.2026, BMW X6: три «Отменить» подряд возвращали шаг на «Запись» в ту же секунду).
        if (! $e->exit || $e->track !== Track::Sale || ! $deal?->isActive() || $deal->signing_at || $deal->signing_slots
            || ! Signing::picks($e->to->loadMissing('exits')) || ! Signing::named($deal)) {
            return;
        }
        $offer = $e->offer->fresh();
        if ($offer->position(Track::Sale)?->stage_id !== $e->to->id) {
            return;
        }
        // Названное — сегодня или раньше (`Signing::ahead`, 08.12.2026): само не проходит, пожелание забываем — шаг спрашивает
        // менеджера заново, как будто он ничего не называл.
        if (! Signing::ahead($deal)) {
            $deal->forceFill(['signing_wish' => null])->save();

            return;
        }
        // Время назвал тот, кто сохранил пожелание (`signing_wish.by`, обычно сам менеджер), а не сотрудник, что нажал «Договор
        // готов» (24.11.2026: «Время согласовано — Виталий Зайцев за менеджера», хотя выбирал менеджер).
        $author = User::find($deal->signing_wish['by'] ?? 0);
        app(SaveSigningWish::class)->pass($deal->setRelation('offer', $offer), $author ?? $e->by, staff: true);
    }
}
