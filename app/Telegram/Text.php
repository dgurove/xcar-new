<?php

namespace App\Telegram;

use App\Offers\Offer;
use Illuminate\Support\HtmlString;

/**
 * Строки сообщений Telegram про машину (решение владельца 30.09.2026): машина — в заголовке, дальше VIN, потом суть
 * (деньги, срок, что сделать), последней строкой #номер — хештег, по нему в чате находятся все сообщения одной машины.
 * VIN — в <code>: моноширинный и копируется касанием; e() и Blade пропускают HtmlString как есть, остальное экранируют.
 */
final class Text
{
    /** @return list<string|HtmlString> VIN, середина, #номер; пустые строки выпадают */
    public static function lines(?Offer $offer, ?string ...$middle): array
    {
        return array_values(array_filter([
            $offer ? self::vin($offer) : null,
            ...$middle,
            $offer?->number ? self::tag($offer) : null,
        ], fn ($l) => $l !== null && $l !== ''));
    }

    public static function vin(Offer $offer): ?HtmlString
    {
        return $offer->vin ? new HtmlString('VIN <code>'.e($offer->vin).'</code>') : null;
    }

    /**
     * Чем машину узнают в вывозе и на парковке (24.11.2026, менеджер про «Вывоз не нужен: Howo T5G, 2024» — «какой из? их два»):
     * госномер, VIN, сотруднику ещё номер убытка. Исполнителю вендора и убытка не даём — как в окне вывоза.
     */
    public static function codes(?string $plate, ?string $vin, ?string $ref = null): ?HtmlString
    {
        $parts = array_filter([
            $plate ? e($plate) : null,
            $vin ? 'VIN <code>'.e($vin).'</code>' : null,
            $ref ? 'убыток <code>'.e($ref).'</code>' : null,
        ]);

        return $parts ? new HtmlString(implode(', ', $parts)) : null;
    }

    public static function tag(Offer $offer): string
    {
        return '#'.$offer->number;
    }

    /**
     * Сотруднику — номер убытка вместо нашего #номера (06.12.2026, владелец: «модераторам и админам номер убытка полезнее, чем
     * внутренний»; менеджерам — никогда). Строка `#номер` из `tag` меняется на убыток в <code> (касание копирует, поиск Telegram его
     * находит); убытка нет — #номер как был. Кому — `staff`.
     *
     * @param  list<mixed>  $lines
     * @return list<mixed>
     */
    public static function forStaff(array $lines): array
    {
        return array_map(function ($l) {
            if (! is_string($l) || ! preg_match('/^#(\d+)$/', $l, $m)) {
                return $l;
            }
            $ref = Offer::where('number', $m[1])->first()?->claim_ref;

            return $ref ? new HtmlString('<code>'.e($ref).'</code>') : $l;
        }, $lines);
    }

    /** Админ или модератор CRM: им номер убытка в Telegram. Менеджер без этих ролей — нет. */
    public static function staff(\App\Users\User $user): bool
    {
        return $user->isAdmin() || $user->isModerator();
    }
}
