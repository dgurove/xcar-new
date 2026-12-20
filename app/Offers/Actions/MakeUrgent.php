<?php

namespace App\Offers\Actions;

use App\Live\Publisher;
use App\Live\Topics;
use App\Offers\Binding;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\Slots;
use App\Support\Ago;
use App\Users\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Сделать срочным…» у машины, что уже в продаже (15.12.2026, владелец по AUT-26-1183249: «если уже опубликовано, сделать
 * срочной почему-то нельзя — приходится отменять публикацию и заново выкладывать»). То же, что «Срочно» при публикации
 * (`ScheduleOffer`, `Slots::URGENT`), но поверх идущего приёма: метка `urgent_at|urgent_by`, свой срок приёма (не позже
 * обязывающего), волны всем сразу (`SyncViewers`), громкое `UrgentOfferNotice` каждому, кому машина открыта, — и тем, кому уже
 * писали «Новое предложение» (`NotifyViewers::urgent`), и их покупателям.
 *
 * «Снять срочность» (`calm`) — только метка: волны не пересчитываются (иначе у тех, кому открыли сейчас, машина пропала бы и
 * уведомление отозвалось), срок приёма остаётся.
 */
final class MakeUrgent
{
    public function __construct(private SyncViewers $sync, private NotifyViewers $notify, private Publisher $publish) {}

    /** Можно ли сделать срочной: в продаже, приём идёт, ещё не срочная. */
    public static function allows(Offer $offer): bool
    {
        // Ждёт новую цену продажи (`AskNewPrice`) — машина скрыта, срочной её не сделать (21.12.2026).
        return $offer->state === OfferState::Open && $offer->bids_close_at?->isFuture() && ! $offer->isUrgent() && ! $offer->new_price_at;
    }

    /** «Приём до» по умолчанию: раньшее из нынешнего конца приёма и «через 3 часа», не позже обязывающего. */
    public static function defaultUntil(Offer $offer): Carbon
    {
        $at = Slots::urgentDefault();
        if ($offer->bids_close_at?->isFuture() && $offer->bids_close_at->lt($at)) {
            $at = $offer->bids_close_at->copy();
        }

        return Binding::clampClose($offer, $at);
    }

    /** @return int сколько менеджеров уведомили */
    public function __invoke(Offer $offer, Carbon $until, User $by): int
    {
        $offer = DB::transaction(function () use ($offer, $until, $by) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if (! self::allows($offer)) {
                throw ValidationException::withMessages(['urgent_until' => $offer->isUrgent() ? 'Уже срочное' : 'Сделать срочным можно, пока идёт приём']);
            }
            if ($error = Binding::closeError($offer, $until)) {
                throw ValidationException::withMessages(['urgent_until' => $error]);
            }
            $offer->forceFill(['bids_close_at' => $until, 'urgent_at' => now(), 'urgent_by' => $by->id])->save();
            $offer->log(OfferEventType::Note, $by, ['text' => 'Сделали срочным, приём до '.Ago::day($until, true)]);

            return $offer;
        });
        ($this->sync)($offer);
        $sent = $this->notify->urgent($offer);
        // Сайт: карточка уходит в ленту «Срочно» у всех, кому открыта.
        $this->publish->card($offer->number, Topics::CATALOG);

        return $sent;
    }

    public function calm(Offer $offer, User $by): void
    {
        DB::transaction(function () use ($offer, $by) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if ($offer->urgent_at === null) {
                return;
            }
            $offer->forceFill(['urgent_at' => null, 'urgent_by' => null])->save();
            $offer->log(OfferEventType::Note, $by, ['text' => 'Сняли срочность']);
        });
        $this->publish->card($offer->number, Topics::CATALOG);
    }
}
