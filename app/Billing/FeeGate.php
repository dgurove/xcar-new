<?php

namespace App\Billing;

use App\Billing\Listeners\AdvanceOnPayment;
use App\Offers\Actions\ChangeOfferState;
use App\Offers\Actions\MarkSoldDeal;
use App\Offers\Deal;
use App\Offers\OfferState;
use App\Users\User;
use App\Workflow\Position;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Support\Collection;

/**
 * Сделка не закрывается, пока подбор не оплачен (25.12.2026, владелец по Logan 784R/046/02463/26: Алина нажала «Договор подписан», и
 * сделка закрылась с долгом: «пока подбор не оплачен, сделку закрывать ни в коем случае нельзя»; решение 08.12 «закрыта, но подбор не
 * оплачен, это норма» отменено). Одна дверь: закрыть можно, только когда `FeeState` говорит «оплачен» или «без подбора».
 *
 * Держит вход на этап закрытия (`EnterStage`): вместо него сделка встаёт на «Оплату подбора» своего маршрута, чем бы её ни закрывали —
 * кнопкой шага, «Уже подписан», «Уже продана…», письмом поставщика, «Оригиналами». Деньги пришли — закрывается сама (`release`).
 * Гаражная «платит менеджер» — так же: пока подбор не оплачен, сделка идёт и продажа из гаража не открывается (владелец).
 */
final class FeeGate
{
    /** Шаг маршрута, где ждём оплату подбора (`Route::selectionSegment`); на него ставит дверь, а не кнопка. */
    public const PAY_STAGE = 'Оплата подбора';

    public const BLOCK = ['name' => 'Оплата подбора', 'text' => 'Осталось оплатить услуги подбора, после оплаты сделка закроется'];

    /** Подбор не оплачен — закрывать нельзя. Сделка читается заново: деньги могли записать в этом же запросе. */
    public static function holds(?Deal $deal): bool
    {
        return $deal !== null && $deal->isActive() && ! self::settled(Deal::find($deal->id) ?? $deal);
    }

    /** Подбор не оплачен, идёт сделка или уже закрыта (`Actions\ReturnForFee`). */
    public static function owes(Deal $deal): bool
    {
        return ! self::settled($deal);
    }

    private static function settled(Deal $deal): bool
    {
        return in_array(FeeState::of($deal)[0], [FeeState::PAID, FeeState::ZERO], true);
    }

    /**
     * Для показа — по колонке `deals.fee_state`, без пересчёта: путь сделки ставит «Оплату подбора» перед «Сделка закрыта», а подпись
     * кнопки говорит, куда она приведёт (`Outcome::consequence`).
     */
    public static function ahead(?Deal $deal): bool
    {
        return $deal !== null && $deal->isActive() && $deal->fee_state !== null
            && ! in_array($deal->fee_state, [FeeState::PAID, FeeState::ZERO], true);
    }

    /** Шаг подбора: сама оплата или её проверка. */
    public static function isStep(?Stage $stage): bool
    {
        return $stage !== null && in_array($stage->name, [self::PAY_STAGE, FeeTakers::CHECK_STAGE], true);
    }

    /** Сделка стоит на шаге подбора. */
    public static function stands(Deal $deal): bool
    {
        return self::isStep($deal->offer?->position(Track::Sale)?->stage);
    }

    /**
     * За ТС в этом маршруте платят на своём шаге (Альфа, Совкомбанк, Каркаде); нет — шаг подбора единственный шаг оплаты
     * (Т-Страхование), и счёт за ТС ждут на нём же.
     */
    public static function carPaidElsewhere(int $workflowId): bool
    {
        return Stage::where('workflow_id', $workflowId)->whereNotIn('name', [self::PAY_STAGE, FeeTakers::CHECK_STAGE])->with('exits')->get()
            ->contains(fn (Stage $s) => $s->isPayStep());
    }

    /**
     * Шаг подбора пройден деньгами: подбор оплачен или не положен. Неоплаченный счёт за ТС держит, только когда своего шага оплаты
     * у маршрута нет: иначе оплаченный подбор так и ждали бы от менеджера, а закрытие (`EnterStage`) спрашивает один подбор.
     */
    public static function passes(Deal $deal): bool
    {
        $stage = $deal->offer?->position(Track::Sale)?->stage;

        return self::isStep($stage) && self::settled($deal) && (! self::carUnpaid($deal) || self::carPaidElsewhere($stage->workflow_id));
    }

    /** Подбор оплачен, а шаг держит счёт за ТС: сколько по нему осталось; null — держит не он. */
    public static function carLeft(Deal $deal): ?float
    {
        if (! self::stands($deal) || ! self::settled($deal) || self::passes($deal)) {
            return null;
        }

        return MarkSoldDeal::unpaid($deal)->where('kind', ChargeKind::Sale)->sum(fn (Invoice $i) => $i->remaining());
    }

    private static function carUnpaid(Deal $deal): bool
    {
        return MarkSoldDeal::unpaid($deal)->contains(fn (Invoice $i) => $i->kind === ChargeKind::Sale);
    }

    /** Гаражная без маршрута: шага подбора нет, сделка ждёт его просто в «Идёт сделка» (`Give`), оплатили — в гараж. */
    private static function waitsRouteless(Deal $deal): bool
    {
        return $deal->isGarage() && $deal->offer?->state === OfferState::Sold && $deal->offer->position(Track::Sale) === null;
    }

    public static function stage(int $workflowId): ?Stage
    {
        return Stage::where('workflow_id', $workflowId)->where('name', self::PAY_STAGE)->first();
    }

    /**
     * Чего не хватает, чтобы менеджер мог оплатить подбор (ход наш), теми же словами, что `Deal::invoiceGap`; null — ссылка или счёт
     * у него. Отдельно от счетов вообще: у Р.О.С. и ПРАЙМ оплаченный счёт за ТС прятал неотправленную ссылку подбора.
     */
    public static function gap(Deal $deal): ?string
    {
        if (in_array(FeeState::of($deal)[0], [FeeState::PAID, FeeState::ZERO, FeeState::UNPAID], true)) {
            return null;
        }

        return match (true) {
            $deal->isGarageManager() && $deal->share === null => 'share',
            $deal->rewardPending() => 'commission',
            PayOffer::unsent($deal)->isNotEmpty() => 'send',
            default => 'invoice',
        };
    }

    /** Счета, где подбор ещё не оплачен, и сколько по каждому осталось за подбор. @return Collection<int, array{invoice: Invoice, left: float}> */
    public static function bills(Deal $deal): Collection
    {
        return MarkSoldDeal::unpaid($deal)
            ->filter(fn (Invoice $i) => $i->kind === ChargeKind::Selection || ($i->kind === ChargeKind::Sale && InvoiceSplit::splits($i, $deal)))
            ->map(function (Invoice $i) use ($deal) {
                [$total, $paid] = InvoiceSplit::part($i, $deal, 'fees');

                return ['invoice' => $i, 'left' => (float) $total - (float) $paid];
            })->filter(fn (array $row) => $row['left'] > 0.005)->values();
    }

    /**
     * Подбор оплачен (или его нет), а сделка стоит на его шаге — закрыть (`passes`); гаражная без маршрута — в гараж.
     * Зовут `FeeState::touch` после записи денег и `deals:fee-state` ночью.
     */
    public static function release(int $dealId, ?User $by = null): bool
    {
        $deal = Deal::with('offer')->find($dealId);
        if (! $deal?->isActive() || ! $deal->offer) {
            return false;
        }
        if (self::waitsRouteless($deal) && self::settled($deal)) {
            app(ChangeOfferState::class)($deal->offer, OfferState::Garage, $by);

            return true;
        }

        return self::passes($deal) && app(AdvanceOnPayment::class)->pass($deal, $by);
    }

    /** Идущие сделки на шагах подбора, у которых подбор уже оплачен или не положен. @return list<int> */
    public static function ready(): array
    {
        return Deal::active()->whereIn('fee_state', [FeeState::PAID, FeeState::ZERO])
            ->where(fn ($q) => $q->whereIn('offer_id', Position::where('track', Track::Sale)
                ->whereIn('stage_id', Stage::whereIn('name', [self::PAY_STAGE, FeeTakers::CHECK_STAGE])->select('id'))->select('offer_id'))
                ->orWhere(fn ($g) => $g->whereNotNull('garage_payer')->whereHas('offer', fn ($o) => $o->where('state', OfferState::Sold))
                    ->whereNotIn('offer_id', Position::where('track', Track::Sale)->select('offer_id'))))
            ->orderBy('id')->pluck('id')->all();
    }
}
