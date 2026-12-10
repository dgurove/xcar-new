<?php

namespace App\Http\Auth;

use App\Support\Phone;
use App\Support\Surface;
use App\Users\Actions\AcceptInvite;
use App\Users\Invite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Пригласительная ссылка менеджера: гостю — форма, вошедшему — ничего не
 * делаем (покупатель уже в xcar, менеджер видит свою ссылку глазами покупателя).
 */
class InviteController
{
    public const LOGIN_RULE = 'regex:/^(?=.*[a-z])[a-z0-9._-]{3,32}$/';

    public function show(Request $request, Invite $invite)
    {
        $invite->load('manager');
        if ($user = $request->user()) {
            if ($user->isBuyer() && $user->manager_id === $invite->manager_id) {
                return redirect(Surface::current()->home())->with('toast', 'Вход в xcar уже выполнен');
            }
            // Свою ссылку менеджер смотрит глазами покупателя, админ — любую; остальным тут делать нечего.
            if ($user->id !== $invite->manager_id && ! $user->isAdmin()) {
                return redirect(Surface::current()->home())->with('toast', 'Уже выполнен вход: '.$user->shortName());
            }
        }

        return view('auth.invite', ['invite' => $invite, 'preview' => $request->user() !== null]);
    }

    public function accept(Request $request, Invite $invite, AcceptInvite $accept)
    {
        abort_if($request->user() !== null, 404);
        abort_unless($invite->isActive(), 404);

        $request->merge([
            'login' => mb_strtolower(trim((string) $request->input('login'))),
            'phone' => $request->filled('phone') ? (Phone::normalize($request->input('phone')) ?? $request->input('phone')) : null,
        ]);
        $rules = [
            'first_name' => ['required', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'login' => ['required', 'string', self::LOGIN_RULE, Rule::unique('users', 'login')],
            'password' => ['required', 'string', 'min:8'],
            'avatar' => ['nullable', 'image', 'max:8192'],
            'consent' => ['accepted'],
        ];
        // Покупателю телефон и почта — по желанию (05.11.2026, владелец: «нахера тебе эти телефоны так сильно нужны»): входит
        // он логином, а поля в ссылке — лишь разрешение их указать. Остальным телефон по ссылке обязателен, как был.
        if ($invite->allows('phone')) {
            $rules['phone'] = [$invite->forBuyer() ? 'nullable' : 'required', 'regex:/^7\d{10}$/', Rule::unique('users', 'phone')];
        }
        if ($invite->allows('email')) {
            $rules['email'] = ['nullable', 'email', 'max:190', Rule::unique('users', 'email')];
        }
        $data = $request->validate($rules, [
            'first_name.required' => 'Нужно имя',
            'last_name.required' => 'Нужна фамилия',
            'login.regex' => 'Логин латиницей, от трёх знаков: буквы, цифры, точка',
            'login.unique' => 'Этот логин уже занят',
            'phone.regex' => 'Нужен номер из 11 цифр, например +7 900 123-45-67',
            'phone.unique' => 'С этим номером уже есть аккаунт',
            'email.unique' => 'С этой почтой уже есть аккаунт',
            'consent.accepted' => 'Без согласия зарегистрироваться нельзя',
        ]);

        $user = $accept($invite, $data, $request->file('avatar'));
        Auth::login($user, true);
        $request->session()->regenerate();

        if ($home = Surface::onlyFor($user)) {
            return redirect()->away($home->url());
        }

        return redirect($user->isManager() ? '/account' : '/')->with('toast', 'Добро пожаловать, '.$user->name);
    }
}
