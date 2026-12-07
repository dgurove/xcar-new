<?php

namespace App\Offers\Actions;

use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Offers\Reprice;
use App\Offers\RepriceAsk;
use App\Support\Money;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Решение по сделке после переоценки — поменять потом (07.12.2026, владелец по 653253/2026: «надо, чтобы выбор был и чтобы можно
 * было его в любой момент изменить»): «Как было» — закупочная менеджера прежняя, новая у поставщика (`supplier_cost`, только админу);
 * «По переоценке» — новая и у менеджера. Деньги — теми же дверями, что «Оставить» / «Обновить» шторки переоценки
 * (`ApplyReprice::updateDeal`, `UpdateDealCost`): договор и неоплаченные счета встают заново. Пока по счёту не платили
 * (`Deal::moneyEditable`); открытый вопрос менеджеру о новой цене гаснет — решили за него.
 */
final class SwitchRepriceCost
{
    public const KEEP = 'keep';

    public const UPDATE = 'update';

    public function __construct(private ApplyReprice $apply, private UpdateDealCost $cost) {}

    /** Последняя применённая переоценка сделки, что сменила закупочную: [переоценка, как было, по переоценке] или null. */
    public static function for(Deal $deal): ?array
    {
        if (! $deal->isActive() || $deal->cost === null) {
            return null;
        }
        $reprice = Reprice::where('offer_id', $deal->offer_id)->where('state', Reprice::APPLIED)
            ->where('created_at', '>=', $deal->since())->latest('id')->first();
        if (! $reprice) {
            return null;
        }
        $was = (int) ($reprice->choices['deal_was'] ?? $reprice->from_price);
        $to = (int) $reprice->to_price;

        return $was !== $to ? [$reprice, $was, $to] : null;
    }

    /** Что сейчас у менеджера: keep | update. */
    public static function current(Deal $deal, int $to): string
    {
        return (int) $deal->cost === $to ? self::UPDATE : self::KEEP;
    }

    public function __invoke(Deal $deal, string $choice, User $by): void
    {
        DB::transaction(function () use ($deal, $choice, $by) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            [$reprice, $was, $to] = self::for($deal) ?? throw ValidationException::withMessages(['reprice' => 'Переоценки по этой сделке нет']);
            if (! $deal->moneyEditable()) {
                throw ValidationException::withMessages(['reprice' => 'По счёту уже платили — закупочная не меняется']);
            }
            if (self::current($deal, $to) === $choice) {
                return;
            }
            RepriceAsk::open()->where('deal_id', $deal->id)->update(['state' => RepriceAsk::VOID]);
            if ($choice === self::UPDATE) {
                $this->apply->updateDeal($deal, $to, $by);
            } else {
                $this->apply->updateDeal($deal, $was, $by);
                ($this->cost)($deal->fresh(), $to, $by);
            }
            $reprice->update(['choices' => ['deal' => $choice] + ($reprice->choices ?? [])]);
            $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Переоценка, закупочная менеджера: '
                .($choice === self::UPDATE ? 'по переоценке '.Money::rub($to) : 'как было '.Money::rub($was).', поставщику '.Money::rub($to))]);
        });
    }
}
