<?php

namespace App\Offers;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * «Точно?» перед ценой продажи под вопросом (02.11.2026, владелец: Lexus RX 2610142042 — закупочная 3 200 000, админ вписал
 * продажу 1 200 000, через 18 дней опубликовал, менеджеры подтвердили по ней). Правило — `Margin::check`: в минус, наценка
 * меньше 5 %, продажа от двух закупочных. Спрашивает лист `price_guard_controller` до отправки (`/offers/price-check`),
 * сервер без согласия (`price_ok`) не пишет — ошибкой `price_check`, форма с ней сама ставит согласие на повтор.
 * Двери — человеком: цена продажи, закупочная админом, публикация; система, переоценка и файлы мимо.
 *
 * Ниже закупочной — не вопрос, а отказ (20.12.2026, владелец: «железное правило»): `Margin::asking` даёт `below`, согласие его не
 * снимает, ошибка — без `price_check` (форма не ставит согласие на повтор). По закупочной и тонкая наценка — «Точно?», как было.
 */
final class PriceGuard
{
    /** Что станет с ценами после правки `$data` (`asking_price`, `floor_price`), если правка их трогает. */
    public static function after(Offer $offer, array $data): ?array
    {
        if (! in_array($offer->state, [OfferState::Draft, OfferState::Open], true)) {
            return null;
        }
        $asking = array_key_exists('asking_price', $data) ? ($data['asking_price'] ?: null) : $offer->asking_price;
        $floor = array_key_exists('floor_price', $data) ? ($data['floor_price'] ?: null) : $offer->floor_price;
        if ($asking === $offer->asking_price && $floor === $offer->floor_price) {
            return null;
        }

        return Margin::asking($asking, $floor);
    }

    /** Правка цен одного предложения: под вопросом и без согласия — ошибка у поля цены продажи. */
    public static function assert(Offer $offer, array $data, bool $ok): void
    {
        if (($check = self::after($offer, $data)) && (! $ok || $check['tone'] === 'below')) {
            $pick = fn (string $key) => array_key_exists($key, $data) ? ((int) $data[$key] ?: null) : $offer->{$key};
            self::fail($check, $pick('asking_price'), $pick('floor_price'));
        }
    }

    /** Цены целиком (снова в продажу, переоценка открытого): под вопросом и без согласия — ошибка. */
    public static function assertPrices(?int $asking, ?int $floor, bool $ok): void
    {
        if (($check = Margin::asking($asking, $floor)) && (! $ok || $check['tone'] === 'below')) {
            self::fail($check, $asking, $floor);
        }
    }

    private static function fail(array $check, ?int $asking = null, ?int $floor = null): never
    {
        if ($check['tone'] === 'below') {
            throw ValidationException::withMessages(['asking_price' => $asking && $floor ? Margin::belowText($asking, $floor) : $check['title']]);
        }
        throw ValidationException::withMessages(['asking_price' => $check['title'].' '.$check['text'], 'price_check' => $check['tone']]);
    }

    /**
     * Публикация: предложения с ценой под вопросом.
     *
     * @param  iterable<Offer>  $offers
     * @return Collection<int, array{offer: Offer, tone: string, title: string, text: string}>
     */
    public static function risky(iterable $offers): Collection
    {
        return collect($offers)->map(fn (Offer $o) => ($c = Margin::asking($o->asking_price, $o->floor_price)) ? ['offer' => $o] + $c : null)->filter()->values();
    }

    /** Публикация без согласия: ошибка со списком машин. */
    public static function assertPublish(iterable $offers, bool $ok): void
    {
        $risky = self::risky($offers);
        if (($below = $risky->where('tone', 'below'))->isNotEmpty()) {
            $names = $below->map(fn ($r) => $r['offer']->title().': '.$r['text'])->implode('; ');
            throw ValidationException::withMessages(['state' => 'Цена продажи ниже закупочной. '.$names]);
        }
        if ($ok || $risky->isEmpty()) {
            return;
        }
        $names = $risky->map(fn ($r) => $r['offer']->title().': '.$r['text'])->implode('; ');
        throw ValidationException::withMessages(['state' => 'Цена под вопросом. '.$names, 'price_check' => $risky->first()['tone']]);
    }
}
