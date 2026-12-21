<?php

namespace App\Park\Actions;

use App\Mail\Extraction\Intent;
use App\Mail\Message;
use App\Mail\MessageStep;
use App\Mail\Scope;
use App\Park\EventType;
use App\Park\Request;
use App\Park\Vehicle;
use App\Users\User;
use App\Vendors\Vendor;
use Throwable;

/**
 * Ответ на заявку на приём со ссылкой на анкету собственника (21.12.2026, владелец: «если он на что-то другое будет
 * отвечать, это будет катастрофа»). Зовёт `AutoRequest`, когда заявка завелась из письма. Уходит, только если письмо —
 * сама заявка «клиент сдаст ТС сам» от вендора с анкетами (`Vendor::usesQr`), пришло после их включения и не старше двух
 * суток; эвакуацию, выездной приём, пересылку сотрудника, «ч.2» и прочее — нет (`reason`). Один раз на письмо
 * (`MessageStep`) и на ТС (`DropoffLinkSent`). Руками — «Отправить страховой» в деле.
 */
final class SendDropoffLink
{
    /** Письмо старше — не новая заявка, а догнавшая история или прогон руками. */
    private const FRESH_HOURS = 48;

    /** Своими словами страховая просит принять ТС и связаться с клиентом (или клиент «сам свяжется»): машину сдаёт он сам. */
    public const SELF = '/связаться\s+с\s+клиентом|согласовать\s+дату\s+передачи|сам\w*(?:\s+с\s+вами)?\s+свяжется|прошу\s+принять\s+(?:ТС|ГОТС)|просьба\s+принять\s+(?:ТС|ГОТС)/iu';

    /** Машину забираем мы или кто-то: эвакуация, выездной приём, машина на СТО, у дилера, на чужой стоянке. */
    public const ELSEWHERE = '/эвакуа|выездн|манипулятор|перемещени|с\s+места\s+(?:его\s+|её\s+|ее\s+)?нахожд|находится\s+на\s+(?:СТОА|СТО|стоянке|площадке|территории)|место\s*нахождени|местонахождени|забрать\s+(?:ТС|ГОТС)\s+с/iu';

    public function __construct(private ParkLetter $letters) {}

    /** Заявка завелась из письма — ответить, если это та заявка. Ошибка ответа заявку не роняет. */
    public function afterRequest(Request $request, Message $letter): void
    {
        try {
            $vehicle = $request->vehicle;
            if (self::reason($letter, $vehicle) === null) {
                MessageStep::once($letter, 'dropoff-link', fn () => $this->send($vehicle, $letter));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Почему на это письмо не отвечаем ссылкой; null — отвечаем. Тот же отбор у прогона по истории. */
    public static function reason(Message $letter, Vehicle $vehicle, bool $history = false): ?string
    {
        $vendor = $vehicle->vendor;
        if (! $vendor?->usesQr() && ! $history) {
            return 'у вендора нет анкет';
        }
        if (! $letter->date_at || (! $history && ($letter->date_at->lt($vendor->qr_since) || $letter->date_at->lt(now()->subHours(self::FRESH_HOURS))))) {
            return 'письмо до включения анкет или старое';
        }
        if ($letter->isOurs() || Vendor::forSender($letter->from_email, Scope::Park)?->id !== $vehicle->vendor_id) {
            return 'письмо не от вендора ТС';
        }
        if ($letter->intent !== Intent::Intake->value) {
            return 'не заявка на приём: '.($letter->intent ?? 'не разобрано');
        }
        $text = trim((string) $letter->subject)."\n".Intent::body($letter->text_body ?: strip_tags((string) $letter->html_body));
        if (preg_match(self::ELSEWHERE, $text)) {
            return 'эвакуация или выездной приём';
        }
        if (! preg_match(self::SELF, $text)) {
            return 'нет слов «связаться с клиентом» или «прошу принять ТС»';
        }
        if (! $history && $vehicle->events()->where('type', EventType::DropoffLinkSent)->exists()) {
            return 'ссылку уже отправляли';
        }

        return null;
    }

    public function send(Vehicle $vehicle, ?Message $parent = null, ?User $by = null, string $template = 'dropoff-link'): bool
    {
        $message = $this->letters->toVendor($vehicle, $template, ['dropoff_link' => $vehicle->dropoffUrl()], $parent);
        if ($message) {
            $vehicle->log(EventType::DropoffLinkSent, $by, ['thread' => $message->thread_id]);
        }

        return (bool) $message;
    }
}
