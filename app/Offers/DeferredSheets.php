<?php

namespace App\Offers;

use Illuminate\Support\HtmlString;

/**
 * Шторки страницы и окна машины — фоном (20.12.2026, владелец: «догружать фоном»; было 370 из 520 КБ страницы и треть её
 * отрисовки, а открывают одну-две). Страница (`admin/offers/edit`) и окно (`admin/car/window`) на GET зовут `begin`; кусок со
 * шторкой спрашивает `hold` и, если ответ есть, ставит его — пустой `<dialog>` с тем же `id` и рецептом (кусок и его
 * аргументы), а не саму шторку. Клиент (`lib/deferred-sheets.js`) через секунду покоя забирает все пустые одним запросом
 * `GET /offers/{n}/sheets` (`CarSheetsController`) и ставит на место; нажали раньше — ждёт тот же запрос.
 *
 * Сразу рисуется то, что должно стоять открытым (`$open`, `session('open_sheet')`, ошибки формы и введённое — `begin` не
 * включается), ответы потоком и POST. Новой шторке — свой кусок `parts/…` в `PARTS` и ветка в `admin/car/deferred-sheets`.
 * Отложить можно только шторку, в которой нет полей чужой формы (`form=` наружу), слушателей `@window` кроме своего
 * открытия и разметки, которую читают снаружи.
 */
final class DeferredSheets
{
    private const KEY = 'deferred-sheets';

    /** Кусок → что из рецепта он берёт (остальное отбрасывается). */
    public const PARTS = [
        'deal.buyer-data' => ['deal', 'key', 'ready', 'for', 'change', 'lead'],
        // «Данные ТС» окна (`admin/offers/car-sheet`): форма окна — своя у машины, обязательные — из трёх.
        'car.edit' => ['required', 'taken'],
        // «Внести подтверждение» (`x-offer.bid-for`) — машины окна.
        'offer.bid-for' => [],
        // «Кто заберёт» с парковки (`x-deal.park-release`) — своей сделки.
        'deal.receiver' => ['deal'],
        // «Назначить вывоз» дорожки (`x-logistics.lane`).
        'logistics.assign' => [],
        // «Задача сотруднику» (`admin/car/task-plate`).
        'task.new' => [],
    ];

    /** Включить на этот запрос: страница или окно машины, обычный GET без ошибок формы. */
    public static function begin(Offer $offer, ?Deal $pastDeal = null): void
    {
        $request = request();
        if (! config('xcar.deferred_sheets') || ! $request->isMethod('GET') || session()->hasOldInput() || session('errors')?->any()) {
            return;
        }
        $request->attributes->set(self::KEY, '/offers/'.$offer->number.'/sheets'.($pastDeal ? '?deal='.$pastDeal->id : ''));
    }

    /** Пустая шторка вместо настоящей — или null: рисовать сразу. */
    public static function hold(string $id, string $part, array $args, bool $open = false): ?HtmlString
    {
        $from = request()->attributes->get(self::KEY);
        if (! $from || $open || session('open_sheet') === $id || ! isset(self::PARTS[$part])) {
            return null;
        }

        return new HtmlString('<dialog id="'.e($id).'" class="sheet" data-sheet-target="dialog" data-deferred="'
            .e(json_encode([$part, array_intersect_key($args, array_flip(self::PARTS[$part]))], JSON_UNESCAPED_UNICODE)).'" data-deferred-from="'.e($from).'"></dialog>');
    }

    /**
     * Рецепты запроса → что рисовать: `[[id, кусок, аргументы], …]`. Сделка — только этой машины (её текущая, последняя,
     * гаражная или параллельная), модели — уже прочитанные `CarView`.
     *
     * @param  array<string, mixed>  $want
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function resolve(CarView $view, array $want): array
    {
        $out = [];
        foreach ($want as $id => $recipe) {
            [$part, $args] = is_array($recipe) && count($recipe) === 2 ? array_values($recipe) : [null, null];
            if (! is_string($id) || ! is_string($part) || ! isset(self::PARTS[$part]) || ! is_array($args)) {
                continue;
            }
            $args = array_intersect_key($args, array_flip(self::PARTS[$part]));
            if (array_key_exists('deal', $args) && ! ($args['deal'] = self::deal($view, (int) $args['deal']))) {
                continue;
            }
            if ($part === 'car.edit') {
                $args = ['form' => 'detail-edit-'.$view->offer->number, 'required' => array_values(array_intersect(['vendor_id', 'claim_ref', 'brand_id'], (array) ($args['required'] ?? []))),
                    'taken' => array_values(array_intersect(['city', 'fact'], (array) ($args['taken'] ?? [])))];
            }
            $out[] = [$id, $part, $args];
        }

        return $out;
    }

    private static function deal(CarView $view, int $id): ?Deal
    {
        $offer = $view->offer;
        foreach ([$view->deal, $view->garageCar?->deal, $offer->relationLoaded('deal') ? $offer->deal : null, $offer->relationLoaded('lastDeal') ? $offer->lastDeal : null] as $deal) {
            if ($deal && $deal->id === $id && $deal->offer_id === $offer->id) {
                return $deal;
            }
        }
        $deal = Deal::where('offer_id', $offer->id)->find($id);

        return $deal?->setRelation('offer', $offer);
    }
}
