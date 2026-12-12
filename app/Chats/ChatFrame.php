<?php

namespace App\Chats;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Экран чатов кусками (12.12.2026, владелец: «чаты шустрые, как Telegram»). На ПК строка списка грузит только фрейм
 * `chat-screen` — ответ без списка и оболочки (`chat/frame`); страница с открытым чатом несёт список ленивым фреймом
 * `chat-rows` (на телефоне колонка скрыта, и он не грузится). Ответ зависит от заголовка `Turbo-Frame` — `Vary`.
 */
final class ChatFrame
{
    public const SCREEN = 'chat-screen';

    public const ROWS = 'chat-rows';

    /** Какой кусок просит запрос: `screen`, `rows` или ничего (страница целиком). */
    public static function of(Request $request): ?string
    {
        return match ($request->header('Turbo-Frame')) {
            self::SCREEN => 'screen',
            self::ROWS => 'rows',
            default => null,
        };
    }

    public static function vary(Response $response): Response
    {
        $response->headers->set('Vary', trim($response->headers->get('Vary').', Turbo-Frame', ', '));

        return $response;
    }
}
