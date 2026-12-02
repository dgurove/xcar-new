<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * `throttle:N,M` — свой счётчик у каждого маршрута (03.12.2026). У Laravel подпись — только человек или IP, и все
 * ограничения сайта делили один счётчик: на `/pay` логотипы банков шторки СБП и опрос статуса съедали лимит «Оплатить»
 * (10 в минуту), и плательщик видел «Слишком много попыток, через 34 с». Метод и шаблон маршрута — в подписи.
 */
final class Throttle extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        return sha1(parent::resolveRequestSignature($request).'|'.$request->method().'|'.$request->route()?->uri());
    }
}
