<?php

namespace App\Http\Auth;

use App\Support\Phone;
use App\Support\Surface;
use App\Telegram\Bot;
use App\Telegram\StartLink;
use App\Users\Access\Lock;
use App\Users\Actions\LeaveImpersonation;
use App\Users\Impersonation;
use App\Users\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class LoginController
{
    /** Ссылка «Войти через Telegram» — у каждого браузера своя попытка: подтверждённую кнопкой в чате заберёт только он. */
    public function show(Request $request, Bot $bot)
    {
        $token = $bot->username() ? StartLink::login($request) : null;

        return view('auth.login', [
            'telegram' => $token ? $bot->startUrl($token) : null,
            'telegramApp' => $token ? 'tg://resolve?domain='.$bot->username().'&start='.$token : null,
            'telegramToken' => $request->session()->get('telegram.login'),
        ]);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        [$field, $value] = self::identify(trim($data['login']));
        $credentials = [$field => $value, 'password' => $data['password']];
        if (! Auth::validate($credentials)) {
            throw ValidationException::withMessages(['login' => 'Не подходит логин, телефон, почта или пароль']);
        }
        // Менеджер с Telegram под замком входит только через него (07.10.2026); пароль хранится и снова работает, когда
        // замок выключат. Говорим это только тому, кто знает пароль: иначе по ответу узнавали бы, чей это телефон.
        $user = Auth::getLastAttempted();
        if (Lock::enabled() && $user instanceof User && $user->underLock() && $user->telegram_chat_id !== null) {
            throw ValidationException::withMessages(['login' => 'Вход по паролю закрыт, только через Telegram']);
        }
        // Покупатель без доступа (11.11.2026): пароль у него сброшен при закрытии, но и со старым — не пускаем.
        if ($user instanceof User && ! $user->hasBuyerAccess()) {
            throw ValidationException::withMessages(['login' => 'Доступ закрыт, его открывает менеджер']);
        }
        // Поставщик входит только на b2b: там свой вход (`B2bSession`), здесь его сразу бы выкинуло (16.12.2026).
        if ($user instanceof User && $user->isSupplier() && Surface::current() !== Surface::Partner) {
            throw ValidationException::withMessages(['login' => 'Этот вход — на '.config('xcar.partner_host')]);
        }
        Auth::login($user, $request->boolean('remember', true));

        $request->session()->regenerate();

        return redirect()->intended(self::home());
    }

    public function logout(Request $request, LeaveImpersonation $leave)
    {
        // Вход админа за человека: выходим только здесь, remember_token у человека не трогаем.
        if (Impersonation::active()) {
            $leave($request);

            return redirect('/login');
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * Чем человек назвался: похоже на телефон — телефон, есть @ — почта,
     * иначе логин (покупатели без телефона и почты входят им).
     *
     * @return array{0: string, 1: string}
     */
    public static function identify(string $login): array
    {
        if (Phone::looksLikePhone($login)) {
            return ['phone', Phone::normalize($login) ?? $login];
        }
        if (str_contains($login, '@')) {
            return ['email', mb_strtolower($login)];
        }

        return ['login', mb_strtolower($login)];
    }

    /** Куда после входа: на CRM и стоянке чужого уводим на сайт. */
    public static function home(): string
    {
        $surface = Surface::current();
        $user = Auth::user();
        // Вошёл аккаунтом, а этот хост — дом связанного (`UseLinkedAccount`): остаёмся тут, работает второй.
        if ($user?->linked && Surface::homeFor($user->linked) === $surface) {
            return $surface->home();
        }
        $allowed = $surface->opensFor($user);

        // Управляющий парковкой и модератор, вошедшие там, куда им нельзя, или на сайте (сайт пускает всех, но им он не
        // нужен — SiteWall всё равно увёл бы через два перехода), — сразу к себе; с открытого CRM или парковки не уводим.
        $only = Surface::onlyFor($user);
        if ($only && $only !== $surface && (! $allowed || $surface === Surface::Site)) {
            return $only->url($only->home());
        }

        return $allowed ? $surface->home() : Surface::Site->url(Surface::Site->home());
    }
}
