<?php

namespace App\Offers;

use App\Support\Money;
use App\Users\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Уценка» (28.12.2026, Андрей через владельца: «полноценный доп фильтр ещё помимо „Новые“ и „Горящие“»): у ТС снизили цену продажи —
 * `offers.marked_down_at`. Одна дверь: что считать снижением, ставить ли метку, списки, «⋯» машины. Закупочная ни при чём (Андрей: «гореть
 * должна, когда я продажную стоимость уменьшаю, остальное, что поставщик уценил, им не нужно знать»).
 *
 * Снижение — ТС в продаже и стала дешевле или выставлена снова дешевле, чем стояла в прошлый раз (`shown`); в черновике, что ещё не
 * продавали, прежней цены никто не видел. Снижает человек — CRM спрашивает «Установить метку „Уценка“?» (`price-guard.js`,
 * `/offers/price-check`), ответ приходит полем `markdown`. Снизила система или ответа нет — метка встаёт сама, её снимают в «⋯».
 * Подняли до прежней цены или ТС ушла из продажи (`Offer::saving`) — метки нет. Видят менеджеры и покупатели на сайте и CRM; гостю и
 * в галерее — нет (`shownTo`).
 */
final class Markdown
{
    /** Состояния, в которых метка живёт: до продажи и в продаже. */
    private const STATES = [OfferState::Draft, OfferState::Gallery, OfferState::Open];

    /** От какой цены снижают: в продаже — нынешняя, вне её — та, с которой ТС стояла в продаже. null — цену ещё никто не видел. */
    private static function base(Offer $offer): ?int
    {
        if (! $offer->exists) {
            return null;
        }
        $now = (int) $offer->getOriginal('asking_price');

        return $offer->getOriginal('state') === OfferState::Open && $now > 0 ? $now : self::shownPrice($offer, $now);
    }

    /** Цена, с которой ТС стояла в продаже в последний раз (`car_events`: смены цены вокруг ухода из `open`). */
    private static function shownPrice(Offer $offer, int $now): ?int
    {
        $left = DB::table('car_events')->where('offer_id', $offer->id)->where('type', OfferEventType::StateChanged->value)
            ->where('payload->from', OfferState::Open->value)->max('id');
        if (! $left) {
            return null;
        }
        $before = self::changes($offer)->where('id', '<', $left)->orderByDesc('id')->first();
        if ($before?->now > 0) {
            return (int) $before->now;
        }
        // До ухода цену не меняли — какой она была перед первой правкой после него.
        $after = self::changes($offer)->where('id', '>', $left)->orderBy('id')->first();

        return ((int) ($after ? $after->was : $now)) ?: null;
    }

    /** Какой была цена до того, как поставили метку: подняли, но не до неё, — ТС всё ещё уценена. */
    private static function before(Offer $offer): ?int
    {
        $rows = self::changes($offer)->where('created_at', '<=', $offer->marked_down_at->copy()->addSecond())->orderByDesc('id')->limit(10)->get();

        return ((int) $rows->first(fn ($r) => $r->was > 0)?->was) ?: null;
    }

    /** Смены цены продажи: было → стало. */
    private static function changes(Offer $offer): \Illuminate\Database\Query\Builder
    {
        return DB::table('car_events')->where('offer_id', $offer->id)->where('type', OfferEventType::Updated->value)
            ->whereRaw("jsonb_exists(payload->'changes', 'asking_price')")
            ->selectRaw("id, created_at, (payload->'changes'->'asking_price'->>0)::numeric as was, (payload->'changes'->'asking_price'->>1)::numeric as now");
    }

    /**
     * Что спросить до сохранения: «Цена продажи 1 820 000 → 1 770 000 ₽»; null — её не снижают. `$whole` — шторки, что пишут цены сразу
     * (снова в продажу, переоценка): они работают и вне продажи.
     */
    public static function question(Offer $offer, array $data, bool $whole = false): ?string
    {
        $to = (int) ($data['asking_price'] ?? 0);
        if ($to <= 0 || $to === (int) $offer->asking_price || (! $whole && ! in_array($offer->state, self::STATES, true))) {
            return null;
        }
        $from = self::base($offer);

        return $from && $to < $from
            ? 'Цена продажи '.str_replace(' ', "\u{a0}", Money::plain($from, sign: false).' → '.Money::plain($to)) : null;
    }

    /** Ответ человека на вопрос: да, нет или не спрашивали. */
    public static function answered(): ?bool
    {
        return request()->has('markdown') ? request()->boolean('markdown') : null;
    }

    /**
     * Правка цены продажи перед записью (`UpdateOffer`): снизили — метка по ответу, без ответа ставится; подняли до прежней — снимается.
     * Возвращает, что стало с меткой: true — поставили, false — сняли, null — как была.
     */
    public static function follow(Offer $offer, ?User $by): ?bool
    {
        $to = (int) $offer->asking_price;
        if (! $offer->isDirty('asking_price') || $to <= 0) {
            return null;
        }
        $from = self::base($offer);
        $had = $offer->marked_down_at !== null;
        if ($from && $to < $from) {
            // Вне продажи (идёт сделка) метку ставит только ответ: её спросила шторка, что возвращает ТС в продажу.
            if (($by ? self::answered() : null) ?? in_array($offer->state, self::STATES, true)) {
                $offer->marked_down_at = now();

                return true;
            }
        } elseif ($had && $to < self::before($offer)) {
            return null;
        }
        $offer->marked_down_at = null;

        return $had ? false : null;
    }

    /** ТС ушла из продажи — метке там делать нечего (`Offer::saving`). */
    public static function leaves(Offer $offer): bool
    {
        return $offer->marked_down_at !== null && $offer->isDirty('state') && ! in_array($offer->state, self::STATES, true);
    }

    /** Поставить метку руками из «⋯» — любой ТС в продаже (у них была своя метка «Уценка», 20.10.2026). */
    public static function allows(Offer $offer): bool
    {
        return $offer->marked_down_at === null && $offer->state === OfferState::Open && $offer->asking_price > 0;
    }

    /** «Поставить метку» и «Снять метку» в «⋯» машины. */
    public static function set(Offer $offer, bool $on, User $by): void
    {
        DB::transaction(function () use ($offer, $on, $by) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if (($offer->marked_down_at !== null) === $on || ($on && ! in_array($offer->state, self::STATES, true))) {
                return;
            }
            $offer->forceFill(['marked_down_at' => $on ? now() : null])->save();
            $offer->log(OfferEventType::Note, $by, ['text' => $on ? 'Поставлена метка «Уценка»' : 'Снята метка «Уценка»']);
        });
    }

    /** С меткой — фильтр списков. */
    public static function scope(Builder $q): Builder
    {
        return $q->whereNotNull('offers.marked_down_at');
    }

    /** Видна ли метка человеку на сайте: всем, кто видит цену продажи, покупателю тоже; гостю и в галерее — нет. */
    public static function shownTo(?User $user, bool $gallery = false): bool
    {
        return ! $gallery && $user && $user->canSeePrices();
    }

    public static function shown(Offer $offer, ?User $user): bool
    {
        return $offer->marked_down_at !== null && $offer->state !== OfferState::Draft && self::shownTo($user, $offer->isGallery());
    }
}
