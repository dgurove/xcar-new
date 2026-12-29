<?php

namespace App\Offers;

use App\Offers\Actions\ReturnToSale;
use App\Users\User;
use Illuminate\Validation\ValidationException;

/**
 * Что с продажей ТС может сотрудник (29.12.2026, владелец: Алине и Лизе цену продажи, публикацию и «Отдать»; подтверждения
 * принимает «только Андрей»). Админу можно всё, модератору с галкой `CrmArea::Sale` то, что ещё не ждёт решения админа. Одна дверь
 * для окна (`CarView`), полей, маршрутов (`offer.edit:sell`) и «Отдать» (`GiveController`, `Give`).
 */
final class Selling
{
    private const STATES = [OfferState::Draft, OfferState::Gallery, OfferState::Open];

    /** Цена продажи, показ, публикация, слот, срок приёма. */
    public static function opens(?User $user, Offer $offer): bool
    {
        if ($user?->canManageCrm()) {
            return true;
        }

        return self::reaches($user, $offer) && ! ReturnToSale::unsold($offer);
    }

    /** «Отдать» до сделки. С живым подтверждением нет: выбирает между ними админ. */
    public static function gives(?User $user, Offer $offer): bool
    {
        return in_array($offer->state, self::STATES, true)
            && ($user?->canManageCrm() || (self::reaches($user, $offer) && ! self::confirmed($offer)));
    }

    /** «Снять с продажи»: подтверждения при этом отклоняются, поэтому с ними тоже решает админ. */
    public static function withdraws(?User $user, Offer $offer): bool
    {
        return $offer->state === OfferState::Open && self::opens($user, $offer) && ($user->canManageCrm() || ! self::confirmed($offer));
    }

    /** Почему кнопок нет: строкой в окне машины. Админу и модератору без галки null. */
    public static function waits(?User $user, Offer $offer): ?string
    {
        if (! $user?->canSell() || $user->canManageCrm() || ! in_array($offer->state, self::STATES, true)) {
            return null;
        }

        return match (true) {
            self::confirmed($offer) => 'Есть подтверждения, решает '.self::boss('bids'),
            self::refused($offer) => 'Отказ от сделки, решает '.self::boss('refused'),
            ReturnToSale::unsold($offer) => 'Без подтверждений, вернуть в продажу может '.self::boss('done'),
            default => null,
        };
    }

    /** Под замком предложения: подтверждение пришло, пока у модератора была открыта шторка. */
    public static function assertGives(User $user, Offer $offer): void
    {
        if ($user->canManageCrm() || ! $user->isModerator() || ! in_array($offer->state, self::STATES, true)) {
            return;
        }
        if (! self::gives($user, $offer)) {
            throw ValidationException::withMessages(['state' => self::waits($user, $offer) ?? 'Отдать это ТС может администратор']);
        }
    }

    private static function reaches(?User $user, Offer $offer): bool
    {
        return (bool) $user?->canSell() && in_array($offer->state, self::STATES, true) && ! $offer->onAuction() && ! self::refused($offer);
    }

    private static function refused(Offer $offer): bool
    {
        return $offer->state === OfferState::Open && $offer->refused_at && ! $offer->lapse_since;
    }

    /** Живое подтверждение: из прочитанных (окно ТС) или прямым запросом, а не `Offer::hasActiveBids`: тот помнит ответ весь запрос. */
    public static function confirmed(Offer $offer): bool
    {
        return $offer->relationLoaded('bids') ? $offer->bids->contains('state', BidState::Active)
            : Bid::where('offer_id', $offer->id)->where('state', BidState::Active)->exists();
    }

    /** Кто решает: ответственный за вкладку («Настройки → Ответственные»). */
    private static function boss(string $tab): string
    {
        return collect(TabOwner::owners()[$tab] ?? [])->first(fn (User $u) => $u->canManageCrm())?->name ?? 'администратор';
    }
}
