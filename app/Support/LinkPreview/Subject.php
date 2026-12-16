<?php

namespace App\Support\LinkPreview;

use App\Offers\Deal;
use App\Offers\Offer;
use App\Support\Surface;
use Illuminate\Http\Request;

/**
 * Что показать в превью ссылки (15.12.2026, владелец: ссылка на сделку в WhatsApp пришла «Вход | XCAR» — «непонятно, что за
 * ведро»): машина по адресу — фото и название, ниже «Сделка XCAR» или «Предложение XCAR». Ни цены, ни убытка, ни вендора, ни VIN:
 * превью собирается без входа, его видит любой, у кого ссылка. Не машина — общая карточка приложения хоста.
 */
final readonly class Subject
{
    private function __construct(public ?Offer $offer, public string $title, public ?string $line) {}

    public static function from(Request $request, Surface $surface): self
    {
        $path = trim($request->path(), '/');
        $deal = null;
        $offer = null;
        if ($surface === Surface::Site && preg_match('~^deals/(\d+)$~', $path, $m)) {
            $deal = Deal::find((int) $m[1]);
            $offer = $deal?->offer;
        } elseif (in_array($surface, [Surface::Site, Surface::Crm], true) && preg_match('~^offers/(\d+)$~', $path, $m)) {
            $offer = Offer::where('number', $m[1])->first();
        } elseif ($surface === Surface::Crm && preg_match('~^\d+$~', (string) $request->query('peek'))) {
            // Ссылка на список CRM с открытой машиной (`?peek=номер`).
            $offer = Offer::where('number', (string) $request->query('peek'))->first();
        }
        if ($offer) {
            $isDeal = $deal || ($surface === Surface::Crm && $offer->deal);

            return new self($offer, $offer->titleWithYear(), $isDeal ? 'Сделка XCAR' : 'Предложение XCAR');
        }

        // Не машина — только название приложения, без подписи (16.12.2026, владелец: «Это не оптовая площадка автомобилей, это просто
        // XCAR»; слова «оптовая» и «площадка» о нас нигде нет).
        return new self(null, $surface->label(), null);
    }
}
