<?php

namespace App\Park\Actions;

use App\Park\EventType;
use App\Park\Pass;
use App\Users\User;

/**
 * Ответ страховой на анкету — отмечает сотрудник (21.12.2026, владелец: «только сотрудник»): прочитал ответ в переписке или
 * услышал по телефону при выдаче (тогда `note` — «устно, при выдаче»). Покупатель подтверждён — пропуск на получение
 * начинает работать, ему письмо «Можно приезжать» с тем же QR. Пропуск на сдачу работает и без подтверждения — отметка
 * только для дела. «Не тот человек» — пропуск гаснет, ссылка заменяется, новая сама уходит страховой ответом в ветку.
 */
final class ConfirmBuyer
{
    public function __construct(private RenewPickupLink $renew, private SendPickupLink $pickup, private SendDropoffLink $dropoff, private MailPass $mail) {}

    public function __invoke(Pass $pass, User $by, ?string $note = null, bool $notify = true): Pass
    {
        if ($pass->isConfirmed() || ! $pass->isLive()) {
            return $pass;
        }
        $pass->update(['confirmed_at' => now(), 'confirmed_by' => $by->id, 'confirm_note' => $note]);
        $pass->vehicle->log(EventType::BuyerConfirmed, $by, array_filter(['name' => $pass->name, 'note' => $note, 'intake' => $pass->isIntake() ?: null]));
        if ($notify && ! $pass->isIntake() && ! $pass->isDeal() && $pass->email) {
            ($this->mail)($pass, ready: true);
        }

        return $pass;
    }

    /** Страховая ответила «не тот человек»: пропуск гаснет, прежняя ссылка отключена, новая — страховой. */
    public function reject(Pass $pass, User $by, string $reason): bool
    {
        if (! $pass->isLive()) {
            return false;
        }
        $vehicle = $pass->vehicle;
        $pass->update(['revoked_at' => now(), 'revoke_reason' => mb_substr($reason, 0, 255)]);
        $vehicle->log($pass->isIntake() ? EventType::DropoffRejected : EventType::BuyerRejected, $by, ['name' => $pass->name, 'reason' => $reason]);
        if ($pass->isDeal()) {
            return false;
        }
        ($this->renew)($vehicle, $by, $pass->kind);
        $vehicle->refresh();

        // Ответом на последнее письмо страховой по ТС — обычно её «не тот человек» (`ParkLetter::toVendor` без родителя).
        return $pass->isIntake()
            ? $this->dropoff->send($vehicle, null, $by, 'dropoff-relink')
            : $this->pickup->send($vehicle, null, $by, 'pickup-relink');
    }
}
