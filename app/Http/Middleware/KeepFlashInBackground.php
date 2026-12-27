<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

/**
 * Фоновый запрос не съедает отметки сессии (18.10.2026: после «Принять» пропадали тост, уход строки, переход к следующей
 * карточке и окно письма). Flash живёт два запроса после формы, а сразу после неё браузер шлёт фоновые: значок
 * `/live/badges`, живые строки (`X-Live-Rows`), числа чипов (`X-Count`), предзагрузку соседней карточки, опросы скриптов
 * (`X-Requested-With`, ответ не страницей). Двух таких хватало, чтобы ответ самой формы пришёл без своих отметок. Здесь
 * фоновый запрос возвращает flash обратно (`reflash`) — его увидит первый настоящий переход.
 *
 * И не затирает чужие (28.12.2026: нажали «Сохранить» и сразу «˅» — «не сохранено» не показывалось): Laravel пишет сессию целиком,
 * и запрос, начатый до формы, а законченный после неё, стирал её ошибки и тост. Перед записью смотрим, что легло в базу, пока
 * запрос шёл, и берём новое с собой (`keepOthers`).
 */
class KeepFlashInBackground
{
    public function handle(Request $request, Closure $next)
    {
        $session = $request->hasSession() && $request->isMethodSafe() ? $request->session() : null;
        [$id, $seen] = $session ? [$session->getId(), self::flashed($session->all())] : [null, []];
        $response = $next($request);
        if ($session && self::background($request)) {
            $session->reflash();
        }
        // Вышли или вошли заново — сессия другая, прежние отметки не её.
        if ($session && $session->getId() === $id) {
            self::keepOthers($session, $seen);
        }

        return $response;
    }

    /** Отметки, что другой запрос записал, пока шёл этот: `$seen` — какие были в начале. */
    private static function keepOthers(Session $session, array $seen): void
    {
        $stored = json_decode((string) $session->getHandler()->read($session->getId()), true);
        foreach (is_array($stored) ? self::flashed($stored) : [] as $key => $value) {
            if (($seen[$key] ?? null) === $value) {
                continue;
            }
            if ($key === 'errors') {
                $bags = new ViewErrorBag;
                foreach ($stored['errors'] as $name => $bag) {
                    $bags->put($name, (new MessageBag($bag['messages']))->setFormat($bag['format']));
                }
                $session->flash('errors', $bags);
            } else {
                $session->flash($key, data_get($stored, $key));
            }
        }
    }

    /** @return array<string, string> отметки запроса: ключ — значение как в базе */
    private static function flashed(array $data): array
    {
        $flashed = [];
        foreach ((array) data_get($data, '_flash.old', []) as $key) {
            $value = data_get($data, $key);
            if ($value instanceof ViewErrorBag) {
                $value = array_map(fn ($bag) => ['format' => $bag->getFormat(), 'messages' => $bag->getMessages()], $value->getBags());
            }
            if ($value !== null) {
                $flashed[$key] = json_encode($value);
            }
        }

        return $flashed;
    }

    public static function background(Request $request): bool
    {
        if (! $request->isMethod('GET')) {
            return false;
        }

        return $request->prefetch() || $request->is('live/*')
            || $request->headers->has('X-Live-Rows') || $request->headers->has('X-Count')
            || $request->headers->get('X-Requested-With') === 'XMLHttpRequest'
            || (($accept = $request->headers->get('Accept')) !== null && $accept !== '' && ! str_contains($accept, 'text/html'));
    }
}
