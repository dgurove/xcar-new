<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\ViewErrorBag;

/**
 * Отказ сервера не теряется (11.12.2026, владелец по Алине: «нажимаю „Отправить менеджеру“ — „Сохраняем…“ и не отправляет»; сервер
 * отвечал «Сначала назначить вознаграждение» ключом `show`, а на странице его никто не рисовал): ошибка формы под ключом, которого
 * в форме не было (не поле — действие, `show`, `invoice`, `deal`…), — ещё и красным тостом. Ошибки полей рисуют сами поля.
 */
class ToastLostErrors
{
    /** Пометки переспроса, а не слова: сам вопрос стоит у поля, форма по ним ставит согласие (29.12.2026: тостом выходила красная «1»). */
    private const FLAGS = ['low', 'price_check', 'scheme_check'];

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if ($request->isMethodSafe() || ! $response instanceof RedirectResponse || ! $request->hasSession()) {
            return $response;
        }
        $session = $request->session();
        $bag = $session->get('errors');
        if (! $bag instanceof ViewErrorBag || $bag->isEmpty() || $session->has('toast-danger')) {
            return $response;
        }
        $fields = array_keys(Arr::dot($request->except(['_token', '_method']))) + [];
        $fields = array_merge($fields, array_keys($request->allFiles()));
        foreach ($bag->getBag('default')->messages() as $key => $messages) {
            $known = in_array($key, self::FLAGS, true) || collect($fields)->contains(fn ($f) => $f === $key || str_starts_with($f, $key.'.') || str_starts_with($key, $f.'.'));
            if (! $known && $messages) {
                $session->flash('toast-danger', $messages[0]);
                break;
            }
        }

        return $response;
    }
}
