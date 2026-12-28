<?php

namespace App\Offers\Share;

use App\Offers\Offer;
use App\Offers\OfferNumber;
use App\Offers\PriceView;
use App\Offers\Tag;
use App\Park\Vehicle;
use App\Purchases\Car;
use App\Support\Money;
use App\Support\Surface;
use App\Support\Units;
use App\Users\User;

/**
 * Строки для текста в мессенджер: ключ, подпись, значение, включено ли по
 * умолчанию. Собирает клиент из отмеченных — цена одной строкой, метка НДС в конце.
 */
final class Caption
{
    /**
     * Делится как сотрудник — только админ в CRM: заявленная строкой, полный VIN, знак на фото по выбору. На сайте админ
     * делится как менеджер (08.10.2026).
     */
    public static function staff(?User $user): bool
    {
        return ($user?->isAdmin() ?? false) && Surface::inCrm();
    }

    /** @return list<array{key: string, label: string, value: string, on: bool, group: ?string}> */
    public static function fields(Offer $offer, ?User $user): array
    {
        $money = fn ($v) => $v ? Money::plain($v, sign: false) : null;
        $staff = self::staff($user);
        $crm = Surface::inCrm();
        $price = PriceView::for($offer, $user);
        // Цены — последней строкой: клиент собирает отмеченные сверху вниз, цены склеивает стрелкой «от → до» в конце.
        // VIN — как этому человеку на сайте (`Offer::vinFor`): скрытый уходит маской.
        $rows = [
            // Номер с датой — первой строкой с решёткой (`#2610041229`); черновику его выдаёт `Subject::offer` при шеринге.
            // На xcar по умолчанию снят, ДЛ там нет совсем: номер убытка и ДЛ — внутренние (владелец 10.10.2026).
            ['number', 'Номер', OfferNumber::shared($offer) ? '#'.$offer->number : null, $crm],
            ['dl', 'ДЛ', $crm && $offer->leaseRef() ? 'ДЛ '.$offer->leaseRef() : null, true],
            ['model', 'Марка, модель, год', $offer->titleWithYear(), true],
            // VIN — сразу под машиной (владелец 05.10.2026: «вин повыше»), без слова «VIN».
            ['vin', 'VIN', $offer->vin ? ($staff ? $offer->vin : $offer->vinFor($user)) : null, true],
            ['city', 'Город', $offer->saleCity()?->title(), true],
            // Характеристики — одной строкой через «; » (группа `tech`, склеивает клиент): «Автоматическая, Полный; Бензин; 1,5 л; 72 000 км».
            ['specs', 'КПП, привод, кузов', implode(', ', array_filter([$offer->transmission?->label(), $offer->drive?->label(), $offer->body?->label()])) ?: null, true, 'tech'],
            // Топливо — своей галкой, по умолчанию включена (владелец 05.10.2026: «это важно»).
            ['fuel', 'Топливо', $offer->fuel?->label(), true, 'tech'],
            ['engine', 'Двигатель', $offer->engine_volume ? implode(', ', array_filter([Units::liters($offer->engine_volume), Units::hp($offer->engine_power)])) : null, true, 'tech'],
            ['mileage', 'Пробег', Units::km($offer->mileage, plain: true), true, 'tech'],
            // Метки на xcar по умолчанию сняты (21.10.2026, владелец), в CRM — как были.
            ['tags', 'Метки', implode(', ', array_filter($offer->tags ?? [], fn ($t) => ! Tag::isBuiltIn($t))) ?: null, $crm],
            // Строкой с глаголом, а не голой датой (владелец 04.10.2026): в тексте без подписей «07.10.2026 17:00» ни о чём не говорит.
            ['until', 'Приём подтверждений до', $offer->bids_close_at ? 'Подтвердить до '.$offer->bids_close_at->translatedFormat('d.m.Y H:i') : null, false],
            // Заявленная — «от», по умолчанию включена (владелец 05.10.2026): «779 000 → 920 000». Закупочной в тексте нет ни у кого:
            // сотруднику заявленная та же, что на сайте (пустая — закупочная вверх до тысячи).
            ['publish_price', 'Заявленная', $staff ? $money($offer->declaredPrice()) : ($price->visible ? $money($price->declared) : null), true],
            ['price', 'Цена', $price->visible ? $money($offer->asking_price) : null, true],
            // Ссылка на машину на сайте — последней строкой; из CRM включена (владелец 07.10.2026: «очень не хватает ссылки»).
            ['link', 'Ссылка', self::link($offer), $crm],
        ];

        return self::rows($rows);
    }

    /** Машина закупки: ДЛ (на xcar — номер машины в закупке) и наша цена вместо номера и цены оффера, срок — приём цен по закупке. */
    public static function car(Car $car, ?User $user): array
    {
        $money = fn ($v) => $v ? Money::plain($v, sign: false) : null;
        $prices = $user?->canSeePrices() ?? false;
        $crm = Surface::inCrm();
        $rows = [
            ['number', 'Номер', $car->shownNumber(), $crm],
            ['city', 'Город', $car->settlement?->title() ?? $car->city, true],
            ['model', 'Марка, модель, год', $car->titleWithYear(), true],
            ['vin', 'VIN', $car->vin ?: null, true],
            ['specs', 'КПП, топливо', implode(', ', array_filter([$car->transmission?->label(), $car->fuel?->label()])) ?: null, true, 'tech'],
            ['engine', 'Двигатель', $car->engine_volume ? implode(', ', array_filter([Units::liters($car->engine_volume), Units::hp($car->engine_power)])) : null, true, 'tech'],
            ['mileage', 'Пробег', Units::km($car->mileage, plain: true), false, 'tech'],
            ['encumbrance', 'Обременения', $car->fssp ? 'ФССП' : null, false],
            ['until', 'Приём цен до', $car->purchase?->offers_close_at?->translatedFormat('d.m.Y H:i'), false],
            ['price', 'Наша цена', $prices ? $money($car->price_listing) : null, true],
            ['link', 'Ссылка', $car->purchase ? Surface::Site->url("/purchases/{$car->purchase->number}/{$car->ref}") : null, $crm],
        ];

        return self::rows($rows);
    }

    /**
     * ТС парковки (02.11.2026, владелец: «на парковке почему шеринга нет? — только админам»): номер убытка, машина, VIN,
     * госномер, где стоит; вендор — по желанию. Цен и ссылки нет — машина не в продаже.
     */
    public static function vehicle(Vehicle $vehicle): array
    {
        return self::rows([
            ['ref', 'Номер убытка', $vehicle->ref ?: null, true],
            ['model', 'Марка, модель, год', $vehicle->titleWithYear(), true],
            ['vin', 'VIN', $vehicle->vin ?: null, true],
            ['plate', 'Госномер', $vehicle->plate ?: null, true],
            ['yard', 'Парковка', $vehicle->yard?->name, false],
            ['vendor', 'Вендор', $vehicle->vendor?->name, false],
        ]);
    }

    /**
     * Текст для пересылки клиенту — подпись PDF в боте предложений (21.10.2026, владелец: «как при шеринге, без VIN и меток»):
     * машина, город, характеристики одной строкой через «; », цена продажи и «с НДС». Склейка — та же, что у
     * `share_controller.js` (`caption`); заявленной, номера, срока и ссылки нет. От человека не зависит: цену продажи любой
     * менеджер и админ видят одну (`PriceView`), в галерее её нет ни у кого.
     */
    public static function forward(Offer $offer): string
    {
        $lines = [];
        $group = null;
        foreach (self::fields($offer, null) as $f) {
            if (! in_array($f['key'], ['model', 'city', 'specs', 'fuel', 'engine', 'mileage'], true)) {
                continue;
            }
            if ($f['group'] && $f['group'] === $group) {
                $lines[count($lines) - 1] .= '; '.$f['value'];
            } else {
                $lines[] = $f['value'];
            }
            $group = $f['group'];
        }
        if ($offer->asking_price && ! $offer->isGallery()) {
            $lines[] = Money::plain($offer->asking_price, sign: false).self::vatMark($offer);
        }

        return implode("\n", $lines);
    }

    /** Адрес предложения на сайте — для текста и «Скопировать ссылку». */
    public static function link(Offer $offer): ?string
    {
        return OfferNumber::shared($offer) ? Surface::Site->url("/offers/{$offer->number}") : null;
    }

    private static function rows(array $rows): array
    {
        return array_values(array_map(fn ($r) => ['key' => $r[0], 'label' => $r[1], 'value' => (string) $r[2], 'on' => $r[3], 'group' => $r[4] ?? null],
            array_filter($rows, fn ($r) => $r[2] !== null && $r[2] !== '')));
    }

    /** НДС у цены — тем же словом, что на сайте (`Offer::vatWord`, 26.12.2026); не указан — ничего. VIN в тексте — без слова «VIN». */
    public static function vatMark(Offer $offer): string
    {
        return ($word = $offer->vatWord()) ? ' '.$word : '';
    }
}
