<?php

namespace App\Http\Site;

use App\Offers\Bid;
use App\Offers\BidState;
use App\Purchases\Actions\PlaceOffer;
use App\Purchases\Actions\WithdrawOffer;
use App\Purchases\Car;
use App\Purchases\Group;
use App\Purchases\Purchase;
use App\Purchases\PurchaseIntro;
use App\Purchases\Restriction;
use App\Support\Detail;
use App\Support\ListPrefs;
use App\Support\ListView;
use App\Support\Money;
use App\Support\Sort;
use App\Support\Table\ColRole;
use App\Support\Table\Column;
use App\Support\Table\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** Закупка — ведомость: человек проходит машины подряд и по каждой называет цену. Цен поставщика тут нет. */
class PurchaseController
{
    public const PRESETS = ['all' => 'Все', 'mine' => 'С моей ценой', 'none' => 'Без моей цены', 'photos' => 'С фото'];

    // ДЛ на xcar нет (владелец 10.10.2026): номер машины — `ref`, он же по порядку файла.
    public const SORTS = ['number' => ['Номер', 'asc'], 'fresh' => ['Дата', 'desc'], 'brand' => ['Марка', 'asc']];

    /** Вкладка «Закупка» (10.12.2026): открыта одна закупка — сразу в неё, все её типы с пилюлями; несколько — списком. */
    public function index(Request $request)
    {
        $cards = Purchase::showcase($request->user());
        $purchases = collect($cards)->map->purchase->unique('id');
        if ($purchases->count() === 1) {
            return redirect('/purchases/'.$purchases->first()->number.($request->query() ? '?'.http_build_query($request->query()) : ''));
        }

        return view('site.purchases.index', ['cards' => $cards]);
    }

    public function show(Request $request, Purchase $purchase)
    {
        abort_unless($purchase->state->isPublic(), 404);
        $detail = Detail::of($request, fn (string $key) => ($car = $purchase->cars()->where('ref', $key)->first()) ? $this->detail($request, $purchase, $car) : null);
        if ($detail->framed()) {
            return $detail->response();
        }
        // Зашёл в закупку — вводная ему больше не нужна (`x-purchase.intro`).
        PurchaseIntro::seen($request->user(), $purchase);
        ListPrefs::sync($request, 'purchase-cars');
        $filters = $request->only(['preset', 'q', 'kind', 'sort', 'group']);
        $group = $this->group($filters);
        // Категории считаются без фильтра по категории: пилюли должны остаться, когда одна выбрана.
        $kinds = Car::kindsIn($this->visible($purchase, $request, $group));
        abort_if($group && ! $kinds, 404);
        $cars = ListView::paginate($request, $this->cars($purchase, $request, $filters));
        $total = $this->visible($purchase, $request, $group)->count();
        $done = $this->visible($purchase, $request, $group)->whereHas('bids', fn ($o) => $o->where('user_id', $request->user()->id)->whereIn('state', [BidState::Active, BidState::Accepted]))->count();

        return view('site.purchases.show', [
            'purchase' => $purchase, 'cars' => $cars, 'filters' => $filters, 'total' => $total, 'done' => $done, 'kinds' => $kinds, 'group' => $group, 'detail' => $detail,
            'sort' => Sort::from($filters['sort'] ?? null, self::SORTS, 'number'),
        ]);
    }

    /** Карточка строки таблицы: фото, факты, своя или лучшая цена. */
    public function detail(Request $request, Purchase $purchase, Car $car)
    {
        abort_unless($purchase->state->isPublic() && $car->purchase_id === $purchase->id && $purchase->showsOnSite($car), 404);
        abort_if(in_array($car->kind->value, Restriction::hiddenFor($request->user()), true), 404);
        $car->load(['settlement', 'media', 'bids.user']);

        return view('site.purchases.detail', ['purchase' => $purchase, 'car' => $car, 'query' => http_build_query(array_filter($request->only(['preset', 'q', 'kind', 'sort', 'group', ListView::PARAM])))]);
    }

    public function car(Request $request, Purchase $purchase, Car $car)
    {
        // ТС ушла в предложение: старая ссылка (из уведомления, из закладки) ведёт туда, если оно человеку открыто.
        if ($car->purchase_id === $purchase->id && $car->offer?->isVisibleTo($request->user())) {
            return redirect('/offers/'.$car->offer->number);
        }
        abort_unless($purchase->state->isPublic() && $car->purchase_id === $purchase->id && $purchase->showsOnSite($car), 404);
        abort_if(in_array($car->kind->value, Restriction::hiddenFor($request->user()), true), 404);
        $car->load(['settlement', 'media', 'bids']);
        $filters = $request->only(['preset', 'q', 'kind', 'sort', 'group']);
        $group = $this->group($filters) ?? Group::of($car->kind);
        // Соседи по тому же отбору; сама машина из отбора не выпадает.
        $ids = $this->cars($purchase, $request, $filters)->pluck('id')->all();
        if (! in_array($car->id, $ids, true)) {
            $ids[] = $car->id;
        }
        $pos = array_search($car->id, $ids, true);
        $prev = $pos > 0 ? Car::find($ids[$pos - 1]) : null;
        $next = $pos < count($ids) - 1 ? Car::find($ids[$pos + 1]) : null;

        return view('site.purchases.car', ['purchase' => $purchase, 'car' => $car, 'mine' => $car->offerOf($request->user()), 'prev' => $prev, 'next' => $next, 'filters' => $filters, 'group' => $group, 'photos' => $car->visiblePhotos()]);
    }

    public function offer(Request $request, Purchase $purchase, Car $car, PlaceOffer $place)
    {
        abort_unless($car->purchase_id === $purchase->id, 404);
        $data = $request->validate(['amount' => ['required', 'string'], 'comment' => ['nullable', 'string', 'max:500']]);
        $place($car, $request->user(), (int) Money::rubles($data['amount']), $data['comment'] ?? null);
        $back = "/purchases/{$purchase->number}/{$car->ref}".($request->query() ? '?'.http_build_query($request->query()) : '');

        return redirect($back)->with('toast', 'Цена записана');
    }

    /** Вводную закрыли любой кнопкой: больше её этой закупке не показывать. Ответ пустой — его шлёт окно, а не форма. */
    public function intro(Request $request, Purchase $purchase)
    {
        PurchaseIntro::seen($request->user(), $purchase);

        return response()->noContent();
    }

    public function withdraw(Request $request, string $offer, WithdrawOffer $withdraw)
    {
        $withdraw(Bid::price($offer), $request->user());

        return back()->with('toast', 'Цена отозвана');
    }

    private function group(array $filters): ?Group
    {
        return ! empty($filters['group']) ? Group::tryFrom($filters['group']) : null;
    }

    private function visible(Purchase $purchase, Request $request, ?Group $group = null): Builder
    {
        return $purchase->carsOnSite()->getQuery()->notOfKind(Restriction::hiddenFor($request->user()))
            ->when($group, fn ($q) => $q->ofKind($group->kindValues()));
    }

    private function cars(Purchase $purchase, Request $request, array $filters): Builder
    {
        $user = $request->user();
        // Менеджеру — только его цена; сотруднику карточка показывает лучшую цену с именем (bestOffer), ему — все.
        $offers = fn ($o) => $user->isAdmin() ? $o->with('user') : $o->where('user_id', $user->id);
        $q = $this->visible($purchase, $request, $this->group($filters))->with(['settlement', 'media', 'offer', 'bids' => $offers]);
        // Лупа — по всей закупке, мимо пилюли и типа.
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search === '') {
            match ($filters['preset'] ?? 'all') {
                'mine' => $q->whereHas('bids', fn ($o) => $o->where('user_id', $user->id)->whereIn('state', [BidState::Active, BidState::Accepted])),
                'none' => $q->whereDoesntHave('bids', fn ($o) => $o->where('user_id', $user->id)->whereIn('state', [BidState::Active, BidState::Accepted])),
                'photos' => $q->whereHas('media', fn ($m) => $m->where('collection_name', 'photos')),
                default => null,
            };
        }
        if (! empty($filters['kind']) && $search === '') {
            $q->ofKind((string) $filters['kind']);
        }
        if ($search !== '') {
            // Номер — тот, что на экране («№ 12»), а не ДЛ: по ДЛ на xcar не ищут (`Car::search` без `crm`).
            $q->search($filters['q']);
        }
        $sort = Sort::from($filters['sort'] ?? null, self::SORTS, 'number');
        $dir = $sort->dir();
        match ($sort->key) {
            'fresh' => $q->orderBy('id', $dir),
            'brand' => $q->orderBy('brand_raw', $dir)->orderBy('model_raw', $dir),
            default => $q->orderBy('ref', $dir),
        };

        return $q;
    }

    /** Таблица машин закупки на сайте — одно описание на шапку и строки `x-purchase.site-table-row`; тип — когда их несколько. */
    public static function table(bool $kinds): Table
    {
        return Table::of(
            new Column('title', 'Марка, модель', grow: true, sort: 'brand'),
            new Column('number', '№', from: 'sm', sort: 'number', cell: 'nums', role: ColRole::Code, rem: 6),
            $kinds ? new Column('kind', 'Тип', from: 'sm', role: ColRole::State, rem: 6) : null,
            new Column('city', 'Город', from: 'sm', aside: true, rem: 8, clip: true, role: ColRole::Place),
            new Column('price', 'Цена', num: true, cell: 'nums', rem: 6.5),
        );
    }
}
