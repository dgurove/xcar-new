<?php

namespace App\Http\Middleware;

use App\Support\Surface;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * У b2b.xcar.ru — свой вход (16.12.2026, владелец: Андрей вошёл в b2b поставщиком, и любая ссылка xcar.ru, например
 * `/offers/2612145547`, уводила его в b2b). Сессия остальных хостов общая на `.xcar.ru` (чат, почта, оплаты во фрейме
 * без второго входа), и вход поставщиком подменял в ней сотрудника. Здесь — сессия только этого хоста (своё имя cookie,
 * без домена) и свой guard `b2b`: ключ входа в сессии и cookie «запомнить меня» другие, `remember_web_…` сайта b2b не читает
 * и не перезаписывает. Вход в b2b и на сайт живут рядом, выход из одного другой не трогает.
 *
 * До `StartSession` (глобально): Octane держит хранилище сессии и cookie-jar между запросами, поэтому имя и домен ставятся
 * каждый раз — и обратно для остальных хостов. Конфиг у Octane свой на запрос.
 */
class B2bSession
{
    public const GUARD = 'b2b';

    /** @var array{cookie: string, domain: ?string}|null */
    private static ?array $shared = null;

    public function handle(Request $request, Closure $next)
    {
        $b2b = Surface::fromHost($request->getHost()) === Surface::Partner;
        // Общие имя и домен — с первого запроса процесса: дальше конфиг здесь же и меняется (тесты, менеджер сессии Octane).
        self::$shared ??= ['cookie' => (string) config('session.cookie'), 'domain' => config('session.domain')];
        $name = self::$shared['cookie'].($b2b ? '-b2b' : '');
        $domain = $b2b ? null : self::$shared['domain'];
        config(['session.cookie' => $name, 'session.domain' => $domain]);
        // `StartSession` ставит cookie по конфигу менеджера сессии, а у Octane это конфиг запуска, не копия запроса
        // (16.12.2026: на проде `xcar-session-b2b` ушёл с `domain=.xcar.ru`).
        $config = (fn () => $this->config)->call(app('session'));
        $config === app('config') || $config->set(['session.cookie' => $name, 'session.domain' => $domain]);
        app('session')->driver()->setName($name);
        app('cookie')->setDefaultPathAndDomain((string) config('session.path', '/'), $domain, config('session.secure'), config('session.same_site'));
        $b2b && Auth::shouldUse(self::GUARD);

        return $next($request);
    }
}
