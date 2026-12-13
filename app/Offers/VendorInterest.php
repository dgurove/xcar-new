<?php

namespace App\Offers;

use App\Billing\Robot;
use App\Mail\Direction;
use App\Mail\Message;
use App\Notifications\Notify;
use App\Notifications\VendorInterestNotice;
use App\Offers\Actions\ReturnToSale;
use App\Users\User;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Интерес поставщику без сделки (13.12.2026, владелец: «проявили интерес Альфе, но кому-то конкретному пока в сделку не отдали»;
 * «я бы это в „Есть подтверждения“ засунул — это подтверждение от Альфы»; ответ — «отдать или выставить»). Одна дверь:
 * - `canSend` / `letterUrl` — «Выразить интерес поставщику» у черновика после приёма без подтверждений: окно письма о покупке
 *   (`InterestLetter`, по закупочной), второй раз нельзя (`InterestLetter::blockError`);
 * - `sent` — письмо ушло без сделки (`MailController::send`): `offers.vendor_interest_at`, машина во вкладке «Есть подтверждения»
 *   группой «Ждём ответа поставщика» (`OfferController::scopeFor`, `PICK_GROUP`);
 * - `onLetter` — письмо поставщика после него (и «ГОТС поступили на реализацию…»): `vendor_ready_at`, группа «Поставщик ответил»,
 *   сотрудникам сделок уведомление; в «Заполнить цену продажи» не будит (`ReviveClosed::wakes`);
 * - `intoDeal` — отдали менеджеру (`Give`): письмо о покупке шаг засчитывает сам (`MarkSupplierLetter::already`), а с ответом
 *   поставщика шаг проходит и «Поставщик согласовал» — дальше «Беру в работу» и «Подтверждаем актуальность»;
 * - метки снимаются, когда черновик ушёл в продажу, сделку или архив (`Offer::saving`).
 */
final class VendorInterest
{
    /** Черновик ждёт поставщика после нашего интереса (или уже с ответом). */
    public static function waiting(Offer $offer): bool
    {
        return $offer->vendor_interest_at !== null && $offer->state === OfferState::Draft;
    }

    /** Шаг письма о покупке маршрута поставщика; нет — интерес без сделки ему не пишут. */
    public static function stage(Offer $offer): ?Stage
    {
        $id = InterestLetter::templateId();

        return $id ? $offer->vendor?->workflow(Track::Sale)?->stages()->where('template_id', $id)->first() : null;
    }

    /** «Выразить интерес поставщику»: черновик после приёма без подтверждений, интерес ещё не выражали, письма о покупке не было. */
    public static function canSend(Offer $offer, ?User $user): bool
    {
        return (bool) $user?->canEditDeals() && ReturnToSale::unsold($offer) && ! $offer->vendor_interest_at
            && self::stage($offer) !== null && InterestLetter::blockError($offer) === null;
    }

    public static function letterUrl(Offer $offer): ?string
    {
        return ($stage = self::stage($offer)) ? $offer->vendorLetterUrl($stage) : null;
    }

    /** Письмо о покупке ушло, а сделки нет — интерес выражен (`MailController::send`). */
    public static function sent(Offer $offer, Message $message, User $by): void
    {
        $offer = $offer->fresh();
        if (! $offer || $offer->vendor_interest_at || $offer->deal()->active()->exists() || ! ReturnToSale::unsold($offer)) {
            return;
        }
        $offer->forceFill(['vendor_interest_at' => $message->sent_at ?? $message->date_at ?? now(), 'vendor_ready_at' => null, 'vendor_ready_message_id' => null])->save();
        $offer->log(OfferEventType::Note, $by, ['text' => 'Интерес выражен поставщику по '.\App\Support\Money::rub((int) $offer->floor_price), 'letter' => $message->id]);
    }

    /** Письмо поставщика после интереса — его ответ. true — разобрали тут (машину в «цену продажи» не будить). */
    public static function onLetter(Offer $offer, Message $message): bool
    {
        if (! self::waiting($offer) || $message->direction !== Direction::In || ! $message->date_at
            || $message->date_at->lte($offer->vendor_interest_at) || ! SupplierLetters::isReply($message)) {
            return self::waiting($offer) && $message->direction === Direction::In;
        }
        if ($offer->vendor_ready_at) {
            return true;
        }
        try {
            $offer->forceFill(['vendor_ready_at' => $message->date_at, 'vendor_ready_message_id' => $message->id])->save();
            $offer->log(OfferEventType::Note, null, ['text' => ($offer->vendor?->name ?? 'Поставщик').' ответил на интерес', 'letter' => $message->id]);
            Notify::toDeals(new VendorInterestNotice($offer, $message));
        } catch (Throwable $e) {
            Log::warning('Ответ поставщика на интерес не отмечен', ['offer' => $offer->id, 'error' => $e->getMessage()]);
        }

        return true;
    }

    /** Письмо ответа поставщика — для строки «Ответила 15.12: …». */
    public static function reply(Offer $offer): ?Message
    {
        return $offer->vendor_ready_message_id ? Message::find($offer->vendor_ready_message_id) : null;
    }

    /**
     * Ответ поставщика, если он был, — до ухода машины в сделку (`Give` читает до смены состояния: метки снимает `Offer::saving`).
     *
     * @return array{at: \Illuminate\Support\Carbon, letter: ?int}|null
     */
    public static function readyOf(Offer $offer): ?array
    {
        return self::waiting($offer) && $offer->vendor_ready_at ? ['at' => $offer->vendor_ready_at, 'letter' => $offer->vendor_ready_message_id] : null;
    }

    /** Сделка из машины с ответом поставщика: шаг письма о покупке проходит «Поставщик согласовал» от системы. */
    public static function intoDeal(Offer $offer, ?array $ready): void
    {
        if (! $ready) {
            return;
        }
        try {
            $position = $offer->unsetRelation('positions')->position(Track::Sale);
            $stage = $position?->stage;
            if (! $stage || ! InterestLetter::isTemplate($stage->template_id)) {
                return;
            }
            $exit = $stage->exits()->where('actor', Actor::Staff->value)->get()->first(fn ($x) => $x->to && ! $x->isRetreat() && $x->to->name !== 'Отказ поставщика'
                && mb_stripos($x->label, 'отказ') === false);
            if ($exit) {
                app(TakeExit::class)($offer, $exit, Actor::Staff, Robot::user(), ['label' => $exit->label.', по письму поставщика '.$ready['at']->format('d.m'), 'letter' => $ready['letter']]);
            }
        } catch (Throwable $e) {
            Log::warning('Шаг письма о покупке не прошёл по ответу на интерес', ['offer' => $offer->id, 'error' => $e->getMessage()]);
        }
    }
}
