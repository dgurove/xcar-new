<?php

namespace App\Http\Middleware;

use App\Offers\Debts\Freezes;
use Closure;
use Illuminate\Http\Request;

/**
 * Заморозка доступа на HTTP (01.12.2026, `Offers\Debts\Freezes`): на каждом запросе замороженного — перепроверить, не сделал ли он
 * уже то, чего ждали (после своего POST по делу — сразу, иначе раз в минуту), и не пустить запись подтверждений «Предложений». Ответ —
 * назад с окном «Ваш аккаунт заморожен» (flash `ice`), а не ошибкой поля. Действия проверяют то же сами (`Freezes::guard`): Telegram
 * сюда не ходит.
 */
class DebtFreezeGate
{
    /** Записи «Предложений»: подтвердить ценой, изменить своё, «Согласен» на контрпредложение, оценить, цена за лот закупки. */
    public const CLOSED = ['offers/*/confirm', 'confirmations/*/revise', 'confirmations/*/counter/answer', 'offers/*/estimate', 'purchases/*/*/price'];

    /** Запросы, что долг не закрывают: переписка, уведомления, пуш, избранное. После них перепроверка ждёт своей минуты. */
    private const NOISE = ['chats', 'chats/*', 'push/*', 'account/notifications', 'account/notifications/*', 'offers/*/favorites', 'offers/*/chat'];

    private const FRESH = 'debt-freeze:fresh';

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || $user->isStaff() || ! $user->hasDeals()) {
            return $next($request);
        }
        $session = $request->hasSession() ? $request->session() : null;
        Freezes::recheck($user, (bool) $session?->pull(self::FRESH));
        $frozen = Freezes::on($user);
        // Отказ от контрпредложения не подтверждение — открыт, как и в Telegram (`AnswerCounter` проверяет только «Согласен»).
        $declines = $request->is('confirmations/*/counter/answer') && ! $request->boolean('agree');
        if ($frozen && ! $request->isMethodSafe() && $request->is(...self::CLOSED) && ! $declines) {
            if ($request->expectsJson()) {
                return response()->json(['message' => Freezes::MESSAGE, 'ice' => true], 423);
            }

            return back()->with('ice', 1);
        }
        $response = $next($request);
        // Свой POST мог закрыть долг — следующий запрос перепроверит заморозки сразу, а не через минуту.
        if ($frozen && ! $request->isMethodSafe() && ! $request->is(...self::NOISE)) {
            $session?->put(self::FRESH, 1);
        }

        return $response;
    }
}
