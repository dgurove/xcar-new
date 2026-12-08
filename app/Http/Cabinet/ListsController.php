<?php

namespace App\Http\Cabinet;

use App\Http\Site\OfferController;
use App\Offers\BidState;
use App\Offers\CatalogQuery;
use App\Offers\Interest;
use App\Offers\Offer;
use App\Offers\OfferNumber;
use App\Support\Detail;
use App\Support\ListPrefs;
use App\Support\ListView;
use App\Support\Sort;
use Illuminate\Http\Request;

class ListsController
{
    public const FAVORITE_SORTS = ['added' => ['Дата добавления', 'desc'], 'price' => ['Цена', 'asc'], 'published' => ['Дата публикации', 'desc'], 'closing' => ['Закрытие приёма', 'asc']];

    public function favorites(Request $request)
    {
        // Ушедшее в архив менеджера (`Offer::isArchivedFor`) окно тоже открывает — архивным видом (`OfferController::detail`).
        $detail = Detail::of($request, fn (string $key) => ($offer = OfferNumber::find($key)) && ($offer->isVisibleTo($request->user()) || $offer->isArchivedFor($request->user())) ? app(OfferController::class)->detail($request, $offer) : null);
        if ($detail->framed()) {
            return $detail->response();
        }
        ListPrefs::sync($request, 'favorites');
        $sort = Sort::from($request->query('sort'), self::FAVORITE_SORTS, '-added');
        $dir = $sort->dir();
        // Избранное — то, что человеку сейчас видно (`Offer::visibleTo`, у всех ролей): закрытое менеджером покупателю, снятое
        // с продажи — менеджеру. Карточке — то же, что в каталоге (`CatalogQuery::cards`): только фото, своя закладка, «новое»,
        // «Ваша цена» и интерес одним запросом, а не по запросу на карточку.
        $user = $request->user();
        // Своё живое подтверждение держит машину и здесь, как страницу (`isVisibleTo`): приняли другого — у ждущего
        // резервом она не пропадает (15.10.2026).
        // Ушло с витрины — ещё `Offer::ARCHIVE_DAYS` дней архивным (06.12.2026, владелец: менеджер должен успеть написать «верните
        // в продажу»), тем же правилом, что архив (`archivedFor`, только менеджеру, как `isArchivedFor`). Признак — столбцом
        // `in_archive` (подзапрос без связи со строкой, Postgres считает его раз на выборку), а не запросом на строку; как и
        // страница ТС (`OfferController::show`), архивное выше видимости.
        $archived = Offer::query()->when($user->isManager(), fn ($q) => $q->archivedFor($user), fn ($q) => $q->whereRaw('false'))->select('offers.id');
        $offers = CatalogQuery::cards($user)->whereHas('favorites', fn ($f) => $f->where('user_id', $user->id))
            ->where(fn ($v) => $v->visibleTo($user)
                ->orWhereHas('bids', fn ($b) => $b->ofManagers()->where('user_id', $user->id)->where('state', BidState::Active))
                ->orWhereIn('offers.id', $archived))
            ->selectRaw('offers.id in ('.$archived->toSql().') as in_archive', $archived->getBindings());
        // Добавлено — когда отметил человек, а не когда заведено предложение (было `latest()` по предложению).
        match ($sort->key) {
            'price' => $offers->orderByRaw("asking_price {$dir} nulls last"),
            'published' => $offers->orderByRaw("published_at {$dir} nulls last"),
            'closing' => $offers->orderByRaw("bids_close_at {$dir} nulls last"),
            default => $offers->orderByRaw('(select max(f.created_at) from favorites f where f.offer_id = offers.id and f.user_id = ?) '.$dir, [$user->id]),
        };
        $offers->orderByDesc('offers.id');

        return view('cabinet.favorites', ['offers' => ListView::paginate($request, $offers), 'detail' => $detail, 'sort' => $sort]);
    }

    public function interests(Request $request)
    {
        $user = $request->user();
        $sort = Sort::from($request->query('sort'), ['fresh' => ['Дата', 'desc']], '-fresh');
        $interests = Interest::with(['offer', 'offer.media'])->where('user_id', $user->id)->orderBy('created_at', $sort->dir())->orderBy('id', $sort->dir())->paginate(30);
        // Что из отмеченного всё ещё открыто человеку: проданное и закрытое остаётся в списке с пометкой, но без перехода.
        $live = Offer::whereIn('id', $interests->pluck('offer_id'))->visibleTo($user)->pluck('id')->all();

        return view('cabinet.interests', ['interests' => $interests, 'live' => $live, 'manager' => $user->isBuyer() ? $user->manager : null, 'sort' => $sort]);
    }
}
