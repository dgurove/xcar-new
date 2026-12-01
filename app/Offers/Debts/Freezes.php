<?php

namespace App\Offers\Debts;

use App\Offers\Debts\Actions\SettleFreezes;
use App\Users\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Заморожен ли менеджер — одна дверь (01.12.2026, владелец: «пока у них активна заморозка, нигде не могли подтверждать
 * предложения»). Заморожен — есть открытая `DebtFreeze`. Что заморожено: подтверждения ценой и всё, что их меняет (`guard` в
 * действиях, `DebtFreezeGate` на HTTP), вид «Предложений» сайта (`x-ice.*`). Галерея, чаты, сделки, кабинет — как были.
 */
final class Freezes
{
    /** Окно и текст отказа: что будет, пока долги не закрыты (владелец: без «вы» в интерфейсе). */
    public const MESSAGE = 'Аккаунт заморожен: подтверждать предложения можно будет, когда будут закрыты долги по сделкам';

    /** Атрибут запроса: открытые заморозки по человеку (Octane — статика жила бы между запросами). */
    private const MEMO = 'debt-freezes';

    /**
     * Открытые заморозки менеджера, самые долгие первыми — один запрос на веб-запрос.
     *
     * @return Collection<int, DebtFreeze>
     */
    public static function of(User $user): Collection
    {
        $load = fn () => DebtFreeze::open()->where('manager_id', $user->id)->with(['offer.media', 'offer.car', 'deal', 'author'])
            ->orderBy('waiting_since')->orderBy('id')->get();
        if (app()->runningInConsole()) {
            return $load();
        }
        $memo = request()->attributes->get(self::MEMO, []);
        if (! isset($memo[$user->id])) {
            $memo[$user->id] = $load();
            request()->attributes->set(self::MEMO, $memo);
        }

        return $memo[$user->id];
    }

    public static function on(?User $user): bool
    {
        return $user !== null && $user->hasDeals() && ! $user->isAdmin() && self::of($user)->isNotEmpty();
    }

    /** Лёд на экране: замороженный на сайте (там «Предложения»); в CRM, на парковке и в отдельных приложениях — нет. */
    public static function here(): bool
    {
        return \App\Support\Surface::current() === \App\Support\Surface::Site && self::on(auth()->user());
    }

    public static function forget(): void
    {
        if (! app()->runningInConsole()) {
            request()->attributes->remove(self::MEMO);
        }
    }

    /** Отказ в действии замороженному — текст ошибки поля и ответ бота (`UpdateHandler::confirmed`). */
    public static function guard(User $user, string $field = 'amount'): void
    {
        if (self::on($user)) {
            throw ValidationException::withMessages([$field => self::MESSAGE]);
        }
    }

    /**
     * Перепроверить заморозки на запросе замороженного (`DebtFreezeGate`): сделал — оттаивает сразу. После своего POST — на первом
     * же запросе (`fresh`), иначе не чаще раза в минуту (у каждой заморозки — расчёт хода сделки).
     */
    public static function recheck(User $user, bool $fresh = false): void
    {
        if (self::of($user)->isEmpty()) {
            return;
        }
        $key = 'debt-freeze:check:'.$user->id;
        if (! $fresh && Cache::has($key)) {
            return;
        }
        Cache::put($key, 1, 60);
        if (rescue(fn () => app(SettleFreezes::class)->forManager($user->id), 0, report: true) > 0) {
            self::forget();
        }
    }

    /**
     * Окно «Ваш аккаунт заморожен»: самая долгая сделка, сколько ещё, отпечаток набора (окно само открывается раз на новый набор).
     *
     * @return array{top: DebtFreeze, more: int, print: string, checking: bool}|null
     */
    public static function summary(User $user): ?array
    {
        $all = self::of($user);
        if ($all->isEmpty()) {
            return null;
        }
        $top = $all->first();

        // «И ещё N сделок» — сделками: по одной сделке бывает две заморозки (шаг и подбор).
        return ['top' => $top, 'more' => $all->pluck('deal_id')->unique()->count() - 1, 'print' => md5($all->pluck('id')->sort()->implode(',')), 'checking' => self::checking($top)];
    }

    /** Оплата по заморозке заявлена («Оплатил наличными», документ об оплате) и ждёт нашей проверки. */
    public static function checking(DebtFreeze $freeze): bool
    {
        if (! in_array($freeze->key, [Debt::FEE, Debt::CAR], true)) {
            return false;
        }

        return (ManagerDebts::invoiceOf($freeze)?->claimed() ?? 0) > 0;
    }

    /** Сделка держит заморозку — снежинка в строках вкладок CRM; все открытые — одним запросом на веб-запрос. */
    public static function frozenDeal(int $dealId): bool
    {
        $ids = app()->runningInConsole() ? null : request()->attributes->get('debt-frozen-deals');
        if ($ids === null) {
            $ids = DebtFreeze::open()->pluck('deal_id')->flip()->all();
            app()->runningInConsole() || request()->attributes->set('debt-frozen-deals', $ids);
        }

        return isset($ids[$dealId]);
    }

    /** Открытые заморозки сделки (CRM: шаг, деньги, строки вкладок). @return Collection<int, DebtFreeze> */
    public static function ofDeal(int $dealId): Collection
    {
        return DebtFreeze::open()->where('deal_id', $dealId)->with('author')->get();
    }
}
