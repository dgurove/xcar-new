<?php

namespace App\Http\Site;

use App\Offers\CatalogQuery;
use App\Offers\CloseGroups;
use App\Offers\ManagerAsk;
use App\Offers\Markdown;
use App\Offers\Offer;
use App\Offers\OfferNumber;
use App\Offers\Showing;
use App\Support\Detail;
use App\Support\Facets\Facets;
use App\Support\ListContext;
use App\Support\ListPrefs;
use App\Support\ListView;
use App\Support\PagePart;
use App\Support\Portion;
use App\Support\Sort;
use App\Support\Table\ColRole;
use App\Support\Table\Column;
use App\Support\Table\Table;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CatalogController
{
    /** Предложения: каталог. Первый экран с числом — на лендинге `/` для гостя. */
    public function index(Request $request)
    {
        return $this->list($request, gallery: false);
    }

    /** Галерея «скоро в продаже»: без цены, принимаем интерес. */
    public function gallery(Request $request)
    {
        return $this->list($request, gallery: true);
    }

    private function list(Request $request, bool $gallery)
    {
        $detail = Detail::of($request, fn (string $key) => ($offer = OfferNumber::find($key)) && $offer->isVisibleTo($request->user()) ? app(OfferController::class)->detail($request, $offer) : null);
        if ($detail->framed()) {
            return $detail->response();
        }
        $user = $request->user();
        // Пилюли «Избранное» в каталоге нет (21.10.2026, владелец: «бесполезен, в шапке есть кнопка избранного») — прежние
        // ссылки уведомлений ведут на сам раздел.
        if (! $gallery && $request->query('view') === 'favorite') {
            return redirect('/account/favorites');
        }
        // «Не просмотренные» (21.10.2026) — первым чипом у вошедшего в каталоге; не запоминается: каждый заход снова включён.
        $since = ! $gallery && $user ? CatalogQuery::since($request, enter: true) : null;
        $facets = Facets::for($request, $gallery ? 'gallery' : 'catalog', ...[...($since ? [CatalogQuery::unreadFacet($user, $since)] : []), ...CatalogQuery::facets($user)]);
        // Страниц у каталога и галереи нет (18.11.2026, владелец: «всегда бесконечная подгружающаяся лента»): `page` и «по
        // сколько» из старых ссылок и памяти списка не читаются — до `ListPrefs::sync`: с `page` он не подставил бы чипы.
        $request->query->remove('page');
        $request->query->remove(ListView::PER);
        // «Не просмотренные» и регионы (22.10.2026) не запоминаются: каждый заход — снова по умолчанию.
        ListPrefs::sync($request, $gallery ? 'gallery' : 'catalog', keep: array_values(array_diff($facets->keys(), ['unread', 'regions'])), sort: false);
        $filters = array_filter($request->only(CatalogQuery::FILTERS), fn ($v) => is_scalar($v) && $v !== '');
        $prices = ! $gallery && ($user?->canSeePrices() ?? false);
        $sort = CatalogQuery::sort($filters, $gallery, $prices, $user);
        // Сортировка объектом — тулбару, заголовкам таблицы и первой строке окна «Фильтр» (`Facets::sorted`, 21.12.2026: до `apply`).
        $sorting = Sort::from($sort, CatalogQuery::allowedSorts($gallery, $prices, $user), CatalogQuery::defaultSort($user, $gallery));
        $facets->sorted($sorting);
        // Сужено — чем угодно, кроме сортировки и «Не просмотренных»: запомненная сортировка (ListPrefs) список не сужает,
        // а непросмотренное — сам список захода.
        $narrowed = (bool) array_diff_key($filters, ['sort' => 1, 'unread' => 1]);
        $unread = $since && $facets->on('unread');

        // Чипы кладёт Facets (ему нужна база без них — для вариантов и чисел), остальное — CatalogQuery.
        // Пачки по сроку — только лентами (`packs`): в «Плитках» (по умолчанию с 22.10.2026) порядок — сама сортировка.
        $packed = CatalogQuery::grouped($user, $gallery) && ListView::pick($request, 0, shelves: true) === ListView::SHELF;
        $query = $facets->apply(CatalogQuery::for($user, array_diff_key($filters, array_flip($facets->keys())) + ['sort' => $sort, 'packs' => $packed], $gallery));
        // «Срочно» (12.10.2026, владелец): срочные с идущим приёмом — первой лентой, ближний срок выше; из основного списка
        // уходят, как «Открыты только Вам». С тем же фильтром; в поиске и на пилюле «Срочные» — нет.
        // Порция хвоста страницы плиток (`PagePart`, запрос `endless_controller` с `X-List`): нужны только сами плитки —
        // «Срочно» и «Только вам» узнаём номерами (из списка они уходят и тут), числа, пилюли и ленты первой страницы не
        // считаем вовсе (18.11.2026: догрузка стоила 95 запросов из 103 у целой страницы).
        $tail = $request->headers->has('X-List') && (int) $request->query(Portion::PART) > 1;
        $urgent = ! $gallery && blank($filters['q'] ?? null) && blank($filters['view'] ?? null)
            ? ($tail ? (clone $query)->urgent()->reorder()->toBase()->pluck('offers.id')->map(fn ($id) => (object) ['id' => $id])
                : (clone $query)->urgent()->reorder()->orderBy('offers.bids_close_at')->get())
            : collect();
        if ($urgent->isNotEmpty()) {
            $query->whereNotIn('offers.id', $urgent->pluck('id'));
        }
        // «Открыты только Вам» (11.10.2026, владелец): открытое одному этому менеджеру — своей пачкой выше остальных (после
        // «Нужно оценить»), из основного списка уходит, чтобы не стоять дважды. С тем же фильтром и сортировкой; в поиске — нет.
        $exclusive = ! $gallery && $user?->isManager() && blank($filters['q'] ?? null)
            ? ($tail ? collect((clone $query)->onlyFor($user)->exists() ? [true] : []) : (clone $query)->onlyFor($user)->get())
            : collect();
        if ($exclusive->isNotEmpty()) {
            $query->notOnlyFor($user);
        }
        $count = $query->count();
        if (ListView::isTable(ListView::pick($request, $count, shelves: true))) {
            // Строке таблицы кадры не нужны.
            $query->without('media');
        } elseif ($tail) {
            $groups = CatalogQuery::grouped($user, $gallery);
            $view = ListView::pick($request, $count, shelves: true);
            $offers = ListView::paginate($request, $query, $count, whole: $groups && $view === ListView::SHELF, endless: true);
            Showing::remember($user, $offers->pluck('id')->all());

            return view('site.catalog-part', [
                'offers' => $offers,
                'before' => $offers instanceof PagePart ? $offers->before : null,
                'view' => $view,
                'gallery' => $gallery,
                'groups' => $groups,
                // Подписи пачек — только у строк; плиткам сеткой размеры пачек не нужны.
                'groupSizes' => $groups && $view !== ListView::GRID ? CloseGroups::sizes($query, $gallery) : [],
                'context' => ListContext::forList($gallery, array_merge($filters, ['sort' => $sort], $since ? ['unread' => $unread ? '1' : '0'] : [])),
            ]);
        }

        // Счётчики на каждый запрос списка — полминуты в кэше, слабому серверу легче.
        // Сотруднику — общие; менеджеру и покупателю выдача своя, считаем по ней и без кэша: после «Показать…» число должно сойтись сразу.
        // Везде — только то, что в продаже (`Offer::scopeOnSale`): срок вышел или идёт сделка — с сайта ушло.
        $counts = $user?->isAdmin()
            ? Cache::remember('catalog.counts', 30, fn () => [
                'offers' => Offer::onSale()->count(),
                'gallery' => Offer::inGallery()->count(),
                'recommended' => Offer::onSale()->where('recommended', true)->count(),
                'recommended_gallery' => Offer::inGallery()->where('recommended', true)->count(),
            ])
            : [
                // Без фильтров «Все» — это и есть длина списка: второй раз не считаем. Та же дверь, что у списка и таба
                // (`Offer::siteList`: со сделками, открытыми менеджеру), — иначе с фильтром число расходилось с табом.
                'offers' => ! $gallery && ! $narrowed ? $count + $exclusive->count() + $urgent->count() : Offer::siteList($user)->count(),
                'gallery' => Offer::visibleTo($user)->inGallery()->count(),
                'recommended' => ($gallery ? Offer::visibleTo($user)->inGallery() : Offer::siteList($user))->where('recommended', true)->count(),
            ];
        // «Рекомендуем» — пилюля есть, пока в разделе есть отмеченные.
        $recommended = $counts[$gallery && $user?->isAdmin() ? 'recommended_gallery' : 'recommended'] ?? 0;
        $urgentCount = $gallery ? 0 : $facets->applyTo(Offer::siteList($user))->urgent()->count();
        $markdownCount = Markdown::shownTo($user, $gallery) ? Markdown::scope($facets->applyTo(Offer::siteList($user)))->count() : 0;
        $views = CatalogQuery::allowedViews($user, $gallery, $recommended, $urgentCount, $markdownCount);
        // Числа на пилюлях — с выбранными чипами (город, тип ТС): сколько покажет нажатие. Считаем только пилюли, которые
        // человеку видны; «новое» у каждого своё (волна, показ) — не из общего кэша.
        $section = fn () => $facets->applyTo($gallery ? Offer::visibleTo($user)->inGallery() : Offer::siteList($user));
        $pills = [];
        foreach (array_intersect(['urgent', 'recommended', 'fresh', 'ending', 'markdown'], array_keys($views)) as $key) {
            $pills[$key] = match ($key) {
                'urgent' => $urgentCount,
                'recommended' => $section()->where('recommended', true)->count(),
                'fresh' => CatalogQuery::fresh($section(), $user, $gallery)->count(),
                'ending' => CatalogQuery::ending($section(), site: true)->count(),
                'markdown' => $markdownCount,
            };
        }

        // Пачки по сроку («До 17:00 сегодня») — только по сроку и тому, кто срок видит; лентами они — ленты вбок, весь
        // список одной страницей: пачку, порванную страницей, в ленте не долистать (11.10.2026). Вид по умолчанию — ленты
        // («Срочно», «Нужно оценить» и «Открыты только Вам» лентами и без пачек по сроку); «Плитками» — одна сетка со
        // страницами, без подписей пачек (15.10.2026, начальник).
        $groups = CatalogQuery::grouped($user, $gallery);
        $shelves = $groups && ListView::pick($request, $count, shelves: true) === ListView::SHELF;
        $offers = ListView::paginate($request, $query, $count, whole: $shelves, endless: true);
        // «Нужно оценить» (11.10.2026): черновики, отданные этому менеджеру на оценку, — первой пачкой на первой странице
        // каталога, на любой пилюле (30.10.2026: на «Новых» и «Горящих» их не было — менеджеры их не находили), кроме поиска.
        // Сначала неоценённые, ближний срок выше; оценённые — ждут решения админа.
        $estimates = ! $gallery && $user?->isManager() && blank($filters['q'] ?? null) && $offers->currentPage() === 1
            ? CatalogQuery::cards($user)->askedOf($user)->with(['openEstimates' => fn ($e) => $e->where('user_id', $user->id)])->get()
                ->sortBy(fn (Offer $o) => [$o->openEstimates->first()?->isGiven() ? 1 : 0, $o->openEstimates->first()?->due_at?->timestamp])->values()
            : collect();
        // «Ждут вас» (10.11.2026, владелец: менеджеры подтверждают предложения, а до сделок не доходят): дела по его сделкам —
        // первой лентой с кнопкой ответа, на первой странице каталога и не в поиске (`ManagerAsk::of`).
        $asks = ! $gallery && $user && blank($filters['q'] ?? null) && $offers->currentPage() === 1 ? ManagerAsk::of($user) : collect();
        Showing::remember($user, $offers->pluck('id')->all());
        // Всё просмотрено, а в продаже есть — пустой экран говорит это и ведёт на весь список.
        $allSeen = $unread && blank($filters['q'] ?? null) && $offers->isEmpty() && $urgent->isEmpty() && $exclusive->isEmpty()
            && $facets->applyTo(Offer::siteList($user), 'unread')->exists();
        $view = ListView::pick($request, $offers->total(), shelves: true);
        // Поиск менеджера — и по его архиву (23.11.2026, начальник: «сначала из опубликованных, потом архивные»): блоком под
        // найденным в продаже, строками, со ссылкой на весь архив по тому же запросу.
        $archive = ! $gallery && $user?->seesOfferArchive() && filled($filters['q'] ?? null)
            ? Offer::archivedFor($user)->search($filters['q'])->with(['settlement', 'saleSettlement', 'media' => fn ($m) => $m->where('collection_name', 'photos')])
            : null;

        return view('site.catalog', [
            'archived' => $archive ? (clone $archive)->latestLeft()->limit(12)->get() : collect(),
            'archivedCount' => $archive ? $archive->count() : 0,
            'detail' => $detail,
            'offers' => $offers,
            'filters' => $filters,
            'narrowed' => $narrowed,
            'sort' => $sort,
            // Сортировка объектом — тулбару и заголовкам таблицы; строкой `sort` — стрелкам страницы предложения.
            'sorting' => $sorting,
            'groups' => $groups,
            'exclusive' => $offers->currentPage() === 1 ? $exclusive : collect(),
            'urgent' => $offers->currentPage() === 1 ? $urgent : collect(),
            'shelves' => $shelves,
            'groupSizes' => $groups ? CloseGroups::sizes($query, $gallery) : [],
            'views' => $views,
            'view' => $view,
            // Стрелкам страницы предложения — и «Не просмотренные» явно: без параметра там список целиком.
            'context' => ListContext::forList($gallery, array_merge($filters, ['sort' => $sort], $since ? ['unread' => $unread ? '1' : '0'] : [])),
            'allSeen' => $allSeen,
            'facets' => $facets,
            'gallery' => $gallery,
            'prices' => $prices,
            'counts' => $pills + $counts,
            'manager' => $user?->isBuyer() ? $user->manager : null,
            'estimates' => $estimates,
            'asks' => $asks,
        ]);
    }

    /**
     * Таблица предложений на сайте (каталог, галерея, избранное) — одно описание на шапку, строки `x-offer.site-table-row` и
     * заголовки пачек. deadline — столбец «Приём» (тем, кто подтверждает ценой, и в галерее); «Прошло» — с тех пор, как
     * предложение открылось человеку (его «дата публикации»). mine — «Ваша цена» своим столбцом тому, кто подтверждает
     * ценой (29.10.2026; была второй строкой под ценой). Город — с 640 (до 1024 его не было нигде).
     */
    public static function table(bool $deadline, ?Sort $sort = null, bool $mine = false): Table
    {
        return Table::of(
            new Column('title', 'Марка, модель', grow: true),
            new Column('number', '№', from: 'sm', cell: 'nums', role: ColRole::Code, rem: 7),
            new Column('city', 'Город', from: 'sm', aside: true, rem: 8, clip: true, role: ColRole::Place),
            $mine ? new Column('mine', 'Ваша цена', from: 'sm', num: true, cell: 'nums', rem: 7) : null,
            new Column('price', 'Цена', num: true, sort: 'price', cell: 'nums', rem: 12),
            $deadline ? new Column('deadline', 'Приём', from: 'sm', sort: 'closing', role: ColRole::When, rem: 7) : null,
            new Column('since', 'Прошло', from: 'sm', aside: true, sort: 'published', role: ColRole::When, rem: 5),
        );
    }
}
