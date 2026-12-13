<?php

namespace App\Tasks;

/** Кто в этом запросе поменял машину — тот и сделал задачу, что закрылась (`Sync`); вне веб-запроса — система (null). */
final class Actor
{
    public static ?int $override = null;

    public static function id(): ?int
    {
        if (self::$override !== null) {
            return self::$override;
        }

        return app()->runningInConsole() ? null : auth()->id();
    }
}
