<?php

namespace App\Offers;

use App\Billing\FeeGate;
use App\Billing\Listeners\AdvanceOnPayment;
use App\Billing\Robot;
use App\Logistics\Actions\SelfPickup;
use App\Logistics\Transport;
use App\Offers\Actions\MoneyIn;
use App\Users\User;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Asks;
use App\Workflow\Outcome;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Facades\Cache;

/**
 * Деньги за машину поставщика по комиссии пришли — значит, её уже забрали и договор подписан (30.11.2026, владелец: «когда нам
 * приходят деньги за тачку Совкома — это автоматически означает, что договор уже подписан и тачку уже вывезли»; начальник: «по
 * Совкому бардак», 42 сделки с деньгами стояли на «Подписанном договоре» с нашим «Отправить договор», 13 — на оплате).
 *
 * Одна дверь: что по такой сделке уже сделано само (`plan`) и догнать (`__invoke`) — от системы, с записью в «Историю»:
 * — шаг получения («Забрать автомобиль») — «Автомобиль забрал» за менеджера, вывоз в логистике закрыт «у него» (`SelfPickup`:
 *   логисту и исполнителю «вывоз не нужен»); уже едет — не трогаем; машина у нас на стоянке — не трогаем;
 * — шаг оплаты — «Оплатил, документ приложен» за менеджера (реквизиты покупателя, его документ и наш счёт больше не ждём);
 * — проверка оплаты — «Оплата получена», только если пришло целиком (счёт оплачен или `MoneyIn`), иначе ход наш;
 * — шаг подписанного договора — стоит до файла, но ход сразу менеджера: просьба «Приложите подписанный договор» и сообщение в
 *   чат (`PassTurnOnContract::shown`; `Deal::awaitsOurContract` таких не держит у нас).
 * Зовут: деньги легли на сделку (`StampDealMoney`, и раз в час `bank:link`), вход на шаг продажи (`AdvanceOnPayment::entered`),
 * разово — `deals:sovcom-paid`.
 */
final class SovcomPaid
{
    public function __construct(private TakeExit $take, private AdvanceOnPayment $advance, private SelfPickup $self) {}

    /**
     * Сделка поставщика по комиссии, идёт, за машину пришли деньги: выписка по машине, оплата счёта за ТС или «Продано» руками.
     * Оплата одного подбора — не деньги за машину (Audi Q8 835137/2026: подбор оплачен, ТС — нет); гаражная, которую ещё не продали, —
     * без цены или с деньгами только от менеджеров — предоплата, не продажа (`SellFromStatement::prepaid`, 24.11.2026).
     */
    public static function applies(?Deal $deal): bool
    {
        if (! $deal || ! $deal->isActive() || $deal->paid_in_at === null || $deal->isAuction() || ! $deal->isCommission()) {
            return false;
        }
        // Гаражная без названной цены или с деньгами только от менеджеров — предоплата; «под себя» с оплатой покупателя — продажа.
        $sale = $deal->issuedInvoices()->where('kind', \App\Billing\ChargeKind::Sale)->where('paid', '>', 0)->exists();
        if ($deal->garageCar && ! $deal->garageCar->isSold() && ($deal->amount === null || (! $sale && Actions\SellFromStatement::prepaid($deal)))) {
            return false;
        }

        return $sale || in_array('paid_in_at', $deal->dates_by_hand ?? [], true) || MoneyIn::received($deal) > 0;
    }

    /**
     * Что будет сделано по сделке сейчас (для `deals:sovcom-paid --dry` и самого прохода).
     *
     * @return list<string>
     */
    public static function plan(Deal $deal): array
    {
        if (! self::applies($deal)) {
            return [];
        }
        $offer = $deal->offer;
        $position = $offer->position(Track::Sale);
        $stage = $position?->stage;
        $out = [];
        $paid = $deal->payStepPaid() || MoneyIn::closes($deal, $stage);
        if ($stage && self::picksUp($deal, $stage)) {
            $out[] = $stage->name.': «Автомобиль забрал»';
        } elseif (FeeGate::isStep($stage) && FeeGate::holds($deal)) {
            // Ждём подбор, а не деньги за ТС.
        } elseif ($stage?->isPayStep()) {
            $out[] = $stage->name.': «Оплатил, документ приложен»'.($paid ? ', «Оплата получена»' : '');
        } elseif ($stage?->isPayCheck() && $paid) {
            $out[] = $stage->name.': «Оплата получена»';
        } elseif ($stage && $deal->buyer_id && self::contractStep($stage) && $position->waits_for === WaitsFor::Us) {
            $out[] = $stage->name.': ход менеджеру, просьба приложить';
        }
        $t = self::openPickup($deal);
        if ($t) {
            $out[] = 'вывоз '.$t->id.' ('.($t->channel?->label() ?? 'без исполнителя').', '.$t->state->label().'): забрал менеджер';
        }

        return $out;
    }

    /** Догнать: @return bool сдвинулось ли что-то */
    public function __invoke(Deal $deal, ?User $by = null): bool
    {
        if (! self::applies($deal)) {
            return false;
        }
        // Проход сам двигает шаги, их вход зовёт его снова — второй раз по той же сделке не входим.
        $key = 'sovcom-paid:'.$deal->id;
        if (Cache::store('array')->has($key)) {
            return false;
        }
        Cache::store('array')->put($key, true);
        try {
            return $this->run($deal, $by);
        } finally {
            Cache::store('array')->forget($key);
        }
    }

    private function run(Deal $deal, ?User $by): bool
    {
        $moved = false;
        $note = 'Оплата пришла '.$deal->paid_in_at->format('d.m');
        for ($i = 0; $i < 6; $i++) {
            $deal = $deal->fresh(['offer.vendor']);
            if (! $deal->isActive()) {
                break;
            }
            $offer = $deal->offer->unsetRelation('positions');
            $position = $offer->position(Track::Sale);
            $stage = $position?->stage;
            if (! $stage) {
                break;
            }
            if (self::picksUp($deal, $stage)) {
                $offer->log(OfferEventType::Note, null, ['text' => $note.', ТС забрали, «Автомобиль забрал» отмечено за менеджера']);
                ($this->take)($offer, self::pickExit($deal, $stage), Actor::Manager, null);
                $moved = true;

                continue;
            }
            // Деньги за ТС пришли, а стоим на подборе — он оплачивается отдельно (25.12.2026, `FeeGate`).
            if (FeeGate::isStep($stage) && FeeGate::holds($deal)) {
                break;
            }
            if ($stage->isPayStep() && ($slip = $stage->payExit($deal))) {
                $offer->log(OfferEventType::Note, null, ['text' => $note.', «Оплатил, документ приложен» отмечено за менеджера']);
                Requirement::closeOpen($deal, $stage->id, ['closed_by' => 'payment']);
                ($this->take)($offer, $slip, Actor::Manager, null);
                $moved = true;

                continue;
            }
            if ($stage->isPayCheck()) {
                if (($deal->payStepPaid() || MoneyIn::closes($deal, $stage)) && $this->advance->pass($deal, null)) {
                    $moved = true;

                    continue;
                }
                // Покупатель с гаражом: общий проход его оплату маршрутом не считает (`AdvanceOnPayment::pass`), а у поставщика по
                // комиссии его оплаченный счёт — и есть оплата ТС (30.11.2026, три «под себя» встали на «Проверке оплаты»).
                $got = $deal->forGarageBuyer() && $deal->payStepPaid()
                    ? $stage->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $e) => str_starts_with(mb_strtolower($e->label), 'оплата получена')) : null;
                if ($got) {
                    ($this->take)($offer, $got, Actor::Staff, null);
                    $moved = true;

                    continue;
                }
                break;
            }
            if ($deal->buyer_id && self::contractStep($stage) && $position->waits_for === WaitsFor::Us) {
                PassTurnOnContract::shown($deal);
                $moved = true;
            }
            break;
        }
        $deal = $deal->fresh(['offer']);
        if (self::openPickup($deal) && $deal->buyer) {
            ($this->self)($deal->offer, $deal->buyer, $by ?? Robot::user());
            $moved = true;
        }

        return $moved;
    }

    /** Шаг получения, по которому менеджер жмёт «Автомобиль забрал», а машина не у нас на стоянке. */
    private static function picksUp(Deal $deal, Stage $stage): bool
    {
        return $stage->handsStep() && self::pickExit($deal, $stage) !== null && ! $deal->offer->onPark();
    }

    private static function pickExit(Deal $deal, Stage $stage): ?Outcome
    {
        return $stage->exitsFor(Actor::Manager, $deal)->first(fn (Outcome $e) => Handover::picked($e));
    }

    private static function contractStep(Stage $stage): bool
    {
        return $stage->asks === Asks::Document && $stage->aboutContract();
    }

    /** Вывоз продажи ещё не забран, менеджер у сделки есть, машина не у нас на стоянке. */
    private static function openPickup(Deal $deal): ?Transport
    {
        $t = Transport::openFor($deal->offer);

        return $t && $t->isPickup() && ! $t->state->picked() && $deal->buyer_id && ! $deal->offer->onPark() ? $t : null;
    }
}
