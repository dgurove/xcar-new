<?php

namespace App\Offers;

use App\Support\Money;
use App\Users\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Уценка» (28.12.2026, Андрей через владельца: «полноценный доп фильтр ещё помимо „Новые“ и „Горящие“»): у ТС снизили закупочную
 * или цену продажи — `offers.marked_down_at`. Одна дверь: что считать снижением, ставить ли метку, списки, «⋯» машины.
 *
 * Снижает человек — CRM спрашивает «Установить метку „Уценка“?» (`price-guard.js`, `/offers/price-check`), ответ приходит полем
 * `markdown`. Снизила система или ответа нет — метка встаёт сама, её снимают в «⋯». Подняли цену или ТС ушла из продажи
 * (`Offer::saving`) — метки нет. Видят менеджеры на сайте и CRM; покупателю, гостю и галерее — никогда (`shownTo`).
 */
final class Markdown
{
    /** Поле → слово для вопроса. */
    private const PRICES = ['asking_price' => 'Цена продажи', 'floor_price' => 'Закупочная'];

    /** Состояния, в которых метка живёт: до продажи и в продаже. */
    private const STATES = [OfferState::Draft, OfferState::Gallery, OfferState::Open];

    /**
     * Куда двигаются цены: поле → [прежняя, новая], только изменившиеся. Прежняя — нынешняя, а стёртая (вернулась в продажу,
     * цену сняли и вписали заново) — последняя, что была.
     *
     * @param  array<string, mixed>  $now  новые цены (ключи — поля предложения)
     * @param  array<string, mixed>  $was  цены до правки
     * @return array<string, array{0: int, 1: int}>
     */
    private static function moves(Offer $offer, array $now, array $was): array
    {
        $moves = [];
        foreach (array_intersect_key(self::PRICES, $now) as $field => $_) {
            $to = (int) $now[$field];
            if ($to <= 0 || (int) ($was[$field] ?? 0) === $to) {
                continue;
            }
            $from = (int) ($was[$field] ?? 0) ?: ($offer->exists ? self::last($offer, $field) : null);
            if ($from && $from !== $to) {
                $moves[$field] = [$from, $to];
            }
        }

        return $moves;
    }

    /** Последняя цена, что стояла у предложения до того, как её стёрли (`PriceHistory` — те же записи). */
    private static function last(Offer $offer, string $field): ?int
    {
        $row = DB::table('car_events')->where('offer_id', $offer->id)->where('type', OfferEventType::Updated->value)
            ->whereRaw("(payload->'changes'->?->>0)::numeric > 0", [$field])->orderByDesc('id')
            ->selectRaw("payload->'changes'->?->>0 as was", [$field])->first();

        return $row ? (int) $row->was : null;
    }

    /**
     * Что спросить до сохранения: «Цена продажи 1 820 000 → 1 770 000 ₽» — по строке на сниженную цену; null — ничего не снижают.
     * `$whole` — шторки, что пишут цены сразу (снова в продажу, переоценка); обычная правка закупочной при живых подтверждениях
     * не встаёт, а ждёт переоценки (`Reprice`) — спросит она.
     */
    public static function question(Offer $offer, array $data, bool $whole = false): ?string
    {
        if (! $whole && ! in_array($offer->state, self::STATES, true)) {
            return null;
        }
        if (! $whole && $offer->floor_price && ! empty($data['floor_price']) && (int) $data['floor_price'] !== $offer->floor_price && Reprice::hasAffected($offer)) {
            unset($data['floor_price']);
        }
        $down = array_filter(self::moves($offer, $data, $offer->only(array_keys(self::PRICES))), fn ($m) => $m[1] < $m[0]);

        return $down ? implode("\n", array_map(fn ($f, $m) => self::PRICES[$f].' '.str_replace(' ', "\u{a0}", Money::plain($m[0], sign: false).' → '.Money::plain($m[1])), array_keys($down), $down)) : null;
    }

    /** Ответ человека на вопрос: да, нет или не спрашивали. */
    public static function answered(): ?bool
    {
        return request()->has('markdown') ? request()->boolean('markdown') : null;
    }

    /**
     * Правка цен перед записью (`UpdateOffer`): снизили — метка по ответу, без ответа ставится; подняли — снимается.
     * Возвращает, что стало с меткой: true — поставили, false — сняли, null — как была.
     */
    public static function follow(Offer $offer, ?User $by): ?bool
    {
        $moves = self::moves($offer, array_intersect_key($offer->getDirty(), self::PRICES), $offer->getOriginal());
        if ($moves === []) {
            return null;
        }
        $had = $offer->marked_down_at !== null;
        $down = array_filter($moves, fn ($m) => $m[1] < $m[0]) !== [];
        $answer = $down && $by ? self::answered() : null;
        // Вне продажи (идёт сделка) метку ставит только ответ: её спросила шторка, что возвращает ТС в продажу.
        $on = $down && ($answer ?? in_array($offer->state, self::STATES, true));
        $offer->marked_down_at = $on ? now() : null;

        return $on ? true : ($had ? false : null);
    }

    /** ТС ушла из продажи — метке там делать нечего (`Offer::saving`). */
    public static function leaves(Offer $offer): bool
    {
        return $offer->marked_down_at !== null && $offer->isDirty('state') && ! in_array($offer->state, self::STATES, true);
    }

    /** Снижали ли цену этой ТС последней правкой: тогда метку можно поставить руками из «⋯». */
    public static function allows(Offer $offer): bool
    {
        if ($offer->marked_down_at !== null || ! in_array($offer->state, self::STATES, true) || ! $offer->asking_price && ! $offer->floor_price) {
            return false;
        }

        return self::lowered(Offer::whereKey($offer->id))->exists();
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

    /** Видна ли метка человеку на сайте: тому, кто видит заявленную и цену продажи; покупателю и в галерее — нет. */
    public static function shownTo(?User $user, bool $gallery = false): bool
    {
        return ! $gallery && $user && ! $user->isBuyer() && $user->canSeePrices();
    }

    public static function shown(Offer $offer, ?User $user): bool
    {
        return $offer->marked_down_at !== null && $offer->state !== OfferState::Draft && self::shownTo($user, $offer->isGallery());
    }

    /** Последняя смена цены была вниз — то же правило в SQL (`allows`, миграция). */
    public const LOWERED_SQL = <<<'SQL'
        coalesce((select m.now < m.was from (
            select e.id, k.f, (e.payload->'changes'->k.f->>1)::numeric as now,
                coalesce(nullif((e.payload->'changes'->k.f->>0)::numeric, 0), (select (p.payload->'changes'->k.f->>0)::numeric from car_events p
                    where p.offer_id = e.offer_id and p.type = 'updated' and p.id < e.id and (p.payload->'changes'->k.f->>0)::numeric > 0 order by p.id desc limit 1)) as was
            from car_events e cross join (values ('floor_price'), ('asking_price')) k(f)
            where e.offer_id = offers.id and e.type = 'updated' and e.payload->'changes' ?? k.f
        ) m where m.now > 0 and m.was > 0 and m.now <> m.was order by m.id desc, m.now < m.was desc limit 1), false)
        SQL;

    private static function lowered(Builder $q): Builder
    {
        return $q->whereRaw(self::LOWERED_SQL);
    }
}
