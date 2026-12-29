<?php

namespace App\Support;

/**
 * Запрос показывает одну машину — её страницу или окно (29.12.2026, скорость окна машины; отмечает `CarView`). Списки «на всех»
 * (`ParkHanded`, `ContactDue`, выходы всех маршрутов) одним запросом верны для таблицы, а ради одной машины считали их целиком:
 * здесь — только по ней. Помнит запрос, а не процесс (Octane); в действиях, очереди и консоли — всегда «нет».
 */
final class OneCar
{
    private const KEY = 'one-car';

    public static function mark(int $offerId): void
    {
        if (ShowMemo::on()) {
            request()->attributes->set(self::KEY, $offerId);
        }
    }

    /** Показываем ли сейчас одну машину; с номером — эту ли. */
    public static function is(?int $offerId = null): bool
    {
        $shown = ShowMemo::on() ? request()->attributes->get(self::KEY) : null;

        return $shown !== null && ($offerId === null || $shown === $offerId);
    }
}
