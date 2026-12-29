<?php

namespace App\Garage\Actions;

use App\Billing\Actions\VoidInvoice;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PostMessage;
use App\Garage\Car;
use App\Garage\CarState;
use App\Garage\Events\GarageChanged;
use App\Garage\GaragePayer;
use App\Garage\Payer;
use App\Logistics\Actions\AssignExecutor;
use App\Logistics\Channel;
use App\Logistics\Events\TransportAssigned;
use App\Logistics\Transport;
use App\Logistics\TransportEvent;
use App\Notifications\GarageHandedNotice;
use App\Offers\Actions\AskBuyer;
use App\Offers\Actions\FillCommissionOwner;
use App\Offers\Actions\Give;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealState;
use App\Offers\Offer;
use App\Support\Money;
use App\Users\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Передать… → В гараж» другому держателю (19.11.2026, начальник: Chery 2611013407 взяли «под себя», её надо в гараж
 * Ананьеву; вечером владелец: «из гаража в гараж, из гаража кому-то в сделку или этому же — чтобы вариативность была»):
 * держатель меняется в той же сделке и той же строке гаража — этап, вывоз, расходы и история остаются. Кому — менеджер,
 * покупатель с гаражом или «Себе». Любой плательщик, и закрытая гаражная тоже, пока машину не продали и расчёт не выставлен.
 *
 * Кто платит поставщику: покупателю и «Себе» — мы; у Совкомбанка менеджер платит сам (ПРАЙМ по счёту, `Offer::garagePayerFor`);
 * остальным менеджерам — покупатель, которого назовут потом (`Deal::buyerLater`). Сменился плательщик у идущей сделки — сделка встаёт на свою ветку, как у «Отдать» (`Give::handOver`).
 * Расходы прежнего держателя переходят новому, что прежний уже платил, — история сделки, разбирают руками (владелец:
 * «забей»): неоплаченные счета прежнему гаснут и встают новому (`SyncDealInvoices`). Покупатель по договору прежнего
 * менеджера к новому не переходит — новый называет своего (`AskBuyer`).
 *
 * Кто платит — не выбором, а правилом `Offer::garagePayerFor` (03.12.2026, владелец: «выбора Мы / менеджер быть не должно,
 * покупатель указывается потом»): пока ТС едет и денег не было (`repayable`) — по правилу, потом плательщик прежний.
 */
final class HandOverGarage
{
    public function __construct(private SyncDealInvoices $sync, private VoidInvoice $void, private Give $give) {}

    /** Почему передать нельзя; null — можно. Им же решает «⋯» и плашка держателя (`CarView`). */
    public static function blocked(Car $car): ?string
    {
        $deal = $car->deal;

        return match (true) {
            ! $deal || $deal->state === DealState::Cancelled || ! $deal->isGarage() => 'Передать можно ТС в гараже',
            $car->sold_at !== null || in_array($car->state, [CarState::Sold, CarState::Settled], true) => 'ТС уже продана',
            $car->invoice_id !== null => 'Расчёт по ТС уже выставлен',
            default => null,
        };
    }

    /** Кто платит поставщику ещё можно выбрать: ТС едет, поставщику не платили, денег по сделке не было (прежнее «Отдать» гаражной). */
    public static function repayable(Car $car): bool
    {
        $deal = $car->deal;

        return $deal !== null && $car->state === CarState::Waiting && $deal->isGarage() && ! $deal->supplier_paid_at && $deal->credited() == 0;
    }

    /**
     * Что изменится, если отдать другому (03.12.2026, владелец выбрал строки над кнопкой «Передать»): только то, что есть у этой
     * машины — неоплаченные счета прежнему, его расходы, покупатель по договору, и что он перестанет её видеть.
     *
     * @return list<array{0: string, 1: string}> значок и строка
     */
    public static function effects(Car $car): array
    {
        $from = $car->manager;
        if (! $from || ! $car->deal_id) {
            return [];
        }
        $name = $from->shortName();
        $out = [];
        $bills = Invoice::where('deal_id', $car->deal_id)->where('direction', 'issued')
            ->where('state', InvoiceState::Issued)->where('paid', '<=', 0)->get(['total']);
        foreach ($bills as $bill) {
            $out[] = ['cancel', 'Неоплаченный счёт на '.Money::rub($bill->total).' аннулируется'];
        }
        $costs = $car->spent(Payer::Manager);
        if ($costs > 0) {
            $out[] = ['expenses', 'Расходы '.$name.' '.Money::rub($costs).' перейдут новому'];
        }
        if (DealContract::where('deal_id', $car->deal_id)->whereNotNull('buyer_user_id')->exists()) {
            $out[] = ['person', 'Покупателя по договору новый назовёт сам'];
        }
        $out[] = ['hide', $name.' перестанет видеть машину'];

        return $out;
    }

    /**
     * @param  array{pickup?: ?string, where?: ?string, at?: ?Carbon}|null  $carry  вывоз из шторки (03.12.2026):
     *                                                                              без него — прежний `carrier()`
     */
    public function __invoke(Car $car, ?User $to, ?int $buyerPrice, User $by, ?array $carry = null, ?string $note = null, bool $lowOk = false): Car
    {
        return DB::transaction(function () use ($car, $to, $buyerPrice, $by, $carry, $note, $lowOk) {
            $car = Car::whereKey($car->id)->lockForUpdate()->with(['manager', 'offer.vendor'])->firstOrFail();
            $deal = Deal::whereKey($car->deal_id)->lockForUpdate()->first();
            $car->setRelation('deal', $deal);
            if ($why = self::blocked($car)) {
                throw ValidationException::withMessages(['holder' => $why]);
            }
            $offer = $car->offer;
            $from = $car->manager;
            $was = clone $deal;
            $repay = self::repayable($car);
            // Плательщик — правилом (03.12.2026, `Offer::garagePayerFor`, владелец: «выбора Мы / менеджер быть не должно»): покупателю
            // и «Себе» — мы, менеджеру — покупатель потом. Поставщику уже платили или ТС у нас (не `repayable`) — плательщик прежний,
            // кроме покупателя и «Себе», как было.
            [$rule, $ruleLater] = $offer->garagePayerFor($to);
            [$payer, $later] = match (true) {
                $rule === GaragePayer::Us => [GaragePayer::Us, false],
                // Совкомбанк (договор комиссии): поставщику платит ПРАЙМ, менеджер — ПРАЙМ по счёту, «покупатель потом» нет. Без
                // гаражной ветки (Т-Страхование) — общим правилом: прежняя ветка до 04.12.2026 снимала им `buyer_later`.
                $offer->vendor?->deal_format === \App\Vendors\DealFormat::Commission => [GaragePayer::Manager, false],
                // Тому же менеджеру меняют вывоз или пишут слово — плательщик его сделки прежний: «где выбрано „платит менеджер“,
                // пусть платит менеджер» (владелец, 03.12.2026), доля остаётся.
                $car->manager_id === $to?->id && $deal->garage_payer === GaragePayer::Manager => [GaragePayer::Manager, (bool) $deal->buyer_later],
                $repay => [$rule, $ruleLater],
                default => [$deal->garage_payer, (bool) $deal->buyer_later],
            };
            // Доля сразу — только у прежних «платит менеджер» (без `buyer_later`), тот же плательщик.
            $keepShare = $payer === GaragePayer::Manager && ! $later ? $deal->share : null;
            // Тот же держатель — только когда меняются условия (плательщик, доля, вывоз).
            $same = $to?->id === $car->manager_id && $to !== null;
            // «Отдаём за» тому же покупателю вписали или поправили тут же (29.12.2026) — тоже условие; пустое поле прежнюю не стирает.
            $priced = $same && $to->holdsAsBuyer() && $buyerPrice && $buyerPrice !== $car->buyer_price;
            if (! $same || (! $priced && $payer === $deal->garage_payer && $later === (bool) $deal->buyer_later && $keepShare === $deal->share && ! $this->carryChanges($offer, $to, $carry))) {
                $this->check($car, $to);
            }
            // Закупочной у сделки нет — без «Отдаём за» держателю не было бы предела цены вовсе (29.12.2026, `Car::holderFloor`).
            if (! $same && $to?->holdsAsBuyer() && ! $buyerPrice && ! $deal->supplierCost()) {
                throw ValidationException::withMessages(['buyer_price' => 'Закупочной нет, нужно «Отдаём за»']);
            }

            // Счёт прежнему покупателю с гаражом, за который не платили, — аннулируется: ТС больше не его.
            if (! $same && $car->forBuyer() && ($old = $car->holderInvoice()) && ! $car->buyerHasPaid()) {
                ($this->void)($old, $by, 'ТС передана другому держателю');
            }
            // Новому держателю цену продажи назначают заново (26.11.2026): прежняя цена менеджера не встаёт ему в счёт и договор сама. Тому же
            // меняют вывоз — его цена, вознаграждение и счёт остаются (29.12.2026).
            $deal->update(['buyer_id' => $to?->id, 'bid_id' => null, 'garage_payer' => $payer, 'buyer_later' => $later,
                ...(! $same && $to?->holdsAsBuyer() ? ['amount' => null, 'commission' => null] : []),
                // Наша доля по ссылке — у «платит менеджер» не Совкомбанка; держатель сменился — доля та же, плательщик — нет.
                'share' => $keepShare, ...($same ? [] : ['buyer_asked_at' => null])]);
            // Покупатель по договору — клиент прежнего менеджера: новому он не подходит (новый назовёт своего).
            if (! $same) {
                DealContract::where('deal_id', $deal->id)->whereNotNull('buyer_user_id')->update(['buyer_user_id' => null]);
                $car->update(['manager_id' => $to?->id, 'buyer_price' => $to?->holdsAsBuyer() ? $buyerPrice : null]);
            }
            if ($priced) {
                app(SetBuyerPrice::class)($car, $buyerPrice, $by, $lowOk);
            }
            $carry === null ? $this->carrier($offer, $from, $to, $by) : $this->carry($offer, $from, $to, $carry, $by);
            $note = $to ? (trim((string) $note) ?: null) : null;
            // Тот же держатель и только вывоз — записи гаража нет: вывоз пишет свою историю.
            $payerChanged = $payer !== $was->garage_payer || $later !== (bool) $was->buyer_later;
            if (! $same || $payerChanged || $note) {
                $car->log($by, array_filter(['do' => 'holder', 'to' => $same ? null : $to?->name, 'from' => $same ? null : $from?->name,
                    'price' => $to?->holdsAsBuyer() ? $buyerPrice : null, 'payer' => $payerChanged ? $payer->value : null,
                    'later' => $payerChanged && $later ? true : null, 'note' => $note], fn ($v) => $v !== null));
            }

            $deal = $deal->fresh(['offer']);
            // Сменилась ветка маршрута («платим мы» ↔ «платит менеджер») у идущей сделки — этап своей ветки (`Give::handOver`).
            if ($deal->isActive() && $was->isGarageUs() !== $deal->isGarageUs()) {
                $this->give->handOver($offer->fresh(), $was, $deal, $by);
            }
            ($this->sync)($deal->fresh(), $by);
            // Договор ПРАЙМ теперь нужен (машину отдали держателю) — собственник из договора комиссии сам (27.11.2026, Tiggo
            // 890289/2026: при «взяли под себя» договора не было, разбор не звали, и собственника вписывали руками).
            DB::afterCommit(fn () => app(FillCommissionOwner::class)($deal->fresh(['offer.vendor', 'contract'])));
            if ($deal->isActive() && $deal->isCommission()) {
                app(AskBuyer::class)->ask($deal);
            }
            $car = $car->fresh(['deal.offer', 'manager']);
            GarageChanged::dispatch($car);

            DB::afterCommit(function () use ($to, $from, $offer, $same, $note, $by) {
                // Слово держателю — в чат машины с ним от того, кто передал (03.12.2026, владелец); и тому же, когда меняют условия.
                if ($note && $to) {
                    app(PostMessage::class)(app(OpenChat::class)($offer, $to, greet: false), $by, $note);
                }
                if ($same) {
                    return;
                }
                $to?->notify(new GarageHandedNotice($offer, true));
                if ($from && ! $from->is($to)) {
                    $from->notify(new GarageHandedNotice($offer, false));
                }
            });

            return $car;
        });
    }

    /**
     * Прежний держатель сам забирал ТС и ещё не забрал — забирает новый (30.11.2026, Лада 799234/2026: гараж передали
     * Тужикову, а вывоз остался на Мирошникове); «Себе» — вывоз снова ждёт исполнителя.
     */
    private function carrier(Offer $offer, ?User $from, ?User $to, User $by): void
    {
        $t = $offer->unsetRelation('pickupTask')->pickup();
        if (! $t || $t->channel !== Channel::Manager || ! $t->isOpen() || $t->state->picked() || ! $from || $t->executor_id !== $from->id) {
            return;
        }
        if (! $to) {
            app(AssignExecutor::class)->release($t, $by);

            return;
        }
        $t->update(['executor_id' => $to->id, 'assigned_at' => now()]);
        TransportEvent::record($t, 'assigned', $by, ['executor' => $to->id, 'was' => $from->id]);
        TransportAssigned::dispatch($t->fresh(['executor']), $from);
    }

    /**
     * Вывоз, выбранный в шторке (03.12.2026, владелец: «сразу указывать, кто вывозить будет, этот или тот, или передать в
     * логистику»). «Уже у…» и стоянка — `EnsurePickup` с местом и датой. Забрали — ничего. «Сам» — новый держатель исполнителем
     * (прежний вёз сам — его поручение переходит, как у `carrier`). «Логистика» и «Не определено» — поручение менеджеру
     * снимается, вывоз ждёт назначения (у «Не определено» — тихо, `undecided`).
     *
     * @param  array{pickup?: ?string, where?: ?string, at?: ?Carbon}  $c
     */
    private function carry(Offer $offer, ?User $from, ?User $to, array $c, User $by): void
    {
        $ensure = app(EnsurePickup::class);
        $where = $c['where'] ?? 'owner';
        $offer = $offer->fresh();
        if ($where !== 'owner') {
            $ensure($offer, $by, null, $where, false, $c['at'] ?? null);

            return;
        }
        if ($offer->pickedUp()) {
            return;
        }
        $pickup = $c['pickup'] ?? 'later';
        if ($pickup === 'manager' && $to) {
            $this->carrier($offer, $from, $to, $by);
            $ensure($offer->fresh(), $by, $to);

            return;
        }
        $t = Transport::openFor($offer);
        if ($t && $t->channel === Channel::Manager && ! $t->state->picked()) {
            app(AssignExecutor::class)->release($t, $by);
        }
        $ensure($offer->fresh(), $by, null, 'owner', $pickup === 'later', null, logistics: $pickup === 'us');
    }

    /** Меняет ли выбор вывоза что-то у того же держателя: тогда «ТС и так у него» не ошибка. */
    private function carryChanges(Offer $offer, ?User $to, ?array $c): bool
    {
        if ($c === null) {
            return false;
        }
        if (($c['where'] ?? 'owner') !== 'owner') {
            return ! $offer->pickedUp();
        }
        if ($offer->pickedUp()) {
            return false;
        }
        $t = Transport::openFor($offer);
        $now = match (true) {
            ! $t => 'later',
            $t->channel === Channel::Manager && $to && $t->executor_id === $to->id => 'manager',
            $t->channel !== null || ! $t->undecided => 'us',
            default => 'later',
        };

        return $now !== ($c['pickup'] ?? 'later');
    }

    private function check(Car $car, ?User $to): void
    {
        $offer = $car->offer;
        $error = match (true) {
            $to === null && $car->manager_id === null => 'ТС и так взяли под себя',
            $to !== null && $to->id === $car->manager_id => 'ТС и так у него',
            $to === null => null,
            $to->holdsAsBuyer() && ! $to->garageBuyer() => 'Гараж покупателю не включён',
            $to->holdsAsBuyer() && ! $offer->garageToBuyer() => 'У этого поставщика покупателю в гараж не отдать',
            $to->holdsAsBuyer() => null,
            ! $to->isManager() => 'В гараж ТС берёт менеджер или покупатель с гаражом',
            ! $to->canGarage() => 'Гараж менеджеру не включён',
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages(['manager_id' => $error]);
        }
    }
}
