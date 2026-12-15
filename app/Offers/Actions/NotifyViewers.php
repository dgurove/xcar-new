<?php

namespace App\Offers\Actions;

use App\Live\Publisher;
use App\Live\Topics;
use App\Notifications\BuyerWaitedNotice;
use App\Notifications\DealOpenedNotice;
use App\Notifications\GalleryInterestOnSaleNotice;
use App\Notifications\OfferPublishedNotice;
use App\Notifications\SlotPublishedNotice;
use App\Notifications\UrgentOfferNotice;
use App\Offers\AudienceRules;
use App\Offers\Interest;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\OfferViewer;
use App\Purchases\Car as PurchaseCar;
use App\Support\Nav;
use App\Users\Role;
use App\Users\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * «Новое предложение» тем, чья волна наступила и кому о нём ещё не писали. Публикация «сейчас» зовёт сразу, часы
 * (offers:tick) — для слота и следующих волн; тогда же карточка въезжает им в каталог. Часы пишут человеку одно
 * уведомление на всё, что открылось ему за тик: «Опубликовано 17 предложений» (слот, владелец 03.10.2026), одно —
 * как раньше. Вышло из закупки по контрпредложению — тем, кто называл за ТС цену в закупке, своё «ТС из закупки
 * в продаже» на каждое. Покупателям менеджера (12.10.2026) — вместе с волной менеджера: видящим всё — «Новое
 * предложение» одним на пачку (или «В продаже, вы отмечали интерес»), а «выбранным», что ждали машину из галереи, —
 * менеджеру «ждал, откройте».
 *
 * Сразу пишем только о срочных — всем, и о «Открыты только Вам» — одному (`solo`: в волнах он один, как пачка в
 * каталоге). Остальное — пачкой после 5 минут тишины, без ленты (`NotifyNewOffers`, 16.10.2026) по отметке `notified_at`,
 * что ставится здесь. Адресное «вы отмечали интерес» остаётся, «ТС из закупки, где вы называли цену» — нет; покупателям
 * общей рассылки тоже нет.
 *
 * Машина в сделке, опубликованная для других менеджеров (`PublishDeal`, 12.11.2026), — те же волны: каждому, чья волна
 * наступила, — «Новое предложение» (`DealOpenedNotice`), покупателям менеджеров — ничего (публикация сделки не для них).
 */
final class NotifyViewers
{
    public function __construct(private Publisher $publish) {}

    public function __invoke(Offer $offer, bool $live = false): int
    {
        if ($offer->state !== OfferState::Open && ! $offer->showsDealAsOpen()) {
            return 0;
        }
        $due = OfferViewer::where('offer_id', $offer->id)->whereNull('notified_at')->where('opens_at', '<=', now())
            // У публикации сделки строки продажи — история, не волна (`SyncViewers`).
            ->when($offer->state === OfferState::Sold, fn ($q) => $q->where('opens_at', '>=', $offer->deal_published_at))->pluck('user_id')->all();
        if (! $due) {
            return 0;
        }
        OfferViewer::where('offer_id', $offer->id)->whereIn('user_id', $due)->update(['notified_at' => now()]);
        $managers = User::whereIn('id', $due)->get();
        $this->badges($managers);
        if ($offer->state === OfferState::Sold) {
            $this->dealOpened($offer, $managers);

            return count($due);
        }
        // Срочное — всем одно громкое «Срочно: …» (12.10.2026), без «из закупки» и «вы отмечали интерес».
        if ($offer->isUrgent()) {
            // Из других регионов (22.10.2026) — без звонка: в его каталоге машины по умолчанию нет.
            $managers->filter(fn (User $u) => $offer->regionOpenTo($u))->each(fn (User $u) => $u->notify(new UrgentOfferNotice($offer, $u)));
            $this->buyers([$offer->id => $due], collect([$offer->id => $offer]));
            if ($live) {
                $this->publish->card($offer->number, Topics::CATALOG);
            }

            return count($due);
        }

        $this->announcePurchase($offer);
        // Отмечали интерес в галерее — своё «В продаже, вы отмечали интерес» вместо «Нового предложения» (12.10.2026).
        $liked = self::galleryInterest($offer);
        [$ours, $managers] = $managers->partition(fn ($u) => in_array($u->id, $liked, true));
        Notification::send($ours, new GalleryInterestOnSaleNotice($offer));
        if (self::solo($offer->id)) {
            Notification::send($managers, new OfferPublishedNotice($offer));
        }
        $this->buyers([$offer->id => $due], collect([$offer->id => $offer]));
        if ($live) {
            $this->publish->card($offer->number, Topics::CATALOG);
        }

        return count($due);
    }

    /**
     * Сделали срочной уже опубликованную (`MakeUrgent`, 15.12.2026): громкое «Срочно …» каждому, кому машина открыта, — и
     * тем, кому уже писали, — и их покупателям. Неуведомлённым отметка ставится здесь же: часы второй раз не напишут.
     *
     * @return int сколько менеджеров уведомили
     */
    public function urgent(Offer $offer): int
    {
        if ($offer->state !== OfferState::Open || ! $offer->isUrgent()) {
            return 0;
        }
        $ids = DB::table('offer_viewers')->where('offer_id', $offer->id)->where('opens_at', '<=', now())->pluck('user_id')->all();
        if (! $ids) {
            return 0;
        }
        OfferViewer::where('offer_id', $offer->id)->whereIn('user_id', $ids)->whereNull('notified_at')->update(['notified_at' => now()]);
        $managers = User::whereIn('id', $ids)->whereNull('rejected_at')->get()
            ->filter(fn (User $u) => $offer->regionOpenTo($u) && $offer->isVisibleTo($u))->values();
        $this->badges($managers);
        $managers->each(fn (User $u) => $u->notify(new UrgentOfferNotice($offer, $u)));
        $this->buyers([$offer->id => $managers->pluck('id')->all()], collect([$offer->id => $offer]));

        return $managers->count();
    }

    /** Часы: у открытых — наступившие волны и вышедший слот, по человеку одним уведомлением. */
    public function due(): int
    {
        // Отметка и выборка одним запросом: публикация «сейчас» в другом процессе не напишет второй раз.
        $rows = collect(DB::select(
            'update offer_viewers v set notified_at = ? where v.notified_at is null and v.opens_at <= ?
                and exists (select 1 from offers o where o.id = v.offer_id and o.is_demo = false and (o.state = ? or (o.state = ?
                    and o.deal_published_at is not null and v.opens_at >= o.deal_published_at
                    and (o.deal_show_until is null or o.deal_show_until > ?)))) returning v.offer_id, v.user_id, v.opens_at',
            [now(), now(), OfferState::Open->value, OfferState::Sold->value, now()],
        ));
        if ($rows->isEmpty()) {
            return 0;
        }
        $offers = Offer::whereIn('id', $rows->pluck('offer_id')->unique())->get()->keyBy('id');
        $users = User::whereIn('id', $rows->pluck('user_id')->unique())->get()->keyBy('id');
        $this->badges($users);
        $fresh = [];
        foreach ($rows->groupBy('offer_id') as $offerId => $viewers) {
            $offer = $offers->get($offerId);
            if (! $offer) {
                continue;
            }
            $ids = $viewers->pluck('user_id')->all();
            self::logWave($offer, $viewers);
            if ($offer->state === OfferState::Sold) {
                $this->dealOpened($offer, $users->only($ids)->values());

                continue;
            }
            if ($offer->isUrgent()) {
                $users->only($ids)->filter(fn (User $u) => $offer->regionOpenTo($u))->each(fn (User $u) => $u->notify(new UrgentOfferNotice($offer, $u)));
                $this->publish->card($offer->number, Topics::CATALOG);

                continue;
            }
            $this->announcePurchase($offer);
            $liked = array_intersect($ids, self::galleryInterest($offer));
            Notification::send($users->only($liked)->values(), new GalleryInterestOnSaleNotice($offer));
            if (self::solo($offer->id)) {
                foreach (array_diff($ids, $liked) as $id) {
                    $fresh[$id][] = $offer;
                }
            }
            $this->publish->card($offer->number, Topics::CATALOG);
        }
        foreach ($fresh as $id => $list) {
            $users->get($id)?->notify(count($list) === 1 ? new OfferPublishedNotice($list[0]) : new SlotPublishedNotice(count($list)));
        }
        $open = $offers->filter(fn (Offer $o) => $o->state === OfferState::Open);
        $this->buyers($rows->whereIn('offer_id', $open->keys())->groupBy('offer_id')->map(fn ($v) => $v->pluck('user_id')->all())->all(), $open);

        return $rows->count();
    }

    /** Сделку опубликовали для других — тем, чья волна наступила, «Новое предложение»; карточка въезжает в каталог. */
    private function dealOpened(Offer $offer, Collection $managers): void
    {
        Notification::send($managers, new DealOpenedNotice($offer));
        $this->publish->card($offer->number, Topics::CATALOG);
    }

    /** Волна открылась — число не просмотренных на табе «Предложения» у этих людей растёт сразу (`Nav::badges`). */
    private function badges(Collection $users): void
    {
        $users->each(fn (User $u) => Nav::forget($u));
        if ($users->isNotEmpty()) {
            $this->publish->badges($users->map(fn (User $u) => Topics::user($u))->values()->all());
        }
    }

    /**
     * Покупатели менеджеров, чья волна наступила: срочное — всем, ждал машину из галереи — своё; общего «Новые
     * предложения» нет (13.10.2026). «Выбранный», что ждал, машину не видит — менеджеру «ждал, откройте».
     *
     * @param  array<int, list<int>>  $opened  offer_id → кому открылось (менеджеры)
     * @param  Collection<int, Offer>  $offers
     */
    private function buyers(array $opened, Collection $offers): void
    {
        $managers = array_values(array_unique(array_merge(...array_values($opened))));
        if (! $managers) {
            return;
        }
        $buyers = User::withRole(Role::Buyer)->whereIn('manager_id', $managers)->whereNull('rejected_at')->withBuyerAccess()->get()->groupBy('manager_id');
        if ($buyers->isEmpty()) {
            return;
        }
        foreach ($opened as $offerId => $ids) {
            $offer = $offers->get($offerId);
            if (! $offer) {
                continue;
            }
            $liked = self::galleryInterest($offer);
            foreach ($ids as $managerId) {
                foreach ($buyers->get($managerId, collect()) as $buyer) {
                    // Срочное — каждому покупателю менеджера, и «выбранному» тоже (видно им всем).
                    if ($offer->isUrgent()) {
                        if ($offer->regionOpenTo($buyer)) {
                            $buyer->notify(new UrgentOfferNotice($offer, $buyer));
                        }

                        continue;
                    }
                    $waited = in_array($buyer->id, $liked, true);
                    if ($buyer->buyerSeesAll() && $waited) {
                        $buyer->notify(new GalleryInterestOnSaleNotice($offer, buyer: true));
                    } elseif ($waited && ! $offer->isVisibleTo($buyer)) {
                        User::find($managerId)?->notify(new BuyerWaitedNotice($buyer, $offer));
                    }
                }
            }
        }
    }

    /** ТС из закупки вышла в продажу — только отметка; уведомления «вы называли цену» нет (владелец 13.10.2026). */
    private function announcePurchase(Offer $offer): void
    {
        PurchaseCar::where('car_id', $offer->car_id)->whereNull('announced_at')->update(['announced_at' => now()]);
    }

    /**
     * Открылась не первая волна — строкой истории «Открыто: остальные менеджеры — через 5 дней после выхода (31 человек)»
     * (07.11.2026, владелец: в истории было «Срок приёма истёк», а не какая волна наступила). Первая волна — сама публикация.
     */
    private static function logWave(Offer $offer, $viewers): void
    {
        $deal = $offer->state === OfferState::Sold;
        $base = $deal ? $offer->deal_published_at : $offer->published_at;
        if (! $base) {
            return;
        }
        foreach ($viewers->groupBy(fn ($v) => (int) round(($base->diffInSeconds(Carbon::parse($v->opens_at), false)) / 60)) as $delay => $wave) {
            if ($delay < 1) {
                continue;
            }
            $offer->log(OfferEventType::Wave, null, array_filter([
                'who' => AudienceRules::waveNames($deal ? AudienceRules::forDeal($offer) : AudienceRules::of($offer), $delay) ?: null,
                'after' => AudienceRules::when($delay),
                'count' => $wave->count(),
            ]));
        }
    }

    /** «Открыты только Вам»: в волнах показа предложения ровно один человек (`Offer::scopeOnlyFor`). */
    private static function solo(int $offerId): bool
    {
        return OfferViewer::where('offer_id', $offerId)->count() === 1;
    }

    /** @return list<int> кто проявлял интерес к машине, пока она была в галерее */
    private static function galleryInterest(Offer $offer): array
    {
        return $offer->gallery_from ? Interest::where('offer_id', $offer->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all() : [];
    }
}
