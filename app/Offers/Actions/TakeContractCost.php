<?php

namespace App\Offers\Actions;

use App\Offers\Deal;
use App\Offers\Reprice;
use App\Users\User;
use Illuminate\Validation\ValidationException;

/**
 * «Закупочную как в договоре» (04.12.2026, владелец по Гранте 2610121899: «что это ваще?» — красное 286 381 ₽ договора комиссии и
 * «у нас 525 555 ₽, разница …» без подписей; выбрал вариант В): в «Оплате поставщику» две строки «По договору комиссии» и
 * «Закупочная в CRM», под ними эта кнопка. Закупочная предложения встаёт суммой договора (п. 2.4, `deal_contracts.supplier_price`)
 * той же дверью, что переоценка руками: `DetectReprice::open` и сразу `ApplyReprice` с «Оставить» по каждому — цена менеджера в
 * сделке и подтверждения не меняются, сумма поставщику ложится в `deals.supplier_cost` (`UpdateDealCost`). Только админ CRM,
 * пока поставщику не заплатили.
 */
final class TakeContractCost
{
    public function __construct(private ApplyReprice $apply, private UpdateDealCost $dealCost) {}

    /** Сумма договора, если она расходится с тем, что мы собираемся перевести, и её можно поставить; иначе null. */
    public static function gap(Deal $deal): ?int
    {
        $price = $deal->contract?->supplier_price;
        $ours = $deal->supplierCost();

        return $price !== null && $ours !== null && (int) $price !== (int) $ours && ! $deal->supplierPaid() && $deal->isLive() ? (int) $price : null;
    }

    public function __invoke(Deal $deal, User $by): void
    {
        $price = self::gap($deal);
        if (! $by->canManageCrm() || $price === null) {
            throw ValidationException::withMessages(['cost' => 'Закупочную по договору уже не поставить']);
        }
        $offer = $deal->offer;
        // Закупочная предложения уже как в договоре, а сделка помнит другую — только сумма поставщику.
        if ((int) $offer->floor_price === $price) {
            ($this->dealCost)($deal, $price, $by);

            return;
        }
        $reprice = DetectReprice::open($offer, $price, 'contract', null, $by);
        ['bids' => $bids, 'deal' => $live] = Reprice::affected($offer);
        ($this->apply)($reprice, $by, $price, $bids->mapWithKeys(fn ($b) => [$b->id => ApplyReprice::KEEP])->all(), $live ? ApplyReprice::KEEP : null);
        // Сделки среди задетых нет (не `costDeal`) — сумма поставщику всё равно её.
        if (! $live || $live->id !== $deal->id) {
            ($this->dealCost)($deal->fresh(), $price, $by);
        }
    }
}
