<?php

namespace App\Http\Tasks;

use App\Live\Rows;
use App\Offers\CarWindow;
use App\Offers\OfferNumber;
use App\Support\Detail;
use App\Support\Surface;
use App\Tasks\Kind;
use App\Tasks\Owners;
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
        $detail = Detail::of($request, fn (string $key) => CarWindow::of($request, OfferNumber::find($key)));
        if ($crm && $detail->framed()) {
            return $detail->response();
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
        if ($keys = Rows::keys()) {
            $q->whereHas('offer', fn ($o) => $o->whereIn('number', $keys));
        }
        $tasks = $q->with(['users' => fn ($u) => $u->select('users.id', 'users.name')->with(User::withAvatar()), 'offer.vendor', 'offer.car'])
            ->limit(800)->get();
        $covers = self::covers($tasks);
        $open = (string) $request->query('open');

        return view('tasks.index', [
            'view' => $view,
            'views' => $views,
            'counts' => $this->counts($user),
            'stacks' => $view === 'mine' || $who ? self::stacks($tasks) : self::managers($tasks),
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
        $loud = fn (Builder $q) => $q->where('quiet', false)->count();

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
     * Стопки по делу (вариант А макетов 14.12.2026): вид задачи — стопка с числом, раскрывается машинами. Разделы:
     * по машинам (без заголовка), «Во вкладках» (пачки), «Без срока» (тихие). @param Collection<int, Task> $tasks
     *
     * @return array<string, list<array{key: string, kind: Kind, user: ?User, tasks: Collection<int, Task>, count: int, urgent: bool, oldest: ?Task}>>
     */
    public static function stacks(Collection $tasks): array
    {
        $out = ['work' => [], 'batch' => [], 'quiet' => []];
        foreach ($tasks->groupBy(fn (Task $t) => $t->kind->value) as $list) {
            $list = self::ordered($list);
            $first = $list->first();
            $section = match (true) {
                $first->kind->batch() => 'batch',
                $list->every(fn (Task $t) => $t->quiet) => 'quiet',
                default => 'work',
            };
            // У пачки число — сколько в ней на вкладке, а не задач.
            $out[$section][] = ['count' => $first->kind->batch() ? (int) ($first->count ?? 1) : $list->count()] + self::stack($first->kind->value, $list);
        }
        foreach ($out as &$section) {
            usort($section, fn ($a, $b) => [self::tier($a['tasks']->first()), $a['tasks']->first()->due_at?->getTimestamp() ?? PHP_INT_MAX]
                <=> [self::tier($b['tasks']->first()), $b['tasks']->first()->due_at?->getTimestamp() ?? PHP_INT_MAX]);
        }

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
            $out[] = ['count' => $row['tasks']->where('quiet', false)->count()] + self::stack('u'.$id, self::ordered($row['tasks']), $row['user']);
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

    /**
     * Первое фото машины каждой задачи — одним запросом (фото лежат у ТС, `Cars\Car` `photos`), миниатюрой 400×300 (`HasPhotos`).
     * @param Collection<int, Task> $tasks @return array<int, string> машина → адрес
     */
    public static function covers(Collection $tasks): array
    {
        $cars = $tasks->map(fn (Task $t) => $t->offer?->car_id)->filter()->unique()->values();
        if ($cars->isEmpty()) {
            return [];
        }
        $media = \Spatie\MediaLibrary\MediaCollections\Models\Media::query()
            ->fromRaw('(select distinct on (model_id) * from media where model_type = ? and collection_name = ? and model_id in ('.$cars->implode(',').') order by model_id, order_column, id) as media', [(new \App\Cars\Car)->getMorphClass(), 'photos'])
            ->get()->keyBy('model_id');
        $out = [];
        foreach ($tasks as $t) {
            if (($car = $t->offer?->car_id) && ($m = $media->get($car))) {
                $out[$t->offer_id] = \App\Media\MediaUrl::for($m, 'thumb');
            }
        }

        return $out;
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
     * `?task=` (пуш, лента): задача с машиной — список с её окном; пачка — её вкладка; поручение без машины — список с его шторкой.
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
        if (($task->action['batch'] ?? false) && Surface::current() === Surface::Crm && $task->done_at === null) {
            return redirect($task->action['href']);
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
        // Словами и одной единицей (14.12.2026, владелец: «зачем писать 8д, когда есть куча места и можно писать 8 дней»):
        // «40 минут», «5 часов», «8 дней»; часы при днях не нужны — чем давнее, тем грубее.
        $words = fn (int $n, array $forms) => $n."\u{00A0}".\App\Support\Plural::of($n, $forms);
        $span = fn (int $s) => match (true) {
            $s < 3600 => $words(max(1, intdiv($s, 60)), ['минута', 'минуты', 'минут']),
            $s < 86400 => $words(intdiv($s, 3600), ['час', 'часа', 'часов']),
            default => $words(intdiv($s, 86400), ['день', 'дня', 'дней']),
        };
        if ($t->quiet || ! $t->due_at) {
            return [$t->since ? $span((int) $t->since->diffInSeconds(now(), true)) : '', ''];
        }
        if ($t->due_at->isPast()) {
            $s = (int) $t->due_at->diffInSeconds(now(), true);

            return [$span($s), $s > self::STALE ? 'text-danger' : 'text-ink'];
        }
        $at = $t->due_at->copy()->setTimezone('Europe/Moscow');
        $now = now('Europe/Moscow');

        return match (true) {
            $at->isSameDay($now) => ['до '.$at->format('H:i'), 'text-ink'],
            $at->isSameDay($now->copy()->addDay()) => ['завтра '.$at->format('H:i'), ''],
            default => [$at->format('d.m'), ''],
        };
    }

    /** Что сделать по машине, когда стопка уже назвала дело: коротко, без повтора её глагола («Прочитать», «Показать менеджеру»). */
    public static function short(Task $t): string
    {
        $map = ['Прочитать ответ поставщика' => 'Прочитать', 'Показать менеджеру ответ поставщика' => 'Показать менеджеру', 'Ответить поставщику' => 'Ответить',
            'Поставщик отказал: решить по сделке' => 'Поставщик отказал', 'Поставщик прислал счёт: показать менеджеру' => 'Прислал счёт',
            'Отправить поставщику акт вывоза' => 'Акт вывоза', 'Сообщить поставщику дату вывоза' => 'Дата вывоза'];
        $title = $map[$t->title] ?? $t->title;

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
