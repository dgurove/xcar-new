<?php

namespace App\Notifications;

use App\Offers\OfferNumber;
use App\Support\Surface;
use App\Users\User;

/**
 * Вид XCAR Tasks (tasks.xcar.ru, 29.11.2026, начальник: «отдельное приложение для уведомлений», потом — список задач; владелец:
 * «пусть пользуются и менеджеры, и сотрудники»). Одно приложение на всех, вид по человеку, как у XCAR Pay: сотруднику со сделками
 * (админ, модератор) — лента CRM, менеджеру — лента сайта. Строка ленты открывает шторку (`x-ui.deal-sheet`) со страницей
 * уведомления в его основном приложении; так же — лента CRM и сайта (сделка поверх ленты, `sheet`).
 */
final class TasksView
{
    /** Сотрудник видит ленту CRM — и тогда, когда у него есть и свои сделки. */
    public static function staff(?User $user = null): bool
    {
        return (bool) ($user ?? auth()->user())?->canEditDeals();
    }

    /** Чья лента в XCAR Tasks: сотруднику — CRM, остальным — сайта. */
    public static function feed(?User $user = null): Surface
    {
        return self::staff($user) ? Surface::Crm : Surface::Site;
    }

    public static function here(): bool
    {
        return Surface::current() === Surface::Tasks;
    }

    /**
     * Адрес шторки строки ленты — страница уведомления полным адресом; null — строка ведёт как обычно.
     * В XCAR Tasks — всё, что ведёт в CRM или на сайт (сделка, машина, письма, чат): уйти в другое приложение нельзя. В ленте CRM и
     * сайта (29.11.2026, владелец: «чтобы и там и там похоже и удобнее») — только сделка и машина: лента остаётся под шторкой,
     * закрыл — следующее; остальное (чат, почта, списки) — переходом, как было. Лента и настройки уведомлений — всегда на месте.
     *
     * @param  array{href?: ?string, subject?: ?string}  $data  data строки ленты
     * @param  ?Surface  $in  в каком приложении лента (вне запроса — карточка `Live\Banner` считает для всех)
     */
    public static function sheet(array $data, ?User $user = null, ?Surface $in = null): ?string
    {
        $tasks = ($in ?? Surface::current()) === Surface::Tasks;
        $surface = $tasks ? self::feed($user) : ($in ?? Surface::current());
        if (! in_array($surface, [Surface::Crm, Surface::Site], true)) {
            return null;
        }
        $href = NoticeLink::for($data, $surface);
        $url = str_starts_with($href, 'http') ? $href : $surface->url($href);
        $host = parse_url($url, PHP_URL_HOST);
        $path = (string) parse_url($url, PHP_URL_PATH);
        // Список CRM с окном машины (`/offers?…&peek=N`: оценки, «Горит») — сразу страница машины: шторка в шторке не нужна.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if ($host === Surface::Crm->host() && $path === '/offers' && is_string($query['peek'] ?? null) && ($car = self::car($query['peek']))) {
            $url = $car;
            $path = (string) parse_url($url, PHP_URL_PATH);
        }
        // Задача (`TaskNotice`, 13.12.2026) — не шторкой: свой экран задач с её машиной (`/?task=`).
        if (! in_array($host, [Surface::Crm->host(), Surface::Site->host()], true) || str_starts_with($path, '/account/notifications')
            || ($path === '/' && isset($query['task']))) {
            return null;
        }
        if (! $tasks && ($host !== $surface->host() || ! self::isDeal($path))) {
            return null;
        }

        return $url;
    }

    /** Страница машины CRM по номеру — один запрос на номер за запрос (лента оценок, карточка считает три приложения). */
    private static function car(string $number): ?string
    {
        return once(fn () => OfferNumber::find($number)?->crmUrl());
    }

    /** Страница сделки или машины: CRM `/offers/N`, `/work/deals/N`; сайт `/deals/N`, гараж `/garage/cars/N`. */
    private static function isDeal(string $path): bool
    {
        return preg_match('~^/(?:offers/\d+|work/deals/\d+|deals/\d+|garage/cars/\d+)(?:/|$)~', $path) === 1;
    }
}
