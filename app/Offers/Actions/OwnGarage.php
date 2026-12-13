<?php

namespace App\Offers\Actions;

use App\Billing\FeeTakers;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actor;
use App\Workflow\Events\StageEntered;
use App\Workflow\Outcome;
use App\Workflow\Stage;
use App\Workflow\Track;

/**
 * Гараж «Себе» — шаги менеджера, которым нечего ждать (13.12.2026, владелец по AUT-26-788432: «очень недоработаны этапы, когда берём
 * себе в гараж», «кнопка „Спросить у менеджера“ — а у кого спрашивать», «и так во многом»). Менеджера нет (`Deal::noManager`), машину
 * берём мы: «Согласие менеджера» проходит само — гаражной веткой («Забираю в гараж»), если она есть у маршрута, иначе «Беру в
 * работу» (у Т-Страхования гаражной ветки нет); «Оплата подбора» и её проверка — тоже: подбора у своего гаража нет. В «Истории» —
 * «гараж «Себе»». Остальные шаги менеджера жмёт сотрудник (`Stage::staffForManager`), ход на них наш (`Position::booted`).
 */
final class OwnGarage
{
    public function __construct(private EnterStage $enter) {}

    /** Сделка — гараж без менеджера. */
    public static function applies(?Deal $deal): bool
    {
        return (bool) ($deal?->isActive() && $deal->isGarage() && $deal->noManager() && ! $deal->isParallel());
    }

    public function entered(StageEntered $e): void
    {
        if ($e->track !== Track::Sale) {
            return;
        }
        $deal = $e->deal ?? $e->offer->deal()->first();
        if (self::applies($deal)) {
            $this->pass($e->offer, $e->to, $deal);
        }
    }

    /** Провести шаг, если ему нечего ждать: исход, что прошёл, или null. Им же — разовое выравнивание (`deals:own-garage`). */
    public function pass(Offer $offer, Stage $stage, Deal $deal): ?Outcome
    {
        $exit = self::exitOf($stage, $deal);
        if (! $exit?->to) {
            return null;
        }
        ($this->enter)($offer->unsetRelation('positions'), $exit->to, null, ['label' => $exit->label.', гараж «Себе»'], $exit);

        return $exit;
    }

    /** Куда идти с этого шага у гаража «Себе»; null — шаг ждёт настоящего дела. */
    public static function exitOf(Stage $stage, Deal $deal): ?Outcome
    {
        $manager = $stage->exitsFor(Actor::Manager, $deal);
        if ($stage->asksConsent()) {
            return $manager->first(fn (Outcome $x) => $x->branch === Outcome::GARAGE) ?? $manager->first(fn (Outcome $x) => $x->takes());
        }
        // «Оплата подбора»: «Оплатил» — к проверке; «Проверка оплаты подбора»: «Оплата получена» своей ветки (к «Оригиналам» или к закрытию).
        if ($stage->isPayStep() && str_contains(mb_strtolower($stage->name), 'подбор')) {
            return $manager->first(fn (Outcome $x) => $x->isPayExit());
        }
        if ($stage->name === FeeTakers::CHECK_STAGE) {
            return $stage->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $x) => $x->label === FeeTakers::PAID_EXIT);
        }

        return null;
    }
}
