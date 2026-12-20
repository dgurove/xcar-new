<?php

namespace App\Offers\Actions;

use App\Billing\Actions\VoidInvoice;
use App\Billing\ChargeKind;
use App\Billing\InvoiceState;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\OfferEventType;
use App\Support\Money;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Поправить деньги сделки: схему оплаты, вознаграждение менеджера, сколько на счёт за ТС ПРАЙМ / Р.О.С. (`$setCarPrice`, остальное —
 * подбором по ссылке, 25.11.2026), гаражной — сколько нам по ссылке, у схем с подбором — сумму
 * собственнику или поставщику (`$setOwner`, 23.11.2026, владелец: «как настраивать взаимозачёт со страховой» — шторка
 * `x-deal.offset-sheet`). Закупочная в сделке закреплена с принятия (15.10.2026), с 24.11.2026 правится только здесь (`$setCost`,
 * с 25.11.2026 — полем шторки денег `x-deal.money-sheet`, владелец: «редактировать можно всё»), закупочная предложения — нет.
 * Пока за наши счета не платили (`Deal::moneyEditable`): счета, что ставятся сами, перевыставит `SyncDealInvoices`; платили — только
 * вознаграждение сверху (`Deal::paidRewardBase`).
 */
final class UpdateDealMoney
{
    public function __construct(private SyncDealInvoices $invoices) {}

    /**
     * @param  ?string  $note  строка «Истории» вместо своей; '' — без строки
     * @param  ?int  $sum  сумма сделки (`Deal::salePrice`, 18.11.2026: «цена продажи по итогу часто другая») — null: прежняя; всего
     *                     (`deals.amount`) — она и вознаграждение, если оно сверху (`$onTop`, null — тумблер сделки, `Deal::rewardOnTop`)
     * @param  ?int  $cash  часть наличными мимо счёта (`deal_contracts.cash_part`, 18.11.2026 вместо суммы договора руками); трогаем,
     *                      только если `$setCash`
     * @param  ?int  $owner  собственнику по ДКП (`deals.owner_price`); трогаем, только если `$setOwner` — взаимозачёт со страховой
     *                       = закупочная − собственнику (`Deal::offset`)
     * @param  ?int  $carPrice  на счёт за ТС ПРАЙМ / Р.О.С. (`deal_contracts.car_price`, `Deal::carPrice`); трогаем, только если
     *                          `$setCarPrice`; равно умолчанию (Р.О.С. — закупочная, ПРАЙМ — всё в счёте) — хранится пустым
     */
    public function __invoke(Deal $deal, User $by, ?int $commission, ?DealScheme $scheme = null, ?int $share = null, ?string $note = null, ?int $sum = null,
        ?int $cash = null, bool $setCash = false, ?int $owner = null, bool $setOwner = false, ?int $cost = null, bool $setCost = false,
        ?int $carPrice = null, bool $setCarPrice = false, ?bool $onTop = null): void
    {
        // Платили — только вознаграждение сверху от той же суммы (`Deal::paidRewardBase`): счета и ссылка подбора не меняются.
        if (! $deal->moneyEditable()) {
            $base = $deal->paidRewardBase();
            $rewardOnly = $base !== null && $onTop === true && $sum === $base && ($scheme === null || $scheme === $deal->schemeOf())
                && ! ($setCash && ($cash ?: null) !== ($deal->contract?->cash_part ?: null)) && ! $setOwner && ! $setCost && ! $setCarPrice;
            // Подбор оплачен, счёт за ТС нет (`Deal::paidLinkOnly`): счёт за ТС правится, если оплаченный подбор остаётся тем же —
            // сумма, наличные, схема и закупочная прежние, вознаграждение = сумма − наличные − счёт − подбор (16.12.2026).
            $link = $deal->paidLinkOnly();
            $carOnly = $link !== null && $setCarPrice && $carPrice !== null && ! $onTop && ($sum === null || $sum === $deal->salePrice())
                && ($scheme === null || $scheme === $deal->schemeOf()) && ! $setOwner && ! $setCost
                && ! ($setCash && ($cash ?: null) !== ($deal->contract?->cash_part ?: null))
                && $commission === (int) $deal->salePrice() - (int) $deal->contract->cash_part - $carPrice - $link;
            if ($carOnly && ($carPrice < (int) $deal->cost || $commission < 0)) {
                throw ValidationException::withMessages(['car_price' => $carPrice < (int) $deal->cost
                    ? 'Не меньше закупочной '.Money::rub((int) $deal->cost)
                    : 'Не больше '.Money::rub((int) $deal->salePrice() - (int) $deal->contract->cash_part - $link).': сумма минус оплаченный подбор']);
            }
            if (! $rewardOnly && ! $carOnly) {
                throw ValidationException::withMessages(['commission' => $base !== null
                    ? 'По счёту уже платили: вознаграждение только сверху, сумма и счёт те же'
                    : 'По счёту сделки уже платили, сначала нужно отменить оплату']);
            }
        }
        // Тумблер «в сумме» (04.12.2026): сумма сделки стоит, вознаграждение сверху двигает всего (`Deal::totalFor`).
        $onTopWas = $deal->rewardOnTop();
        $onTop ??= $onTopWas;
        $sumWas = $deal->salePrice();
        $sum ??= $sumWas;
        $price = $sum === null ? null : Deal::totalFor($sum, $commission, $onTop);
        if ($commission !== null && $sum !== null && ! $onTop && $commission > $sum) {
            throw ValidationException::withMessages(['commission' => 'Не больше суммы сделки '.Money::rub($sum)]);
        }
        if ($setCost && ($cost === null || $cost < 1 || ($sum !== null && $cost > $sum))) {
            throw ValidationException::withMessages(['cost' => $sum !== null ? 'Не больше суммы сделки '.Money::rub($sum) : 'Нужна закупочная']);
        }
        $was = $deal->amount;
        $repriced = $price !== null && $price !== $was;
        $cash = $cash ?: null;
        if ($setCash && $cash !== null && ($price === null || $cash > $price - (int) $commission)) {
            throw ValidationException::withMessages(['cash_part' => $onTop ? 'Не больше суммы сделки' : 'Не больше суммы сделки за вычетом вознаграждения']);
        }
        $scheme ??= $deal->schemeOf();
        // Покупатель потом (`buyerLater`) — подбор, как у обычной сделки: цена минус закупочная минус вознаграждение.
        $selection = $scheme->paysSelection() && (! $deal->isGarage() || $deal->buyerLater());
        $wasSelection = $deal->paysSelection();
        // Гаражная Совкомбанка (`namesBuyer`) — деньги как у обычной ПРАЙМ: вознаграждение считаем мы, когда менеджер продал.
        $garage = $deal->isGarage() && ! $deal->namesBuyer();
        if ($setOwner && $owner !== null && $deal->cost !== null && $owner > $deal->cost) {
            throw ValidationException::withMessages(['owner_price' => 'Не больше закупочной '.Money::rub($deal->cost)]);
        }
        // Сколько на счёт за ТС — между закупочной и ценой минус вознаграждение и наличные (новыми, если их меняют тем же сохранением).
        // Равное умолчанию (Р.О.С. — закупочная вверх до 50 000, `Deal::rosCar`; ПРАЙМ — всё в счёте) — пустое: и у сделки «в минус», где умолчание выходит за предел.
        $setCarPrice = $setCarPrice && $carPrice !== null && $deal->contract && $scheme->paysCar() && ! $deal->isGarage();
        if ($setCarPrice) {
            $floor = (int) ($setCost ? $cost : $deal->cost);
            $cashNow = (int) ($setCash ? $cash : $deal->contract->cash_part);
            $cap = max(0, (int) $price - (int) $commission - $cashNow);
            $carPrice = Deal::carPriceFor($scheme, $floor, $cap, $carPrice, (bool) $cashNow);
        }
        $wasLink = $deal->splitsSelection();
        $wasCar = $deal->isPrime() && ! $deal->forGarageBuyer();
        DB::transaction(function () use ($deal, $by, $commission, $scheme, $selection, $wasSelection, $share, $garage, $note, $price, $repriced, $sum, $sumWas, $onTop, $onTopWas, $cash, $setCash, $owner, $setOwner, $cost, $setCost, $carPrice, $setCarPrice, $wasLink, $wasCar) {
            if ($setCost && $cost !== $deal->cost) {
                $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Закупочная в сделке '.($deal->cost !== null ? Money::rub((int) $deal->cost).' → ' : '').Money::rub((int) $cost)]);
                $deal->update(['cost' => $cost]);
            }
            // Наличными мимо счёта — договор и счёт за ТС меньше на эту часть (`DealContract::priceFor`).
            if ($setCash && $deal->contract && $deal->contract->cash_part !== $cash) {
                $deal->contract->update(['cash_part' => $cash]);
                $deal->offer->log(OfferEventType::Note, $by, ['text' => $cash ? 'Наличными мимо счёта '.Money::rub($cash) : 'Наличных мимо счёта нет']);
            }
            if ($sum !== null && $sum !== $sumWas) {
                $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Сумма сделки '.($sumWas === null ? '' : Money::rub($sumWas).' → ').Money::rub($sum)]);
                // Проданная гаражная Совкомбанка: «Продана за» в гараже — та же сумма сделки (`MarkGarageSold`), окно CRM её двигает.
                $car = $deal->namesBuyer() && ! $deal->forGarageBuyer() ? $deal->garageCar : null;
                $car && $car->sold_price !== null && $car->update(['sold_price' => $sum]);
            }
            // Сдвинулось ли то, о чём строка «Истории» ниже (20.12.2026: каждое «Сохранить» без правки вознаграждения писало его снова).
            $moved = ($garage ? $share !== $deal->share : $commission !== $deal->commission) || $scheme !== $deal->schemeOf() || $onTop !== $onTopWas
                || ($selection && $setOwner && ($owner ?? $deal->cost) !== $deal->owner_price);
            // Всего, тумблер и вознаграждение — одной записью: доля за ценой (`Deal::saving`) не пересчитывает вписанное.
            $deal->update(($repriced ? ['amount' => $price] : []) + ['reward_on_top' => $onTop] + ($garage
                ? ['scheme' => $scheme, 'share' => $deal->isGarageManager() ? $share : null]
                : ['commission' => $commission, 'scheme' => $scheme,
                    // Сумма собственнику закреплена с принятия (15.10.2026, владелец: «никогда»); с 23.11.2026 — правится только шторкой
                    // «Взаимозачёт со страховой» (`$setOwner`, владелец: «как настраивать взаимозачёт»).
                    'owner_price' => $selection ? ($setOwner ? ($owner ?? $deal->cost) : ($deal->owner_price ?? $deal->cost)) : null]));
            // «Вознаграждение 85 000 ₽ сверху»; «в сумме» — только когда было сверху (в сумме — как всегда у обычной сделки).
            $side = $onTop ? ' сверху' : ($onTopWas ? ' в сумме' : '');
            // Пустая `$note` — вознаграждение не трогали (`MarkGarageSold` с прежним): строки в «Историю» нет; без своей — только
            // когда сдвинулось (`$moved`).
            $note !== '' && ($note !== null || $moved) && $deal->offer->log(OfferEventType::Note, $by, ['text' => $note ?? match (true) {
                // Гаражная «платит менеджер» — словами вознаграждения (16.11.2026): от разницы цены продажи и закупочной.
                $garage => ($deal->share && $deal->offer->asking_price && $deal->cost !== null
                    ? 'Вознаграждение '.Money::rub((int) $deal->offer->asking_price - (int) $deal->cost - (int) $deal->share).', ' : '')
                    .'нам по ссылке '.($deal->share ? Money::rub($deal->share) : 'нет'),
                $selection => $scheme->payeeLabel().' '.Money::rub((int) $deal->ownerPrice()).', вознаграждение '.($commission === null ? 'не назначено' : ($commission ? Money::rub($commission).$side : 'нет')),
                default => $scheme->label().', вознаграждение '.($commission === null ? 'не назначено' : ($commission ? Money::rub($commission).$side : 'нет')),
            }]);
            if ($setCarPrice && $deal->contract->car_price !== $carPrice) {
                $deal->contract->update(['car_price' => $carPrice]);
                $now = $deal->fresh(['contract']);
                $link = (int) $now->linkDue();
                $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Счёт '.$scheme->short().' '.Money::rub((int) $now->carPrice()).', подбор '.($link > 0 ? 'ссылкой '.Money::rub($link) : 'в счёте')]);
            }
            // Ушли со схемы, где менеджер платит подбор, или стёрли гаражную долю — неоплаченный подбор гаснет (ссылка с ним).
            $fresh = $deal->fresh();
            // Договор — по новым деньгам: сумма собственнику или схема сменились, ДКП с прежней ценой не печатаем.
            $fresh->contract && $fresh->contract->update(['price' => DealContract::priceFor($fresh)]);
            // Подбор ушёл в счёт за ТС целиком (ссылка была, теперь 0) — так же (24.11.2026, было переключателем `SetSelectionApart`).
            $intoCar = $wasLink && $fresh->isPrime() && ! $fresh->splitsSelection();
            if (($wasSelection && ! $fresh->paysSelection()) || ($fresh->isGarageManager() && ! $fresh->share) || $intoCar) {
                foreach ($deal->issuedInvoices()->where('kind', ChargeKind::Selection)->where('state', InvoiceState::Issued)->get() as $old) {
                    if ($old->paidMoney() == 0) {
                        app(VoidInvoice::class)($old, $by, $intoCar ? 'Подбор в счёте за ТС' : 'Схема оплаты изменена');
                    }
                }
            }
            // Ушли с ПРАЙМ / Р.О.С. на «Напрямую» или ДКП (12.12.2026, ГАЗ 2824NE: Альфа выставила счёт покупателю без НДС, схему
            // сменили, а счёт Р.О.С. за ТС остался у менеджера) — неоплаченный счёт за ТС гаснет: `SyncDealInvoices` ненужный не трогает.
            if ($wasCar && ! $fresh->isPrime() && ! $fresh->forGarageBuyer()) {
                foreach ($deal->issuedInvoices()->where('kind', ChargeKind::Sale)->where('state', InvoiceState::Issued)->get() as $old) {
                    if ($old->paidMoney() == 0 && $old->claims()->doesntExist()) {
                        app(VoidInvoice::class)($old, $by, 'Схема оплаты изменена');
                    }
                }
            }
            ($this->invoices)($deal->fresh(), $by);
        });
    }
}
