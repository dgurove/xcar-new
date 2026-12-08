<?php

namespace App\Offers\Actions;

use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Offers\Signing;
use App\Users\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Время, что предложил поставщик, покупателю не подходит (01.12.2026, владелец: «если менеджер ответит нет — пишем в страховую,
 * чтобы предложили другое время»): «Ни одно не подходит» на шаге и «Не подходит» в чате. Его время уходит в `signing_declined`,
 * «Время подписания» проходит «Время согласовано» (как `SaveSigningWish::pass`) — сделка на «Записи на подписание», и письмо
 * «предложите другое время» — окном письма шага (`Signing::letterTemplate`, само не уходит с 08.12.2026). Менеджер или сотрудник за него (`staff`).
 */
final class DeclineSigningSlots
{
    public function __construct(private SaveSigningWish $wish) {}

    public function __invoke(Deal $deal, User $by, bool $staff = false): Deal
    {
        $slots = Signing::slots($deal);
        $stage = $deal->offer?->position()?->stage?->loadMissing('exits');
        if (! $deal->isActive() || $slots->isEmpty() || ! Signing::picks($stage)) {
            throw ValidationException::withMessages(['at' => 'Время уже выбрано']);
        }

        return DB::transaction(function () use ($deal, $by, $slots, $staff) {
            $deal->update([
                'signing_declined' => $slots->map(fn (Carbon $c) => $c->copy()->timezone('Europe/Moscow')->format('Y-m-d H:i'))->all(),
                'signing_slots' => null, 'signing_at' => null, 'signing_wish' => null,
            ]);
            $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Покупателю не подходит '.Signing::declinedWords($deal).', просим поставщика предложить другое время']);
            $this->wish->pass($deal->fresh(['offer']), $by, $staff, 'Не подходит '.Signing::declinedWords($deal->fresh()));

            return $deal->refresh();
        });
    }
}
