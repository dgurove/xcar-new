<?php

namespace App\Offers\Actions;

use App\Billing\Actions\RecordPayment;
use App\Billing\ChargeKind;
use App\Billing\FeeGate;
use App\Billing\FeeTakers;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\PaymentSource;
use App\Logistics\Actions\Cancel;
use App\Logistics\Transport;
use App\Offers\CarPlace;
use App\Offers\Deal;
use App\Offers\DealDates;
use App\Offers\FastForward;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Park\Actions\MarkSold;
use App\Park\VehicleState;
use App\Support\Money;
use App\Users\User;
use App\Workflow\Actions\PlaceOnStage;
use App\Workflow\Actions\SetCarPlace;
use App\Workflow\PositionMemo;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Уже продана…» (14.11.2026, владелец: «очень много тачек в системе, которые уже проданы давно, а мы не понимаем, как их в
 * завершённые перевести», «пиздец неудобно все шаги прокликивать»): шаги сделки проходятся одним нажатием — главной дорогой
 * (`FastForward`) до закрытия или до первого шага, который правда не сделан:
 * — договор «Ещё нет» — встаёт на шаге договора (`Stage::aboutContract`), дальше обычным ходом, данные покупателя нужны;
 * — поставщику «Ещё нет» — на шаге нашей оплаты поставщику (`Stage::paysOut`).
 * Договор «Подписан» — отметка `contract_signed_at` (`MarkContractSigned::mark`). Деньги менеджера «Да» — каждый наш
 * неоплаченный счёт сделки оплачен (`RecordPayment`, пока сделка идёт — вознаграждение встанет само), «Нет» — счета висят
 * («Оплаты → Нам должны»). Закрытие: вывоз, что ещё не начали, отменён («Вывоз не нужен»), стоит на нашей парковке —
 * выдача (`MarkSold`), иначе ТС у покупателя; сделка закрыта датой продажи, без уведомлений (давно проданная).
 * Подбор не оплачен (25.12.2026, `Billing\FeeGate`) — договор, вывоз и ТС отмечаются так же, а сделка встаёт на «Оплату подбора».
 */
final class MarkSoldDeal
{
    /** Сделки, по которым «Уже продана» пишет оплаты прямо сейчас. @var array<int, true> */
    private static array $paying = [];

    /**
     * Оплату пишет «Уже продана» — деньги шаг не двигают (`AdvanceOnPayment`, `StampDealMoney`): куда встать, решает она сама, одним
     * входом и тихо. Иначе на шаге подбора оплата закрывала сделку с уведомлениями, и следом — «Уже продана» второй раз.
     */
    public static function paying(?int $dealId): bool
    {
        return isset(self::$paying[$dealId]);
    }

    public function __construct(private PlaceOnStage $place, private RecordPayment $pay, private AgreeDeal $agree,
        private MarkSold $markSold, private SetCarPlace $carPlace, private Cancel $cancel) {}

    public static function allows(?Deal $deal, ?User $by = null): bool
    {
        return $deal?->isActive() && ! $deal->isAuction() && ! $deal->isParallel() && $deal->offer?->state === OfferState::Sold
            && (! $by || $by->canEditDeals());
    }

    /** Куда встанет сделка при ответах — для шторки и самого действия. */
    public static function run(Deal $deal, bool $signed, bool $supplierPaid): ?FastForward
    {
        $stage = $deal->offer?->stage()?->loadMissing('workflow');
        if (! $stage) {
            return null;
        }
        $stop = fn (Stage $s) => (! $signed && $s->aboutContract()) || (! $supplierPaid && $s->paysOut());

        return $stop($stage) ? FastForward::here($stage) : FastForward::from($deal, $stage, $stop);
    }

    /** Наши неоплаченные счета менеджеру по сделке. */
    public static function unpaid(Deal $deal): Collection
    {
        return $deal->issuedInvoices()->where('state', InvoiceState::Issued)->get()
            ->filter(fn (Invoice $i) => $i->remaining() > 0.005)->values();
    }

    /** Впереди есть наша оплата поставщику, а её ещё не отметили — вопрос «Поставщику оплачено». */
    public static function asksSupplier(Deal $deal): bool
    {
        return ! $deal->supplier_paid_at && (self::run($deal, true, true)?->passesSupplierPayout() ?? false);
    }

    public function __invoke(Deal $deal, User $by, bool $signed, ?bool $managerPaid, ?bool $supplierPaid, Carbon $soldOn): Deal
    {
        $at = $soldOn->isToday() ? now() : $soldOn->copy()->setTime(12, 0);

        return DB::transaction(function () use ($deal, $by, $signed, $managerPaid, $supplierPaid, $at) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            if (! self::allows($deal, $by)) {
                throw ValidationException::withMessages(['deal' => 'Отметить проданной эту сделку нельзя']);
            }
            $offer = Offer::findOrFail($deal->offer_id);
            $deal->setRelation('offer', $offer);
            $stage = $offer->stage();
            $run = self::run($deal, $signed, $supplierPaid !== false);
            if (! $stage || ! $run?->stop) {
                throw ValidationException::withMessages(['deal' => 'Маршрут сделки дальше не идёт, шаг нужно провести вручную']);
            }
            $closes = $run->closes();
            // Продана и договор подписан — ТС у покупателя, даже если сделка ещё ждёт нашей оплаты поставщику.
            $handed = $closes || $signed;
            $open = $handed ? Transport::openFor($offer) : null;
            if ($open && (! $open->isPickup() || $open->taken())) {
                throw ValidationException::withMessages(['deal' => 'ТС везут, сначала нужно закрыть вывоз']);
            }

            // Счета встают при согласовании — прыжок мимо него их бы не поставил (`EnterStage` ставит только по пути).
            ($this->agree)($deal, $by);
            $deal->refresh()->setRelation('offer', $offer);
            $bills = self::unpaid($deal);
            // Снимок для «Вернуть сделку в работу» (`ReopenDeal`): что сделала именно она, то и откатывается.
            $snap = ['deal' => $deal->id, 'from' => $stage->id, 'place' => $offer->car_place?->value, 'payments' => []];
            // Долг держит только выставленный счёт («Нам должны» — по счетам, `DealDebt`): без него «долг» потерялся бы молча.
            // Ждём один подбор — его держит шаг (`FeeGate`), счёт для этого не нужен; деньги за ТС через нас без счёта — нужен.
            $carBill = $deal->paid_in_at || ! $deal->schemeOf()->paysCar() || $deal->issuedInvoices()->where('kind', ChargeKind::Sale)->where('state', '!=', InvoiceState::Void)->exists();
            if ($managerPaid === false && $bills->isEmpty() && ! ($carBill && FeeGate::holds($deal))) {
                throw ValidationException::withMessages(['deal' => 'У менеджера нет счёта, поэтому долг не записать. Нужно выставить счёт в «Деньгах» сделки или выбрать «Да»']);
            }
            // Подбор отмечает только принимающий оплату подбора (08.12.2026, `FeeTakers`): у остальных «Да» оплачивает счёт за ТС, а
            // подбор остаётся неоплаченным, и сделка встаёт на «Оплату подбора» (25.12.2026, `FeeGate`).
            $paying = $bills->filter(fn (Invoice $b) => FeeTakers::may($by, $b))->values();
            $feeLeft = $managerPaid && $paying->count() < $bills->count();
            if ($managerPaid) {
                self::$paying[$deal->id] = true;
                try {
                    foreach ($paying as $bill) {
                        $snap['payments'][] = ($this->pay)($bill, $by, $bill->remaining(), $at, PaymentSource::Bank, note: 'Уже продана: оплачено вне системы')->id;
                    }
                } finally {
                    unset(self::$paying[$deal->id]);
                }
                // Оплата меняет даты сделки — дальше работаем со свежей.
                $deal->refresh()->setRelation('offer', $offer);
                // Счёта нет (ПРАЙМ без покупателя), а «заплатил» сказал человек — «Продано» его датой, руками: оплаты, по которой
                // `StampDealMoney` её бы поставил, нет.
                if ($paying->isEmpty() && DealDates::soldColumn($deal) === 'paid_in_at' && ! $deal->paid_in_at) {
                    $deal->forceFill(['paid_in_at' => $at, 'dates_by_hand' => array_values(array_unique([...($deal->dates_by_hand ?? []), 'paid_in_at']))])->save();
                }
            }
            $stamps = array_filter([
                'supplier_paid_at' => ! $deal->supplier_paid_at && $run->passesSupplierPayout() ? $at : null,
                'prepaid_at' => ! $deal->prepaid_at && $run->passesPayment() ? $at : null,
            ]);
            $stamps && $deal->forceFill($stamps)->save();
            $snap['stamps'] = array_keys($stamps);
            if ($signed && ! $deal->contractSigned()) {
                MarkContractSigned::mark($deal, $by, $at);
                $snap['contract'] = true;
            }

            if ($handed) {
                if ($open) {
                    $snap['transport'] = ['id' => $open->id, 'state' => $open->state->value];
                    ($this->cancel)($open, $by, 'Уже продана: вывоз не нужен', system: true);
                }
                $vehicle = $offer->parkVehicle()->first();
                if ($vehicle && in_array($vehicle->state, [VehicleState::Stored, VehicleState::Expected], true)) {
                    ($this->markSold)($vehicle, $by, $at, $deal->buyer?->name, null);
                    $snap['vehicle'] = $vehicle->id;
                } else {
                    ($this->carPlace)($offer->fresh(), CarPlace::Buyer, $by);
                }
            }

            // Закроется ли — уже после записи оплат: не оплачен подбор — вместо закрытия «Оплата подбора» (дверь — в `EnterStage`).
            $held = $closes && FeeGate::holds($deal);
            $closes = $closes && ! $held;
            $end = $held ? FeeGate::PAY_STAGE : ($closes ? null : $run->stop->name);

            $offer->log(OfferEventType::Note, $by, ['text' => self::summary($signed, $managerPaid, $managerPaid ? $paying : $bills, $run, $at, $feeLeft || $held, $end), 'sold' => $snap]);
            // Уже стоит на подборе и он не оплачен — остаётся на нём, просьба об оплате живёт.
            if ($held && FeeGate::isStep($stage)) {
                return $deal->fresh();
            }
            Requirement::closeOpen($deal, $stage->id, ['closed_by' => 'staff', 'by' => $by->id, 'exit' => 'Уже продана']);
            if ($run->stop->id !== $stage->id) {
                ($this->place)($offer->fresh(), $run->stop, $by, payload: ['label' => 'Уже продана', 'undo' => false, ...($closes ? ['quiet' => true] : [])]);
            }
            // Дата продажи — только у закрытой маршрутом сделки: `closed_at` и есть закрытие (16.11.2026), на идущей он закрыл бы
            // её мимо машины.
            if ($closes) {
                if ($deal->refresh()->closed_at !== null) {
                    $deal->forceFill(['closed_at' => $at])->save();
                }
                $offer->positions()->where('track', Track::Sale->value)->update(['deadline_at' => null, 'waits_for' => null]);
                PositionMemo::forget($offer->id);
            }

            return $deal->fresh();
        });
    }

    /** «Уже продана 12.11: договор подписан, менеджер заплатил 120 000 ₽, поставщику оплачено. Сделка закрыта». */
    private static function summary(bool $signed, ?bool $managerPaid, Collection $bills, FastForward $run, Carbon $at, bool $feeLeft, ?string $end): string
    {
        $sum = (int) round($bills->sum(fn (Invoice $i) => $i->remaining()));
        $parts = array_filter([
            $signed ? 'договор подписан' : 'договор ещё не подписан',
            $managerPaid === null || ! $sum ? null : ($managerPaid ? 'менеджер заплатил '.Money::rub($sum) : 'долг менеджера '.Money::rub($sum)),
            $feeLeft ? 'подбор не оплачен' : null,
            $run->passesSupplierPayout() ? 'поставщику оплачено' : null,
        ]);

        return 'Уже продана '.$at->format('d.m').': '.implode(', ', $parts).'. '.($end === null ? 'Сделка закрыта' : 'Сделка встала на «'.$end.'»');
    }
}
