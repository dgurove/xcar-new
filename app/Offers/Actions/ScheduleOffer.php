<?php

namespace App\Offers\Actions;

use App\Offers\Offer;
use App\Offers\Binding;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\Slots;
use App\Users\User;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * «Выставить в продажу» с выбором времени (владелец 03.10.2026): сейчас — как раньше, иначе в слот 16:00 — ближайший или следующий.
 * Готовность проверяется сразу, а не в 16:00; срок приёма не хранится — его посчитает публикация от слота.
 */
final class ScheduleOffer
{
    public function __construct(private ChangeOfferState $change) {}

    /** `batch` — пачкой из «Оцененных»: «сейчас» без уведомления на каждое, часы соберут одно «Опубликовано N». */
    public function __invoke(Offer $offer, string $when, User $by, bool $batch = false, ?Carbon $until = null): Offer
    {
        if (! in_array($offer->state, [OfferState::Draft, OfferState::Gallery], true)) {
            throw ValidationException::withMessages(['state' => 'Выставить в продажу можно черновик или галерею']);
        }
        // Оценили менеджеры, а эксклюзив за оценку не решён (24.11.2026, `Exclusive::undecided`): решают в шторке, до этой двери
        // (`Exclusive::decideFrom`); пачка без шторки такую машину не выставляет. Перенос стоящей в слоте — не публикация: решать
        // там негде (шторка «Перенести» без выбора), поставленные до 24.11 иначе не сдвинуть.
        if (! $offer->isScheduled() && \App\Offers\Exclusive::undecided($offer)->isNotEmpty()) {
            throw \App\Offers\Exclusive::unanswered();
        }
        // «Срочно» (12.10.2026): сейчас, свой срок приёма, всем сразу (`SyncViewers`), громкое уведомление
        // (`NotifyViewers` → `UrgentOfferNotice`). Срок и метка — записью до перехода: публикация будущий срок не трогает,
        // волны и рассылка читают метку.
        if ($when === Slots::URGENT) {
            ChangeOfferState::assertReady($offer);
            // Приём не позже срока обязывающего предложения (`Binding`): вписанный позже — ошибка, по умолчанию — подрезан.
            if ($error = Binding::closeError($offer, $until)) {
                throw ValidationException::withMessages(['urgent_until' => $error]);
            }
            $offer->forceFill(['bids_close_at' => $until ?? Binding::clampClose($offer, Slots::urgentDefault()), 'urgent_at' => now(), 'urgent_by' => $by->id])->save();

            return ($this->change)($offer, OfferState::Open, $by);
        }
        $at = Slots::at($when);
        // Выйти в продажу позже срока обязывающего — приём начнётся, когда поставщик цену уже не держит.
        if ($at && ($limit = Binding::closeLimit($offer)) && $at->gt($limit)) {
            throw ValidationException::withMessages([str_starts_with($when, Slots::DAY) ? 'day' : 'when' => 'Публикация не позже срока обязывающего предложения: '.Binding::date($limit)]);
        }
        if (! $at) {
            // «Сейчас» — 3 дня с выхода, как обещает «Показ» (`SaleTerm::publishAt`, 21.12.2026); вписанный будущий срок остаётся.
            if (! $offer->bids_close_at?->isFuture()) {
                $offer->forceFill(['bids_close_at' => \App\Offers\SaleTerm::publishAt($offer, now())])->save();
            }

            return ($this->change)($offer, OfferState::Open, $by, batch: $batch);
        }
        ChangeOfferState::assertReady($offer);
        // В слоте — во вкладке «Публикация», а не «На аукцион», из какой бы двери ни поставили.
        $offer->forceFill(['slot_at' => $at, 'slot_by' => $by->id, 'auction_at' => null])->save();
        $offer->log(OfferEventType::Scheduled, $by, ['at' => $at->toDateTimeString()]);
        // Отправили в продажу — корректировки менеджеров больше не нужны (владелец 11.10.2026: «можно и пока не ответили»).
        app(CloseEstimates::class)($offer, $by);

        return $offer;
    }
}
