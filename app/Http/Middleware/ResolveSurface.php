<?php

namespace App\Http\Middleware;

use App\Http\Pwa\PwaController;
use App\Support\Bundle;
use App\Support\Icons;
use App\Support\Surface;
use Closure;
use Illuminate\Http\Request;

/** Поверхность по хосту. На CRM, стоянке и в гараже отвечают только их маршруты и общие пути: вход, кабинет, чаты, live, PWA, редирект со старого /admin. */
class ResolveSurface
{
    private const SHARED = ['login', 'logout', 'lock', 'register', 'password', 'passkey', 'up', 'media', 'live', 'letters', 'chats', 'account', 'manifest.webmanifest', 'offline', 'push', 'sw.js', 'icons.svg', 'deals', 'admin', 'mail', 'files', 'jpg', 'clean', 'client'];

    /**
     * Партнёру (07.11.2026) из общих путей — только вход, выход и служебное: ни кабинета, ни чатов, ни сделок, ни почты,
     * ни файлов и медиа (кадры и документы — свои адреса партнёра). Профиль — ровно `/account` и смена пароля.
     */
    private const PARTNER_SHARED = ['login', 'logout', 'lock', 'password', 'passkey', 'up', 'live', 'manifest.webmanifest', 'offline', 'sw.js', 'icons.svg', 'client'];

    private const PARTNER_PATHS = ['account', 'account/password'];

    /**
     * XCAR Chat (20.11.2026) сверх общих путей — только то, что шлют формы самого чата: «Написать» по ТС (`/offers/{n}/chat`) и
     * «Приложить за менеджера» документом об оплате. Кнопки шага (`/deals/{id}/reply`, `chat-files`) — уже в общих `deals`.
     */
    private const CHAT_PATHS = '~^(?:offers/\d+/chat|work/deals/\d+/payment-proof(?:/.*)?)$~';

    /**
     * XCAR Mail (20.11.2026) из общих путей — вход, профиль и уведомления (`account`), файлы и медиа писем, служебное; ни чатов,
     * ни сделок сайта. Свои пути — `routes/mail.php`.
     */
    private const MAIL_SHARED = ['login', 'logout', 'lock', 'password', 'passkey', 'up', 'media', 'live', 'letters', 'account', 'manifest.webmanifest', 'offline', 'push', 'sw.js', 'icons.svg', 'files', 'jpg', 'clean', 'client'];

    /**
     * XCAR Pay (22.11.2026) из общих путей — вход, `account` (профиль, уведомления и «Оплаты» менеджера `/account/money*`), скан
     * паспорта в его реквизитах (`parties`), файлы
     * и медиа, служебное; ни чатов, ни сделок сайта — сделка открывается шторкой со страницей CRM или сайта. Свои пути — `routes/pay.php`.
     */
    private const PAY_SHARED = ['login', 'logout', 'lock', 'password', 'passkey', 'up', 'media', 'live', 'letters', 'account', 'parties', 'manifest.webmanifest', 'offline', 'push', 'sw.js', 'icons.svg', 'files', 'jpg', 'clean', 'client'];

    /**
     * XCAR Tasks (29.11.2026) из общих путей — вход, `account` (лента и настройки уведомлений, профиль), файлы и медиа, служебное;
     * ни чатов, ни сделок сайта — сделка уведомления открывается шторкой со страницей CRM или сайта. Свой путь — корень (`routes/tasks.php`).
     */
    private const TASKS_SHARED = ['login', 'logout', 'lock', 'password', 'passkey', 'up', 'media', 'live', 'letters', 'account', 'manifest.webmanifest', 'offline', 'push', 'sw.js', 'icons.svg', 'files', 'jpg', 'clean', 'client'];

    /** Что открыто на чужом хосте тому, кому туда нельзя: выйти и служебное. */
    private const ANYONE = ['login', 'logout', 'password', 'passkey', 'up', 'manifest.webmanifest', 'offline', 'sw.js', 'icons.svg', 'admin', 'client'];

    public function handle(Request $request, Closure $next)
    {
        $surface = Surface::fromHost($request->getHost());
        app()->instance(Surface::class, $surface);
        // Страницы в браузере — значки ссылкой на спрайт `/icons.svg` (21.10.2026); письма и PDF без запроса — путём внутри.
        Icons::$sprite = true;

        // Поставщик в общей сессии сайта — след входа в b2b до 16.12.2026, когда у b2b ещё не было своей (`B2bSession`): выходим
        // здесь (b2b не трогаем), и хост просит вход заново, а не уводит в b2b (владелец: Андрей вошёл в b2b поставщиком, и
        // ссылки xcar.ru уводили его туда). Служебные пути и вход идут дальше гостем.
        if ($surface !== Surface::Partner && $request->user()?->isSupplier() && ! $request->expectsJson()) {
            \Illuminate\Support\Facades\Auth::guard()->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if (! in_array(explode('/', $request->path())[0], self::ANYONE, true)) {
                return redirect()->guest('/login');
            }
        }

        if ($surface !== Surface::Site) {
            $first = explode('/', $request->path())[0];
            $own = $request->route()?->getDomain() === $surface->host();
            $shared = match ($surface) {
                Surface::Partner => in_array($first, self::PARTNER_SHARED, true) || in_array($request->path(), self::PARTNER_PATHS, true),
                Surface::Chat => in_array($first, self::SHARED, true) || preg_match(self::CHAT_PATHS, $request->path()) === 1,
                Surface::Mail => in_array($first, self::MAIL_SHARED, true),
                Surface::Pay => in_array($first, self::PAY_SHARED, true),
                Surface::Tasks => in_array($first, self::TASKS_SHARED, true),
                default => in_array($first, self::SHARED, true),
            };
            abort_unless($own || $shared, 404);

            $user = $request->user();

            // Чужой вошедший упирается в стену без шапки и разделов; гостя `auth` уводит на /login этого хоста.
            $allowed = $surface->opensFor($user);
            // Управляющего из CRM и модератора с парковки — сразу к себе, а не в стену (если этот хост ему закрыт).
            $home = Surface::onlyFor($user);
            if ($home && $home !== $surface && ! $allowed && ! in_array($first, self::ANYONE, true) && ! $request->expectsJson()) {
                return redirect()->away($home->url());
            }
            if ($user && ! $allowed && ! in_array($first, self::ANYONE, true)) {
                abort_if($request->expectsJson(), 403);

                // Чужому вошедшему — гостевая сборка: стили и скрипты закрытого раздела ему ни к чему.
                Bundle::use('guest');

                return response()->view('auth.foreign', ['user' => $user, 'surface' => $surface], 403)
                    ->header('X-Robots-Tag', 'noindex, nofollow');
            }
        }

        $response = $next($request);
        // CRM и стоянка — не для поисковиков; для сайта решается отдельно, когда всё завершим.
        if ($surface !== Surface::Site && method_exists($response, 'header')) {
            $response->header('X-Robots-Tag', 'noindex, nofollow');
        }
        // Сборка страницы — воркеру: экран другой сборки из кэша он выбрасывает (sw.js, петля перезагрузок 10.10.2026).
        if (method_exists($response, 'header') && str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            $response->header('X-Build', Bundle::build());
            // Принудительный сброс (11.10.2026, владелец: «у начальника не отображаются изменения»): один раз на метку —
            // браузер выбрасывает свой HTTP-кэш; кэши воркера стирает он сам по той же метке. «storage» не шлём: он снял бы
            // подписку на пуши, черновики и память вида.
            if ($request->cookie('xcar-reset') !== PwaController::RESET) {
                $response->header('Clear-Site-Data', '"cache"');
                $response->headers->setCookie(cookie()->forever('xcar-reset', PwaController::RESET, '/', config('session.domain'), null, false));
            }
        }

        return $response;
    }
}
