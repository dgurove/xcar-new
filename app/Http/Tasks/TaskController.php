<?php

namespace App\Http\Tasks;

use App\Live\Rows;
use App\Offers\CarWindow;
use App\Offers\OfferNumber;
use App\Offers\ReadLetters;
use App\Support\Detail;
use App\Support\Surface;
use App\Tasks\Kind;
use App\Tasks\Owners;
use App\Tasks\Sources\Batches;
use App\Tasks\Task;
use App\Users\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Задачи (13.12.2026, владелец: «задачи как в настоящей CRM, у каждого свои») — главная CRM (`/`, логотип, вход, иконка) и первая
 * вкладка XCAR Tasks. Пилюли: «Мои», «Менеджеры» (их дела, просроченные первыми), «Поручил», «Все» (по людям). Группы по сроку:
 * «Просрочено», «Сегодня», «Завтра», «Позже», «Без срока» (свёрнута). Строка — окно машины тем же механизмом, что во вкладках
 * (`Detail`, `CarWindow`), в XCAR Tasks — шторкой страницы CRM. Менеджеру в XCAR Tasks — его дела, строка открывает его сделку.
 */
final class TaskController
{
    /**
     * Пилюли (14.12.2026, владелец выбрал вариант А макетов: «Команду» и «Поручил» с «+» — убрать): свои задачи стопками по делу,
     * задачи сотрудников стопками по людям — только админам (тот же день, владелец: «мне, как и другим админам, полезно смотреть, как
     * там дела с задачами у разных сотрудников»), дела менеджеров. Какие пилюли человеку — `views`.
     */
    public const VIEWS = ['mine' => 'Мои', 'staff' => 'Сотрудники', 'managers' => 'Менеджеры'];

    /**
     * Пилюли человека: «Мои» — если свои задачи есть (пустые «Мои» у админа — владелец: «мне неудобно»), «Сотрудники» — админу.
     * Первая — вид по умолчанию. @return array<string, string>
     */
    public static function views(User $user): array
    {
        return array_filter(self::VIEWS, fn ($label, $key) => match ($key) {
            'mine' => Task::open()->staff()->of($user)->exists() || ! $user->isAdmin(),
            'staff' => $user->isAdmin(),
            default => true,
        }, ARRAY_FILTER_USE_BOTH);
    }

    /** Группы по сроку — XCAR Tasks менеджера. */
    public const GROUPS = ['late' => 'Просрочено', 'today' => 'Сегодня', 'tomorrow' => 'Завтра', 'later' => 'Позже', 'quiet' => 'Без срока', 'done' => 'Выполнено'];

    /** Просрочка дольше — залежалось: красным (свежая — тёмным, её и делают сейчас). */
    private const STALE = 3 * 86400;

    public function index(Request $request)
    {
        // Старые ссылки на список предложений (`/?preset=…&peek=…` в Telegram, пушах, закладках) — на тот же адрес под `/offers`.
        if (Surface::current() === Surface::Crm && $request->has('preset')) {
            return redirect('/offers?'.$request->getQueryString());
        }
        // Прежние пуши XCAR Tasks (`?notice=`) — лента с открытым уведомлением.
        if (Surface::current() === Surface::Tasks && $request->has('notice')) {
            return redirect('/account/notifications?'.http_build_query($request->only('notice')));
        }
        $user = $request->user();
        if (! $user->canEditDeals()) {
            abort_unless(Surface::current() === Surface::Tasks && $user->hasDeals(), 404);

            return $this->manager($request, $user);
        }
        if ($task = $this->requested($request, $user)) {
            return $task;
        }
        $crm = Surface::current() === Surface::Crm;
        $detail = Detail::of($request, fn (string $key) => self::window($request, $key), keys: '/^[sb]?\d+$/');
        if ($crm && $detail->framed()) {
            return $detail->response();
        }
        // Машины пачки — кусок по раскрытию стопки (`task_stacks_controller`, тело пачки грузится, когда её открыли).
        if (($kind = Kind::tryFrom((string) $request->query('batch'))) && $kind->batch() && $request->header('Turbo-Frame') === 'batch-'.$kind->value) {
            // Только своя пачка (или сотрудника, которого смотрит админ): вкладки пачек бывают только админу («Без подтверждений»).
            $whose = $user->isAdmin() && ctype_digit((string) $request->query('who')) ? (int) $request->query('who') : $user->id;
            abort_unless(Task::open()->staff()->of($whose)->where('kind', $kind->value)->exists(), 404);
            $rows = self::batchRows($kind, null, self::batchLimit($request));

            return view('tasks.batch', ['kind' => $kind, 'rows' => $rows, 'covers' => self::coversOf($rows->pluck('offer')->filter()),
                'total' => Batches::count($kind), 'crm' => $crm]);
        }
        // Лента «Прочитать письма» — кусок по раскрытию стопки (27.12.2026, `Offers\ReadLetters`).
        // Чья лента — в имени фрейма: он постоянный (`data-turbo-permanent`), и общий переезжал бы от одного сотрудника к другому.
        if (preg_match('/^read-letters-(\d+)$/', (string) $request->header('Turbo-Frame'), $frame)) {
            $whose = (int) $frame[1];
            abort_unless($whose === $user->id || $user->isAdmin(), 404);

            return view('tasks.letters', ['whose' => $whose, 'cards' => ReadLetters::of(Task::open()->staff()->of($whose)->where('kind', Kind::Reply->value)->get(), $user)]);
        }
        $views = self::views($user);
        $view = array_key_exists($v = (string) $request->query('view'), $views) ? $v : array_key_first($views);
        // Сотрудник в «Сотрудниках» (14.12.2026, владелец: «при выборе сотрудника не все задачи показывать, а так же проваливаться в
        // категории, сверху возврат к сотрудникам»): `?who=` — его задачи стопками по делу, как «Мои».
        $who = $view === 'staff' && ctype_digit((string) $request->query('who')) ? User::with(User::withAvatar())->find((int) $request->query('who')) : null;
        $q = match ($view) {
            'managers' => Task::open()->where('kind', Kind::Manager->value),
            'staff' => $who ? Task::open()->staff()->of($who) : Task::open()->staff(),
            default => Task::open()->staff()->of($user),
        };
        $byKind = $view === 'mine' || $who;
        // Живое обновление строк (`X-Live-Rows`): задачи этих машин и пачки — в пачке строки тех же машин, если они ещё в ней.
        if ($keys = Rows::keys()) {
            $q->where(fn ($w) => $w->whereHas('offer', fn ($o) => $o->whereIn('number', $keys))
                ->when($byKind, fn ($w) => $w->orWhereIn('tasks.kind', array_map(fn (Kind $k) => $k->value, Kind::BATCHES))));
        }
        $tasks = $q->with(['users' => fn ($u) => $u->select('users.id', 'users.name')->with(User::withAvatar()), 'offer.vendor', 'offer.car'])
            ->limit(800)->get();
        $open = (string) $request->query('open');
        // Машины открытой пачки — сразу (адрес `?open=`, живой морф), остальных — по раскрытию (`tasks/batch`); по живому обновлению —
        // только эти машины, если они ещё в ней.
        $batches = [];
        if ($byKind && ($kind = Kind::tryFrom($open)) && $kind->batch() && $tasks->contains(fn (Task $t) => $t->kind === $kind)) {
            $only = $keys ? \App\Offers\Offer::whereIn('number', $keys)->pluck('id')->map(fn ($id) => (int) $id)->all() : null;
            $batches[$kind->value] = self::batchRows($kind, $only, $only === null ? self::batchLimit($request) : null);
        }
        $covers = self::covers($tasks) + self::coversOf(collect($batches)->flatten(1)->pluck('offer')->filter());

        $stacks = $byKind ? self::stacks($tasks) : self::managers($tasks);
        if ($peek = collect($stacks)->flatten(1)->pluck('peek')->flatten()->filter()->unique()->diff(array_keys($covers))->values()->all()) {
            $covers += self::coversOf(\App\Offers\Offer::whereIn('id', $peek)->get(['id', 'car_id']));
        }

        return view('tasks.index', [
            'view' => $view,
            'views' => $views,
            'counts' => $this->counts($user),
            'stacks' => $stacks,
            'batches' => $batches,
            'who' => $who,
            'open' => $open,
            'covers' => $covers,
            'detail' => $crm ? $detail : null,
            'crm' => $crm,
            'empty' => $tasks->isEmpty(),
        ]);
    }

    /** Числа пилюль: открытые, без тихих. @return array<string, int> */
    private function counts(User $user): array
    {
        $loud = fn (Builder $q) => $q->where('quiet', false)->awake()->count();

        return array_filter([
            'mine' => $loud(Task::open()->staff()->of($user)),
            'staff' => $user->isAdmin() ? $loud(Task::open()->staff()) : 0,
            'managers' => $loud(Task::open()->where('kind', Kind::Manager->value)),
        ]);
    }

    /**
     * За что браться первым (Linear «Focus», 14.12.2026): срочное; свежая просрочка (до трёх суток); сегодня; дальше по сроку; без
     * срока; залежавшееся (просрочено дольше трёх суток) — после всего живого; тихое — в конце.
     */
    public static function tier(Task $t): int
    {
        if ($t->snoozed()) {
            return 10;
        }
        if ($t->quiet) {
            return 9;
        }
        if ($t->urgent) {
            return 0;
        }
        if (! $t->due_at) {
            return 6;
        }
        if ($t->due_at->isPast()) {
            return now()->diffInSeconds($t->due_at, true) > self::STALE ? 7 : 1;
        }

        return $t->due_at->setTimezone('Europe/Moscow')->isSameDay(now('Europe/Moscow')) ? 2 : 3;
    }

    /** Порядок задач стопки (он же — порядок ↑ ↓ окна). @param Collection<int, Task> $tasks */
    public static function ordered(Collection $tasks): Collection
    {
        return $tasks->sortBy(fn (Task $t) => [self::tier($t), $t->due_at?->getTimestamp() ?? PHP_INT_MAX, $t->id])->values();
    }

    /**
     * Стопки по делу (вариант А макетов 14.12.2026): вид задачи — стопка с числом, раскрывается машинами. Разделы: дела (без
     * заголовка) и «Без срока» (тихие). Пачка (`Kind::BATCHES`) — такая же стопка: число — сколько в ней машин, раскрывается её
     * машинами здесь же (16.12.2026, владелец: «Во вкладках» — «из задач перекидывает во вкладку, неудобно и непонятно»).
     * @param Collection<int, Task> $tasks
     *
     * @return array<string, list<array{key: string, kind: Kind, user: ?User, tasks: Collection<int, Task>, count: int, urgent: bool, oldest: ?Task}>>
     */
    public static function stacks(Collection $tasks): array
    {
        $out = ['work' => [], 'quiet' => [], 'snoozed' => []];
        // Отложенные (`SnoozeTask`, 22.12.2026) — одной стопкой в конце, ближайшие к возврату первыми.
        [$snoozed, $tasks] = $tasks->partition(fn (Task $t) => $t->snoozed());
        if ($snoozed->isNotEmpty()) {
            $list = $snoozed->sortBy(fn (Task $t) => $t->snoozed_until->getTimestamp())->values();
            $out['snoozed'][] = ['title' => 'Отложено', 'icon' => 'wait'] + self::stack('snoozed', $list);
        }
        // Письма, где только прочитать, — своей стопкой: в ней сами письма, а не строки машин (27.12.2026, `Offers\ReadLetters`).
        foreach ($tasks->groupBy(fn (Task $t) => ReadLetters::is($t) ? ReadLetters::STACK : $t->kind->value) as $key => $list) {
            $list = self::ordered($list);
            $first = $list->first();
            $section = $list->every(fn (Task $t) => $t->quiet) ? 'quiet' : 'work';
            // У пачки число — сколько в ней сейчас (тем же запросом, что её строки): задача обновится сверкой, а строку выписки
            // «Не наше» или машину с ценой видно сразу. Пустая пачка ждёт сверки, которая её закроет, — не рисуется.
            // Фото под названием — первые машины пачки, как у стопки машины её задач (число и они — одним запросом).
            [$count, $peek] = $first->kind->batch() ? Batches::head($first->kind) : [$list->count(), []];
            // В ленте — письма, их и считаем (в XCAR Tasks ленты нет, там машины).
            if ($key === ReadLetters::STACK && Surface::current() === Surface::Crm) {
                $count = ReadLetters::letters($list)->count();
            }
            if ($count > 0) {
                $out[$section][] = ['count' => $count, 'peek' => $peek] + ($key === ReadLetters::STACK ? ['title' => 'Прочитать письма', 'icon' => 'mail'] : []) + self::stack($key, $list);
            }
        }
        foreach (['work', 'quiet'] as $name) {
            $section = &$out[$name];
            usort($section, fn ($a, $b) => [self::tier($a['tasks']->first()), $a['tasks']->first()->due_at?->getTimestamp() ?? PHP_INT_MAX]
                <=> [self::tier($b['tasks']->first()), $b['tasks']->first()->due_at?->getTimestamp() ?? PHP_INT_MAX]);
        }
        unset($section);

        return array_filter($out);
    }

    /** Дела менеджеров — по людям, у кого просрочено больше — выше. @return list<array{user: User, tasks: Collection<int, Task>, late: int}> */
    public static function managers(Collection $tasks): array
    {
        // Задача на двоих («Лиза и Алина») — в стопке каждого.
        $by = [];
        foreach ($tasks as $t) {
            foreach ($t->users as $u) {
                $by[$u->id] ??= ['user' => $u, 'tasks' => collect()];
                $by[$u->id]['tasks']->push($t);
            }
        }
        $out = [];
        foreach ($by as $id => $row) {
            // Число — дела со сроком, как у пилюль: «Без срока» (тихие) у человека в конце стопки, но не в счёт.
            // Отложенные — тоже не в счёт, их число — второй строкой (`snoozed`).
            $asleep = $row['tasks']->filter(fn (Task $t) => $t->snoozed())->count();
            $out[] = ['count' => $row['tasks']->where('quiet', false)->reject(fn (Task $t) => $t->snoozed())->count(), 'snoozed' => $asleep] + self::stack('u'.$id, self::ordered($row['tasks']), $row['user']);
        }
        // Первыми — у кого больше просроченного, дальше — у кого больше дел.
        usort($out, fn ($a, $b) => [$b['late'], $b['count']] <=> [$a['late'], $a['count']]);

        return $out ? ['people' => $out] : [];
    }

    /** Стопка: ключ (вид дела или `u<id>` человека), машины по порядку, срочное, самое давнее просроченное. */
    private static function stack(string $key, Collection $list, ?User $user = null): array
    {
        $late = $list->filter(fn (Task $t) => ! $t->quiet && $t->late());

        return [
            'key' => $key,
            'kind' => $list->first()->kind,
            'user' => $user,
            'tasks' => $list,
            'count' => $list->count(),
            'late' => $late->count(),
            'urgent' => $list->contains(fn (Task $t) => $t->urgent),
            // Самое давнее просроченное — его возраст у стопки.
            'oldest' => $late->sortBy(fn (Task $t) => $t->due_at->getTimestamp())->first(),
        ];
    }

    /** Первое фото машины каждой задачи (`coversOf`). @param Collection<int, Task> $tasks @return array<int, string> машина → адрес */
    public static function covers(Collection $tasks): array
    {
        return self::coversOf($tasks->pluck('offer')->filter());
    }

    /**
     * Первое фото каждой машины — одним запросом (фото лежат у ТС, `Cars\Car` `photos`), миниатюрой 400×300 (`HasPhotos`).
     * @param Collection<int, \App\Offers\Offer> $offers @return array<int, string> машина → адрес
     */
    public static function coversOf(Collection $offers): array
    {
        $cars = $offers->pluck('car_id')->filter()->unique()->values();
        if ($cars->isEmpty()) {
            return [];
        }
        $media = \Spatie\MediaLibrary\MediaCollections\Models\Media::query()
            ->fromRaw('(select distinct on (model_id) * from media where model_type = ? and collection_name = ? and model_id in ('.$cars->implode(',').') order by model_id, order_column, id) as media', [(new \App\Cars\Car)->getMorphClass(), 'photos'])
            ->get()->keyBy('model_id');
        $out = [];
        foreach ($offers as $offer) {
            if ($offer->car_id && ($m = $media->get($offer->car_id))) {
                $out[$offer->id] = \App\Media\MediaUrl::for($m, 'thumb');
            }
        }

        return $out;
    }

    /** Сколько машин пачки рисовать сразу: длинную (вся «Без подтверждений») — сотнями по «Ещё». */
    public const BATCH_PAGE = 100;

    private static function batchLimit(Request $request): int
    {
        return max(self::BATCH_PAGE, min(2000, (int) $request->query('more', self::BATCH_PAGE)));
    }

    /**
     * Строки пачки: машина (`offer`) или строка выписки (`tx`) и с какого времени она в пачке. only — только эти машины (живое
     * обновление). @param ?list<int> $only @return Collection<int, array{offer: ?\App\Offers\Offer, tx: ?\App\Billing\Bank\Transaction, since: ?Carbon}>
     */
    public static function batchRows(Kind $kind, ?array $only = null, ?int $limit = null): Collection
    {
        $members = Batches::members($kind, $only, $limit);
        $since = fn ($m) => $m->since ? Carbon::parse($m->since) : null;
        if ($kind === Kind::BatchStatement) {
            $txs = \App\Billing\Bank\Transaction::whereIn('id', $members->pluck('id'))->get()->keyBy('id');

            return $members->map(fn ($m) => ['offer' => null, 'tx' => $txs->get($m->id), 'since' => $since($m)])->filter(fn ($r) => $r['tx'])->values();
        }
        $offers = \App\Offers\Offer::with(['vendor', 'car'])->whereIn('id', $members->pluck('offer_id'))->get()->keyBy('id');

        return $members->map(fn ($m) => ['offer' => $offers->get($m->offer_id), 'tx' => null, 'since' => $since($m)])->filter(fn ($r) => $r['offer'])->values();
    }

    /**
     * Окно строки рядом: машина — по номеру, счёт без машины — `s<id>` (`MoneyController::card`, как в «Оплатах»), строка выписки —
     * `b<id>` (`BankController::detail`). 16.12.2026: строка «Оплатить вывоз» была не нажимаемой, пачка уводила в выписку.
     */
    private static function window(Request $request, string $key)
    {
        return match ($key[0]) {
            's' => ($invoice = \App\Http\Admin\MoneyController::dealOnly(\App\Billing\Invoice::query())->find((int) substr($key, 1)))
                ? app(\App\Http\Admin\MoneyController::class)->card($request, $invoice) : null,
            'b' => ($tx = \App\Billing\Bank\Transaction::find((int) substr($key, 1))) ? app(\App\Http\Admin\BankController::class)->detail($tx) : null,
            default => CarWindow::of($request, OfferNumber::find($key)),
        };
    }

    /** Группы по сроку (XCAR Tasks менеджера). @param Collection<int, Task> $tasks @return array<string, Collection<int, Task>> */
    public static function group(Collection $tasks): array
    {
        $today = now()->setTimezone('Europe/Moscow')->endOfDay();
        $tomorrow = $today->copy()->addDay();
        $out = [];
        foreach ($tasks as $task) {
            $key = match (true) {
                $task->done_at !== null => 'done',
                $task->quiet || ! $task->due_at => 'quiet',
                $task->due_at->isPast() => 'late',
                $task->due_at->lte($today) => 'today',
                $task->due_at->lte($tomorrow) => 'tomorrow',
                default => 'later',
            };
            $out[$key][] = $task;
        }

        return array_map(fn ($list) => collect($list), array_filter(array_replace(array_fill_keys(array_keys(self::GROUPS), null), $out)));
    }

    /**
     * `?task=` (пуш, лента): задача с машиной — список с её окном; пачка — список с ней раскрытой; счёт без машины — список с его
     * окном (`window`).
     */
    private function requested(Request $request, User $user)
    {
        if (! ctype_digit((string) $request->query('task'))) {
            return null;
        }
        $task = Task::with('offer:id,number')->find((int) $request->query('task'));
        if (! $task) {
            return redirect('/');
        }
        $mine = $task->users()->whereKey($user->id)->exists();
        $query = match (true) {
            $task->kind === Kind::Manager => ['view' => 'managers', 'open' => 'u'.$task->users()->value('users.id')],
            // Чужая задача сотрудника у админа — его стопка в «Сотрудниках».
            ! $mine && $user->isAdmin() => ['view' => 'staff', 'who' => $task->users()->value('users.id'), 'open' => $task->kind->value],
            default => ['open' => $task->kind->value],
        };
        if ($task->offer) {
            if (Surface::current() === Surface::Tasks) {
                return redirect('/?'.http_build_query($query + ['car' => $task->offer->number]));
            }

            return redirect('/?'.http_build_query($query + ['peek' => $task->offer->number]));
        }
        if (($window = $task->action['window'] ?? null) && Surface::current() === Surface::Crm) {
            return redirect('/?'.http_build_query($query + ['peek' => $window]));
        }

        return redirect('/?'.http_build_query($query));
    }

    /** XCAR Tasks менеджера: его дела по сделкам; строка — его сделка на сайте шторкой. */
    private function manager(Request $request, User $user)
    {
        $tasks = Task::open()->where('kind', Kind::Manager->value)->of($user)->with(['offer.car', 'deal'])
            ->orderByRaw('tasks.due_at is null, tasks.due_at')->orderBy('tasks.id')->get();

        return view('tasks.manager', ['groups' => self::group($tasks), 'empty' => $tasks->isEmpty(), 'covers' => self::covers($tasks)]);
    }

    /**
     * Срок строкой и цвет (14.12.2026): просрочено — сколько висит («2д 6ч», «48д»), дольше трёх суток — красным, свежее — тёмным;
     * сегодня — «до 18:00», завтра — «завтра 12:00», дальше — «16.12»; без срока — сколько висит, серым. @return array{0: string, 1: string}
     */
    public static function when(Task $t): array
    {
        $span = fn (int $s) => self::span($s);
        if ($t->snoozed()) {
            return ['до '.$t->snoozed_until->copy()->setTimezone('Europe/Moscow')->format('d.m'), ''];
        }
        if ($t->quiet || ! $t->due_at) {
            return [$t->since ? $span((int) $t->since->diffInSeconds(now(), true)) : '', ''];
        }
        if ($t->due_at->isPast()) {
            $s = (int) $t->due_at->diffInSeconds(now(), true);

            // «Принять по нашей цене» красное с первой минуты (24.12.2026, владелец: «чтобы красным горела»).
            return [$span($s), $s > self::STALE || $t->kind === Kind::AcceptAgreed ? 'text-danger' : 'text-ink'];
        }
        $at = $t->due_at->copy()->setTimezone('Europe/Moscow');
        $now = now('Europe/Moscow');

        return match (true) {
            $at->isSameDay($now) => ['до '.$at->format('H:i'), 'text-ink'],
            $at->isSameDay($now->copy()->addDay()) => ['завтра '.$at->format('H:i'), ''],
            default => [$at->format('d.m'), ''],
        };
    }

    /**
     * Сколько времени словами и одной единицей (14.12.2026, владелец: «зачем писать 8д, когда есть куча места и можно писать 8 дней»):
     * «40 минут», «5 часов», «8 дней»; часы при днях не нужны — чем давнее, тем грубее. Им же — сколько машина стоит в пачке.
     */
    public static function span(int $seconds): string
    {
        $words = fn (int $n, array $forms) => $n."\u{00A0}".\App\Support\Plural::of($n, $forms);

        return match (true) {
            $seconds < 3600 => $words(max(1, intdiv($seconds, 60)), ['минута', 'минуты', 'минут']),
            $seconds < 86400 => $words(intdiv($seconds, 3600), ['час', 'часа', 'часов']),
            default => $words(intdiv($seconds, 86400), ['день', 'дня', 'дней']),
        };
    }

    /** Что сделать по машине, когда стопка уже назвала дело: коротко, без повтора её глагола («Прочитать», «Показать менеджеру»). */
    public static function short(Task $t): string
    {
        $map = ['Прочитать письмо поставщика' => 'Прочитать', 'Поставщик отказал: решить по сделке' => 'Поставщик отказал',
            'Отправить поставщику акт вывоза' => 'Акт вывоза', 'Сообщить поставщику дату вывоза' => 'Дата вывоза'];
        $title = $map[$t->title] ?? $t->title;
        // «Срок счёта поставщика вышел 18.12: оплачен ли он…» — в строке хватает срока (`Sources\SupplierPay`).
        if (preg_match('/^Срок счёта поставщика вышел (\d\d\.\d\d)/u', $title, $m)) {
            return 'Срок счёта вышел '.$m[1];
        }

        return in_array($title, [$t->kind->stack(), $t->kind->label()], true) ? '' : $title;
    }

    /** Срок коротко (плашка поручения и прежние места): «до 18:00», «16.12», просрочено — когда вышел. */
    public static function due(?Carbon $due): ?string
    {
        if (! $due) {
            return null;
        }
        $at = $due->copy()->setTimezone('Europe/Moscow');
        $now = now()->setTimezone('Europe/Moscow');
        if ($due->isPast()) {
            return $at->isSameDay($now) ? $at->format('H:i') : $at->format('d.m H:i');
        }

        return 'до '.($at->isSameDay($now) || $at->isSameDay($now->copy()->addDay()) ? $at->format('H:i') : $at->format('d.m'));
    }
}
