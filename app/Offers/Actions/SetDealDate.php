<?php

namespace App\Offers\Actions;

use App\Billing\Actions\RecordPayment;
use App\Billing\PaymentSource;
use App\Offers\Deal;
use App\Offers\DealDates;
use App\Offers\DealState;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Users\User;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Правка «Продано» / «Оплачено» нажатием во «Все» (14.11.2026, `DealDates`): дата — то, что было на деле, и система идёт за ней:
 * — «Продано» поставили, а наши счета не оплачены — оплачиваются этой датой (иначе «Нам должны» врал бы); очистить оплаченное
 *   системой нельзя — оплату отменяют в «Деньгах» сделки;
 * — «Оплачено» поставили на шаге нашей оплаты поставщику — шаг проходит выходом сотрудника с этой датой; очистили у закрытой,
 *   что прошла оплату поставщику, — сделка снова в работе на этом шаге (`ReopenDeal`).
 */
final class SetDealDate
{
    public function __construct(private RecordPayment $pay, private TakeExit $take, private ReopenDeal $reopen) {}

    /**
     * @param  ?User  $by  null — система (выписка, `StampDealMoney`): дата не помечается «руками», счета не трогаются
     * @param  ?string  $why  откуда — в «Историю» («по выписке Сбера, платёжка № 512»)
     * @param  ?string  $doc  номер платёжки — в поле шага оплаты поставщику
     */
    public function __invoke(Deal $deal, string $what, ?Carbon $at, ?User $by, ?string $why = null, ?string $doc = null): Deal
    {
        return DB::transaction(function () use ($deal, $what, $at, $by, $why, $doc) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            $offer = Offer::findOrFail($deal->offer_id);
            $deal->setRelation('offer', $offer);
            $column = $what === DealDates::SOLD ? DealDates::soldColumn($deal) : DealDates::paidColumn($deal);
            if (! $column || ! in_array($deal->state, [DealState::Active, DealState::Done], true)) {
                throw ValidationException::withMessages(['at' => 'У этой сделки такой даты нет']);
            }
            $was = $deal->{$column};
            $at = $at ? ($at->isToday() ? now() : $at->copy()->setTime(12, 0)) : null;
            // Та же дата (или снова пусто) — ничего не делаем и в «Историю» не пишем.
            if ($was?->toDateString() === $at?->toDateString()) {
                return $deal;
            }

            if ($by && $what === DealDates::SOLD && $column === 'paid_in_at') {
                if ($at && ! $was) {
                    // Подбор — только принимающий оплату подбора (08.12.2026, `FeeTakers`): у остальных он остаётся неоплаченным.
                    foreach (MarkSoldDeal::unpaid($deal)->filter(fn ($b) => \App\Billing\FeeTakers::may($by, $b)) as $bill) {
                        ($this->pay)($bill, $by, $bill->remaining(), $at, PaymentSource::Bank, note: 'Оплачено: дата во «Все»');
                    }
                    $deal->refresh()->setRelation('offer', $offer);
                } elseif (! $at && $deal->fullyPaid()) {
                    throw ValidationException::withMessages(['at' => 'Счета оплачены — оплату отменяют в «Деньгах» сделки']);
                }
            }
            if ($by && $what === DealDates::PAID && ! $at && $was && $deal->state === DealState::Done && ReopenDeal::allows($deal, $by)) {
                // Закрытая: оплата поставщику снова впереди — сделка возвращается на этот шаг.
                $step = ReopenDeal::stages($deal)->last(fn ($row) => $row['stage']->paysOut())['stage'] ?? null;
                if ($step) {
                    return ($this->reopen)($deal, $step, $by, undoSold: false);
                }
            }
            // Вписанное человеком выписка больше не трогает (`StampDealMoney`).
            $hand = $by ? array_values(array_unique([...($deal->dates_by_hand ?? []), $column])) : $deal->dates_by_hand;
            $deal->refresh()->forceFill([$column => $at, 'dates_by_hand' => $hand])->save();
            $offer->log(OfferEventType::Note, $by, ['text' => ($what === DealDates::SOLD ? 'Продано' : 'Оплачено поставщику').': '
                .($was?->format('d.m.Y') ?? 'нет').' → '.($at?->format('d.m.Y') ?? 'нет').($why ? ', '.$why : '')]);

            // Оплатили поставщику, а сделка на шаге нашей оплаты — шаг проходит («Поставщику оплачено» с этой датой).
            if ($what === DealDates::PAID && $at && $this->passPaid($deal, $offer, $at, $by, $doc)) {
                $deal->refresh()->forceFill([$column => $at])->save();
            }

            // «Продано» вписали руками, а счёта нет (или «страховой напрямую» — дату оплаты) — деньги пришли, шаг оплаты
            // проходит (`MoneyIn`, 17.11.2026).
            if ($by && $what === DealDates::SOLD && $at && $deal->isActive()) {
                app(MoneyIn::class)($deal->fresh()->setRelation('offer', $offer->fresh()), $by);
            }

            return $deal->fresh();
        });
    }

    /**
     * Поставщику заплачено, а сделка на шаге нашей оплаты — «Поставщику оплачено» с датой и номером платёжки в полях шага.
     * Зовут и вписанная дата, и вход на шаг, когда заплатили раньше (`AdvanceOnPayment::entered`, аудит 17.11.2026: перевели
     * поставщику до «Договор получен» — шаг ждал руки). @return bool прошёл ли шаг
     */
    public function passPaid(Deal $deal, Offer $offer, Carbon $at, ?User $by, ?string $doc = null): bool
    {
        $stage = $offer->stage();
        if (! $deal->isActive() || ! $stage?->paysOut() || ! ($exit = $stage->exitsFor(Actor::Staff, $deal)->first(fn ($e) => ! $e->to?->block?->isDeadEnd()))) {
            return false;
        }
        // Поля шага: дата — первое, номер платёжки — поле со словом «номер» / «платёж».
        $out = [];
        foreach ($stage->payFields() as $i => $f) {
            $isNo = preg_match('/номер|№/iu', $f['label']);
            $value = $isNo ? $doc : ($i === 0 || preg_match('/дат/iu', $f['label']) ? $at->translatedFormat('j F Y') : null);
            $value && $out[$f['label']] = $value;
        }
        ($this->take)($offer, $exit, Actor::Staff, $by, $out ? ['out' => $out] : []);

        return true;
    }
}
