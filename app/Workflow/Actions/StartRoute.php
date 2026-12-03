<?php

namespace App\Workflow\Actions;

use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\User;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\Workflow;
use Illuminate\Support\Facades\DB;

/**
 * Поставить оффер на маршруты его вендора. Ветка, на которой оффер уже
 * стоит, не трогается: смена вендора не отматывает сделанную работу.
 * Без ветки запускаются только маршруты «с каждым предложением»; с веткой —
 * она одна, и по кнопке: так вывоз заводится там, где он исключение.
 *
 * Исключение — продажа до сделки (03.12.2026, владелец про Renault Logan 784R/046/02463/26: Альфе ушло письмо
 * Т-Страхования «Просим прислать контакты»): черновик встал на маршрут Т, через 2 с вендора сменили на Альфу, и машина
 * два месяца шла чужим маршрутом с его шаблонами писем. Черновик или приём без идущей сделки на маршруте другого вендора
 * переставляется на свой — работы там ещё нет.
 */
final class StartRoute
{
    public function __construct(private EnterStage $enter) {}

    public function __invoke(Offer $offer, ?User $by = null, ?Track $track = null): Offer
    {
        $vendor = $offer->vendor;
        if (! $vendor || ! $vendor->is_active) {
            return $offer;
        }
        foreach ($track ? [$track] : Track::cases() as $t) {
            if (($at = $offer->position($t)) && ! $this->foreign($offer, $at->stage, $t)) {
                continue;
            }
            $workflow = $vendor->workflow($t);
            if (! $workflow?->is_active || (! $track && ! $workflow->auto_start) || ! ($start = $this->entry($offer, $workflow))) {
                continue;
            }
            $offer = DB::transaction(fn () => ($this->enter)($offer, $start, $by, $at ? ['label' => 'Сменился вендор'] : []));
        }

        return $offer;
    }

    /** Ветка продажи стоит на маршруте другого вендора, а сделки ещё нет — переставить. */
    private function foreign(Offer $offer, ?Stage $stage, Track $track): bool
    {
        return $track === Track::Sale && $stage && (int) $stage->workflow?->vendor_id !== (int) $offer->vendor_id
            && in_array($offer->state, [OfferState::Draft, OfferState::Open], true)
            && ! $offer->deal()->active()->exists();
    }

    /**
     * Куда встать: на продаже — на первый этап своего состояния, иначе на
     * начало. Вендора могут назначить уже опубликованному предложению, и
     * стартовый черновик вернул бы его с витрины.
     */
    private function entry(Offer $offer, Workflow $workflow): ?Stage
    {
        $stages = $workflow->stages()->with(['exits', 'block'])->get();
        if ($workflow->track === Track::Sale) {
            $own = $stages->first(fn (Stage $s) => $s->offer_state === $offer->state);
            if ($own) {
                return $own;
            }
        }

        return $stages->first();
    }
}
