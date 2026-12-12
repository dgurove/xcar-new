<?php

namespace App\Offers\Actions;

use App\Cars\Settlement;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Offers\Signing;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Город подписания договора у поставщика (25.11.2026, `deals.signing_settlement_id`): менеджер на шаге оплаты (без него документ
 * об оплате не уходит) или сотрудник. Москва — по записи; другой город, а сделка уже на «Время подписания» или «Записи» — шаги записи
 * проходятся (`SkipSigningBooking`).
 * Поменять можно до подтверждённой записи (11.12.2026, владелец: «выбрал дату, потом передумал — подписание в регионе»): другой город —
 * предварительный день и вопрос о нём снимаются (без записи дня нет); снова Москва, а поставщик готовит договор, — вопрос о дне заново
 * (`AskSigningTime`).
 */
final class SetSigningCity
{
    public function __construct(private SkipSigningBooking $skip) {}

    public function __invoke(Deal $deal, Settlement $city, User $by): Deal
    {
        if (! $deal->isActive()) {
            throw ValidationException::withMessages(['signing_city' => 'Сделка уже не идёт']);
        }
        if ($deal->signing_at !== null || $deal->contractSigned()) {
            throw ValidationException::withMessages(['settlement_id' => 'Запись уже подтверждена, другой город можно выбрать через чат сделки']);
        }
        DB::transaction(function () use ($deal, $city, $by) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            if ($deal->signing_settlement_id === $city->id) {
                return;
            }
            $deal->forceFill(['signing_settlement_id' => $city->id]);
            // Не Москва — без записи: предварительного дня и вопроса о нём нет (смотрим уже на новый город).
            if (! $deal->signsByAppointment()) {
                $deal->forceFill(['signing_wish' => null, 'signing_declined' => null, 'signing_asked_at' => null]);
            }
            $deal->save();
            $deal->offer?->log(OfferEventType::Note, $by, ['text' => 'Город подписания: '.$city->name.($deal->signsByAppointment() ? ', по записи' : ', без записи, в рабочее время')]);
            ($this->skip)($deal, $by);
            // Снова Москва, а поставщик готовит договор — спросить предварительный день (чат и уведомление, если ещё не спрашивали).
            if ($deal->signsByAppointment() && Signing::asksTime($deal->offer?->position()?->stage?->loadMissing('exits.to.exits'))) {
                app(AskSigningTime::class)($deal);
            }
            // Ход сделки в чате (03.12.2026, `ManagerSays`): город назвал сам менеджер — его сообщением, сотрудник за него — «За
            // менеджера: …» (12.12.2026: строки «✓ Подписание в г. …, без записи» под вопросом о дне больше нет).
            $own = $by->id === $deal->buyer_id;
            if ($deal->offer && $deal->buyer && ($own || $by->canEditDeals())) {
                $said = 'Подпишем '.SkipSigningBooking::in($city->name).($deal->signsByAppointment() ? '' : ', без записи');
                \App\Chats\ManagerSays::post($deal->offer, $by, $own ? $said : 'За менеджера: '.$said, null, [], $deal->buyer);
            }
        });

        return $deal->fresh();
    }
}
