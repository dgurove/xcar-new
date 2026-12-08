<?php

namespace App\Http\Middleware;

use App\Support\Surface;
use App\Users\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Стена вокруг сайта: гостю — вход и регистрация, зарегистрированному без
 * допуска — страница ожидания, отклонённому — «мы вас не узнали». Открыты
 * только обращение (/contacts), юридические страницы и служебное — они
 * не под этой прослойкой. CRM и стоянка чужих отбивают сами (ResolveSurface).
 */
class SiteWall
{
    public function handle(Request $request, Closure $next)
    {
        // XCAR Chat (20.11.2026) — чаты и сотрудников, и менеджеров: в свой дом никого не уводим, а закрытый доступ покупателя
        // закрыт и здесь.
        // XCAR Pay (22.11.2026) — так же: «Оплаты» менеджера `/account/money` живут и там; XCAR Tasks (29.11.2026) — его уведомления.
        $chat = in_array(Surface::current(), [Surface::Chat, Surface::Pay, Surface::Tasks], true);
        if (Surface::current() !== Surface::Site && ! $chat) {
            return $next($request);
        }
        $user = $request->user();
        if (! $user) {
            return $request->expectsJson() ? abort(401) : redirect()->guest('/login');
        }
        // Покупатель без доступа к предложениям (11.11.2026, `User::hasBuyerAccess`): сессия, что осталась с прежнего входа
        // или пришла мимо пароля (Telegram, код, ссылка), закрывается. Админ «за него» — смотрит, как есть.
        if (! $user->hasBuyerAccess() && ! Impersonation::active()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() ? abort(403) : response()->view('auth.closed', [], 403);
        }
        // В XCAR Chat — без увода в свой дом и в гараж, но допуск тот же: ждущему и отклонённому чатов нет и здесь.
        if ($chat) {
            return $user->isApproved() ? $next($request)
                : ($request->expectsJson() ? abort(403) : response()->view($user->isRejected() ? 'auth.rejected' : 'auth.waiting', ['user' => $user], 403));
        }
        // Управляющему парковкой и модератору сайта нет: их место — park.xcar и CRM, туда и уводим.
        // Модератору сайт открыт с 08.12.2026 (`User::moderatesOnSite`): подтверждать за менеджеров и «Себе»; дом — по-прежнему CRM.
        if (($home = Surface::onlyFor($user)) && ! ($home === Surface::Crm && $user->isModerator())) {
            return $request->expectsJson() ? abort(403) : redirect()->away($home->url());
        }
        // Покупатель без менеджера — только свой гараж (21.10.2026): предложения, галерея и интерес ему пусты.
        if ($user->isApproved() && $user->onlyGarage() && $request->isMethod('GET') && $request->is('/', 'offers', 'gallery', 'account/interests')) {
            return redirect('/garage');
        }
        if ($user->isApproved()) {
            return $next($request);
        }

        return response()->view($user->isRejected() ? 'auth.rejected' : 'auth.waiting', ['user' => $user], 403);
    }
}
