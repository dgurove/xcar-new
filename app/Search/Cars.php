<?php

namespace App\Search;

use App\Cars\Category;
use App\Garage\Car as GarageCar;
use App\Mail\Candidate;
use App\Mail\Extraction\Code;
use App\Offers\Binding;
use App\Offers\Deal;
use App\Offers\LegacyClaim;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Support\Ago;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\HtmlString;

/**
 * Группа «ТС» выдачи: машина целиком — попадания из предложений, ТС парковки, сделок и гаража — одна строка на запись
 * машины (`Cars\Car`); номер из таблицы Кати и цепочка «Из писем» встают к ней по номеру убытка или VIN. Где машина —
 * фразой кусками: «в сделке у Иванова», «Краснопутиловская, с 8 окт», «в таблице Кати, не заведена». Точное совпадение
 * номера или VIN — первым, живые раньше закрытых.
 */
final class Cars
{
    /** @var array<string, Hit> */
    private array $hits = [];

    /** @var array<string, string> номер убытка и VIN известной машины → её строка */
    private array $alias = [];

    /** @var array<int, true> предложения, что уже стоят строкой своей сделки или гаража (сайт) */
    private array $own = [];

    public function __construct(private Term $t) {}

    public function offer(Offer $o, string $link, bool $crm): void
    {
        if (isset($this->own[$o->id])) {
            return;
        }
        $key = $this->car($o->car_id, $crm ? $o->claim_ref_key : null, $o->vin);
        // Чья сделка и чей гараж — админу CRM; модератору (черновики) люди сделок ни к чему.
        $who = $crm && auth()->user()?->canManageCrm();
        $state = match ($o->state) {
            // На сайте черновик видят только в галерее и на оценке.
            OfferState::Draft => $crm ? $o->crmTab() : ($o->isGallery() ? 'в галерее' : 'нужно оценить'),
            // На сайте чужая сделка стоит у менеджера обычным предложением (опубликована для других или он в резерве до конца
            // срока) — «в сделке» выдало бы, что машину отдали (23.11.2026); своя — строкой «ваша сделка» (`siteDeal`).
            OfferState::Sold => $crm ? 'в сделке'.(($name = $o->deal?->buyer?->shortName()) && $who ? ' у '.$name : '') : 'в продаже',
            OfferState::Garage => 'в гараже'.(($name = $o->garageCar?->manager?->shortName()) && $who ? ' у '.$name : ''),
            // Где он в CRM — названием вкладки (13.10.2026), на сайте — как видит человек.
            default => $crm ? $o->crmTab() : mb_strtolower($o->state->labelFor(auth()->user())),
        };
        $hit = $this->hit($key, fn () => new Hit($o->titleWithYear(), $link, ref: $crm ? $o->claim_ref : null, vendorId: $crm ? $o->vendor_id : null));
        // Предложение главнее ТС парковки: строка ведёт в редактор, а место парковки остаётся фразой, кадр — его.
        $hit->car = $o;
        $hit->href = $link;
        $hit->external = false;
        $hit->title = $o->titleWithYear();
        array_unshift($hit->line, $state);
        // Срок обязывающего — админу CRM, только горящий (19.10.2026): красным.
        if ($who && ($word = Binding::word($o))) {
            array_splice($hit->line, 1, 0, [new HtmlString('<span class="text-danger">обязывающее '.e($o->binding_until->isPast() ? $word : 'до '.Binding::date($o->binding_until).', '.$word).'</span>')]);
        }
        // На сайте номер убытка не ищется — и выше от него не встаёт (по рангу его можно было бы угадать).
        $exact = $this->exact($crm ? $o->claim_ref_key : null, $o->vin, (string) $o->number);
        $hit->exact = $hit->exact || $exact;
        $hit->rank = min($hit->rank, $exact ? 0 : (in_array($o->state, [OfferState::Archived, OfferState::Cancelled, OfferState::Delivered], true) ? 2 : 1));
    }

    public function vehicle(Vehicle $v, string $link, bool $external = false): void
    {
        $key = $this->car($v->car_id, $v->ref_key, $v->vin);
        $where = match ($v->state) {
            VehicleState::Stored => trim(($v->yard?->name ?? 'на парковке').($v->accepted_at ? ', с '.Ago::day($v->accepted_at) : '')),
            VehicleState::Expected => 'ждём на парковке',
            VehicleState::Released => 'выдана с парковки'.($v->released_at ? ' '.Ago::day($v->released_at) : ''),
            VehicleState::Cancelled => 'не привезена',
        };
        $hit = $this->hit($key, fn () => new Hit($v->titleWithYear(), $link, ref: $v->ref, vendorId: $v->vendor_id, external: $external));
        $hit->car ??= $v;
        $hit->line[] = $where;
        $exact = $this->exact($v->ref_key, $v->vin);
        $hit->exact = $hit->exact || $exact;
        $hit->rank = min($hit->rank, $exact ? 0 : ($v->state->isFinal() ? 2 : 1));
    }

    /**
     * Номер из таблицы Кати. Живого предложения нет (не заводили или оно в архиве) — «Завести» рядом со строкой: из архива
     * оно поднимается в черновик. `$offer` — предложение этого номера, найденное одним запросом на всю выдачу.
     */
    public function legacy(LegacyClaim $c, ?Offer $offer): void
    {
        $live = $offer && ! in_array($offer->state, [OfferState::Archived, OfferState::Cancelled], true);
        $hit = $this->hit($this->key($c->claim_ref_key, null, 'l'.$c->id), fn () => new Hit($c->claim_ref, '/offers?preset=legacy', ref: $c->claim_ref));
        $hit->line[] = $live ? 'в таблице Кати' : 'в таблице Кати, не заведена';
        if (! $live) {
            $hit->action = ['url' => "/offers/legacy/{$c->id}/create", 'label' => 'Завести'];
        }
        $exact = $this->exact($c->claim_ref_key);
        $hit->exact = $hit->exact || $exact;
        $hit->rank = min($hit->rank, $exact ? 0 : 1);
    }

    public function candidate(Candidate $c, string $link): void
    {
        $key = $this->key(Code::key($c->code), $c->value('vin'), 'c'.$c->id);
        $hit = $this->hit($key, fn () => new Hit($c->title(), $link, ref: $c->code, vendorId: $c->vendor_id));
        $hit->line[] = 'в письмах, не заведена';
        $hit->rank = min($hit->rank, 1);
    }

    public function siteDeal(Deal $d): void
    {
        $this->own[$d->offer_id] = true;
        $hit = $this->hit($this->car($d->offer->car_id), fn () => new Hit($d->offer->titleWithYear(), $d->href()));
        $hit->car = $d->offer;
        $hit->href = $d->href();
        $hit->line[] = 'ваша сделка';
        $hit->rank = 0;
        // Своя сделка по точному VIN или номеру предложения — «Лучшее совпадение», как у остальных машин.
        $hit->exact = $hit->exact || $this->exact(null, $d->offer->vin, (string) $d->offer->number);
    }

    public function siteGarage(GarageCar $c): void
    {
        $this->own[$c->offer_id] = true;
        $hit = $this->hit($this->car($c->offer->car_id), fn () => new Hit($c->offer->titleWithYear(), $c->url()));
        $hit->car = $c->offer;
        $hit->href = $c->url();
        $hit->line[] = 'в гараже, '.mb_strtolower($c->state->label());
        $hit->rank = 0;
        $hit->exact = $hit->exact || $this->exact(null, $c->offer->vin, (string) $c->offer->number);
    }

    /**
     * Строки группы по порядку, не больше `$n` — без кадров: их берёт `Results` только для показанных (во «Все» — первые
     * восемь, во вкладке «ТС» — все).
     *
     * @return list<Hit>
     */
    public function all(int $n): array
    {
        $hits = array_values($this->hits);
        // Сортировка устойчивая: внутри ранга — порядок появления, каждая группа уже отсортирована свежестью.
        usort($hits, fn (Hit $a, Hit $b) => $a->rank <=> $b->rank);

        return array_map(function (Hit $h) {
            $h->line = array_values(array_unique(array_filter($h->line)));

            return $h;
        }, array_slice($hits, 0, $n));
    }

    /**
     * Кадр и силуэт строк выдачи: кадры машин — одним запросом на модель (не по запросу на строку), силуэт — тип ТС
     * (у ТС парковки — догадка по названию); номер из таблицы Кати и цепочка писем — письмом.
     *
     * @param  list<Hit>  $hits
     * @return list<Hit>
     */
    public static function pictures(array $hits): array
    {
        $cars = collect($hits)->pluck('car')->filter()->groupBy(fn ($m) => $m::class);
        foreach ($cars as $models) {
            (new EloquentCollection($models->unique(fn ($m) => $m->getKey())->values()->all()))->loadMissing('media');
        }
        foreach ($hits as $h) {
            if (! $h->car) {
                $h->icon ??= $h->action ? 'document' : 'mail';

                continue;
            }
            $h->photo = $h->car->mainPhoto();
            $h->icon = ($h->car instanceof Offer ? $h->car->category() : (Category::guess($h->title) ?? Category::Passenger))->icon();
        }

        return $hits;
    }

    private function hit(string $key, \Closure $make): Hit
    {
        return $this->hits[$key] ??= $make();
    }

    /** Строка машины; её номер убытка и VIN запоминаются — номер из таблицы Кати и цепочка писем встанут к ней. */
    private function car(int $carId, ?string $claim = null, ?string $vin = null): string
    {
        $key = 'car:'.$carId;
        $claim && $this->alias['claim:'.$claim] = $key;
        $vin && strlen($vin) === 17 && $this->alias['vin:'.$vin] = $key;

        return $key;
    }

    /** Ключ строки внешнего (таблица Кати, письма): известная машина по номеру или VIN, иначе своя строка. */
    private function key(?string $claim, ?string $vin, string $own): string
    {
        return ($claim ? $this->alias['claim:'.$claim] ?? null : null)
            ?? ($vin && strlen($vin) === 17 ? $this->alias['vin:'.$vin] ?? null : null)
            ?? ($claim ? 'claim:'.$claim : $own);
    }

    private function exact(?string $claimKey, ?string $vin = null, ?string $number = null): bool
    {
        return ($this->t->key && $claimKey === $this->t->key)
            || ($this->t->vin && $vin === $this->t->vin)
            || ($this->t->digits && $number === $this->t->digits);
    }
}
