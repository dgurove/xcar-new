<?php

namespace App\Billing;

use App\Offers\Deal;
use App\Offers\Responsibility;
use App\Offers\TabOwner;
use App\Users\User;
use App\Workflow\Outcome;
use Illuminate\Validation\ValidationException;

/**
 * Кто руками отмечает оплату подбора (08.12.2026, владелец: «оплату комиссии, если она не включена в счёт, проставлять может ТОЛЬКО
 * Андрей», «у Кати тоже убрать, только для Андрея и Дмитрия»; «сделка может быть полностью закрыта, но подбор не оплачен — это
 * норма»): владелец и админы из строки «Принимает оплату подбора» в «Ответственных» (`Responsibility::FEE_TAKER`, Андрею —
 * миграцией). Счёт подбора (`ChargeKind::Selection`, отдельно от счёта за ТС) — «Оплата получена…», «Поступила» / «Не поступила»
 * заявки, «Оплачен» в Telegram, «Уже продана» и дата «Оплачено» (подбор тогда остаётся неоплаченным), выход «Оплата получена» шага
 * «Проверка оплаты подбора». Выписка, эквайринг и зачёт идут, как шли: это не ручная отметка.
 */
final class FeeTakers
{
    /** Шаг маршрута, где выход «Оплата получена» и есть отметка оплаты подбора (`Route::selectionSegment`). */
    public const CHECK_STAGE = 'Проверка оплаты подбора';

    public const PAID_EXIT = 'Оплата получена';

    /** Тот же выход у остальных: сделка идёт дальше, подбор остаётся в «Ждём оплату подбора». */
    public const UNPAID_LABEL = 'Дальше без оплаты подбора';

    public static function allows(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isOwner() || ($user->isAdmin() && TabOwner::rows()->where('preset', Responsibility::FEE_TAKER)->where('user_id', $user->id)->isNotEmpty());
    }

    /** Счёт подбора отдельно от счёта за ТС. */
    public static function covers(?Invoice $invoice): bool
    {
        return $invoice?->kind === ChargeKind::Selection;
    }

    /** Этот человек может отметить оплату этого счёта руками. */
    public static function may(?User $user, ?Invoice $invoice): bool
    {
        return ! self::covers($invoice) || self::allows($user);
    }

    public static function guard(?User $user, ?Invoice $invoice, string $key = 'payment'): void
    {
        if (! self::may($user, $invoice)) {
            throw ValidationException::withMessages([$key => self::why()]);
        }
    }

    /** «Оплату подбора отмечает Андрей Кузнецов». */
    public static function why(): string
    {
        $ids = TabOwner::rows()->where('preset', Responsibility::FEE_TAKER)->pluck('user_id')->all();
        $names = $ids ? User::whereIn('id', $ids)->orderBy('id')->pluck('name')->all() : [];

        return 'Оплату подбора отмечает '.($names ? implode(', ', $names) : 'владелец');
    }

    /** Словом в строке заявки: «проверяет Андрей Кузнецов». */
    public static function checker(): string
    {
        return 'проверяет '.mb_substr(self::why(), mb_strlen('Оплату подбора отмечает '));
    }

    /** Выход «Оплата получена» шага «Проверка оплаты подбора» — тоже отметка оплаты. */
    public static function paidExit(?Outcome $exit): bool
    {
        return $exit && $exit->label === self::PAID_EXIT && $exit->loadMissing('from')->from?->name === self::CHECK_STAGE;
    }

    /** У сделки есть неоплаченный счёт подбора. */
    public static function unpaid(?Deal $deal): bool
    {
        return (bool) $deal?->issuedInvoices()->where('kind', ChargeKind::Selection)->where('state', InvoiceState::Issued)->exists();
    }

    /**
     * Выход «Оплата получена» шага проверки подбора у того, кто оплату подбора не отмечает, при неоплаченном подборе: тот же выход
     * (сделка идёт дальше), но словами «Дальше без оплаты подбора» и на кнопке, и в «Истории».
     */
    public static function blindExit(?Outcome $exit, ?Deal $deal, ?User $user): bool
    {
        return self::paidExit($exit) && ! self::allows($user) && self::unpaid($deal);
    }
}
