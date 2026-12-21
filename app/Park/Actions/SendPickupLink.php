<?php

namespace App\Park\Actions;

use App\Mail\Message;
use App\Mail\MessageStep;
use App\Mail\Scope;
use App\Park\Events\VehicleSold;
use App\Park\EventType;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Users\User;
use App\Vendors\Vendor;

/**
 * Страховая написала «продано» — у вендора с анкетами (`Vendor::usesQr`) сразу отвечаем в ту же переписку ссылкой на
 * анкету покупателя (21.12.2026, текст владельца: «Для выдачи ТС необходимо заполнить форму по ссылке. Просьба передать
 * ссылку покупателю»). Один раз на продажу (`VehicleSold` приходит только на новую) и на письмо (`MessageStep`); только на
 * письмо вендора после включения анкет и не старше двух суток; руками — «Отправить страховой» в деле ТС.
 */
final class SendPickupLink
{
    private const FRESH_HOURS = 48;

    public function __construct(private ParkLetter $letters) {}

    public function handle(VehicleSold $e): void
    {
        $vehicle = $e->vehicle;
        $letter = $e->message;
        $since = $vehicle->vendor?->qr_since;
        // ТС, заведённые задним числом по старым письмам (StoreByLetters, загрузка истории ящика), тоже проходят через
        // MarkSold — отвечать страховой на старое письмо или на пересылку сотрудника незачем.
        if (! $letter?->date_at || ! $since || $letter->date_at->lt($since) || $letter->date_at->lt(now()->subHours(self::FRESH_HOURS))
            || $letter->isOurs() || Vendor::forSender($letter->from_email, Scope::Park)?->id !== $vehicle->vendor_id
            || $vehicle->dealPass() || $vehicle->state !== VehicleState::Stored) {
            return;
        }
        MessageStep::once($letter, 'pickup-link', fn () => $this->send($vehicle, $letter));
    }

    public function send(Vehicle $vehicle, ?Message $parent = null, ?User $by = null, string $template = 'pickup-link'): bool
    {
        $message = $this->letters->toVendor($vehicle, $template, ['pickup_link' => $vehicle->pickupUrl()], $parent);
        if ($message) {
            $vehicle->log(EventType::PickupLinkSent, $by, ['thread' => $message->thread_id]);
        }

        return (bool) $message;
    }
}
