<?php

namespace App\Support;

use App\Notifications\TasksView;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferNumber;
use Illuminate\Support\Str;

/**
 * Шторка сделки поверх приложения одного раздела (`x-ui.deal-sheet`, `deal_sheet_controller`): XCAR Chat и XCAR Mail
 * (20.11.2026), XCAR Pay (22.11.2026), XCAR Tasks (29.11.2026); и над лентой уведомлений CRM и сайта (`TasksView::sheet`). Из установленного приложения в другое не уйти (iPhone открыл бы Safari, где человек не вошёл), поэтому
 * ссылка на машину грузит во фрейм шторки настоящую страницу CRM или сайта; вход общий (cookie `.xcar.ru`).
 */
final class DealSheet
{
    /** Есть ли шторка на этом хосте. */
    public static function here(): bool
    {
        return Surface::current()->single();
    }

    /** Атрибуты ссылки, что открывает шторку; на других хостах — ничего, ссылка ведёт как обычно. */
    public static function attrs(): string
    {
        return self::here() ? 'data-deal-sheet data-turbo="false"' : '';
    }

    /**
     * Атрибуты ссылки карточки на страницу CRM (путь `/offers/N`, `/work/deals/N`): в приложении одного раздела — шторкой с полным
     * адресом CRM (XCAR Pay, 22.11.2026: в карточке ссылки «ТС», «Сделка», «Счёт»), в CRM — её путём во весь экран из окна.
     */
    public static function crmLink(string $path): string
    {
        return self::here()
            ? 'href="'.e(Surface::Crm->url($path)).'" data-deal-sheet data-turbo="false"'
            : 'href="'.e($path).'" data-turbo-frame="_top"';
    }

    /**
     * Шторка, открытая сразу по адресу (XCAR Pay, 22.11.2026: ссылки уведомлений `?deal=` / `?car=`, `NoticeLink::pay`): сотруднику
     * со сделками — страница CRM, менеджеру — его сделка на сайте (чужая — ничего). Вне приложений одного раздела — null.
     */
    public static function requested(): ?string
    {
        $user = auth()->user();
        // XCAR Tasks (29.11.2026): `?notice=` из пуша — страница этого уведомления человека (`TasksView::sheet`); строки ленты нет —
        // адрес из `open` (только CRM и сайт: `sheet` чужие хосты не пускает).
        if ($user && Surface::current() === Surface::Tasks) {
            $id = request()->query('notice');
            $item = is_string($id) && Str::isUuid($id) ? $user->notifications()->find($id) : null;
            $open = request()->query('open');
            // Задача из пуша (`?task=` → `?car=N`, 13.12.2026): сотруднику — машина CRM.
            $car = request()->query('car');
            $offer = $user->canEditDeals() && is_string($car) && ctype_digit($car) ? OfferNumber::find($car) : null;

            return match (true) {
                $offer !== null => $offer->crmUrl(),
                (bool) $item => TasksView::sheet($item->data, $user),
                is_string($open) && preg_match('~^https?://~', $open) === 1 => TasksView::sheet(['href' => $open], $user),
                default => null,
            };
        }
        // Только XCAR Pay: в почте `?car=` — номер ТС парковки, а не машины CRM.
        if (! $user || Surface::current() !== Surface::Pay) {
            return null;
        }
        $staff = $user->canEditDeals();
        $id = request()->query('deal');
        $car = request()->query('car');
        if (is_string($id) && ctype_digit($id) && ($deal = Deal::find((int) $id))) {
            return $staff ? Surface::Crm->url('/work/deals/'.$deal->id) : ($deal->buyer_id === $user->id ? self::site($deal->href()) : null);
        }
        if (is_string($car) && ($offer = OfferNumber::find($car)) !== null) {
            if ($staff) {
                return $offer->crmUrl();
            }
            $deal = Deal::where('offer_id', $offer->id)->where('buyer_id', $user->id)->latest('id')->first();

            return $deal ? self::site($deal->href()) : null;
        }

        return null;
    }

    private static function site(string $path): string
    {
        return str_starts_with($path, 'http') ? $path : Surface::Site->url($path);
    }

    /** Машина CRM: в XCAR Mail — страница CRM целиком во фрейм шторки, в CRM — свой путь. */
    public static function crm(Offer $offer): string
    {
        return self::here() ? $offer->crmUrl() : $offer->crmPath();
    }

    /** Строка «Оплат» XCAR Pay (22.11.2026): шторкой «Оплата сделки» CRM — только «Продажа», вся сделка кнопкой. */
    public static function money(Offer $offer, ?Deal $deal = null): string
    {
        return Surface::Crm->url('/offers/'.$offer->number.'/money'.($deal ? '?deal='.$deal->id : ''));
    }
}
