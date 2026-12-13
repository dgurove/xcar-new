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
    public const VIEWS = ['mine' => 'Мои', 'managers' => 'Менеджеры', 'given' => 'Поручил', 'all' => 'Все'];

    /** Группы по сроку — по порядку. */
    public const GROUPS = ['late' => 'Просрочено', 'today' => 'Сегодня', 'tomorrow' => 'Завтра', 'later' => 'Позже', 'quiet' => 'Без срока', 'done' => 'Выполнено'];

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
        $view = array_key_exists($v = (string) $request->query('view'), self::VIEWS) ? $v : self::home($user);
        $who = $view === 'all' && ctype_digit((string) $request->query('who')) ? (int) $request->query('who') : null;
        $q = $this->query($view, $user, $who);
        if ($keys = Rows::keys()) {
            $q->whereHas('offer', fn ($o) => $o->whereIn('number', $keys));
        }
        $tasks = $q->with(['users' => fn ($u) => $u->select('users.id', 'users.name')->with(User::withAvatar()), 'offer.vendor', 'offer.car', 'author:id,name', 'passer:id,name'])
            ->orderByRaw('tasks.due_at is null, tasks.due_at')->orderBy('tasks.since')->orderBy('tasks.id')->limit(600)->get();

        return view('tasks.index', [
            'view' => $view,
            'counts' => $this->counts($user),
            'groups' => $view === 'all' && ! $who ? null : self::group($tasks),
            'people' => $view === 'all' && ! $who ? self::people($tasks) : null,
            'who' => $who ? User::find($who) : null,
            'detail' => $crm ? $detail : null,
            'crm' => $crm,
            'staff' => User::whereIn('id', Owners::staffIds())->with(User::withAvatar())->orderBy('name')->get(),
            'empty' => $tasks->isEmpty(),
        ]);
    }

    /** У владельца без своих задач — «Все» (план 13.12.2026), у остальных — «Мои». */
    public static function home(User $user): string
    {
        return $user->isOwner() && ! Task::open()->of($user)->exists() ? 'all' : 'mine';
    }

    private function query(string $view, User $user, ?int $who): Builder
    {
        return match ($view) {
            'managers' => Task::open()->where('kind', Kind::Manager->value),
            'given' => Task::query()->where('origin', Task::MANUAL)->where('author_id', $user->id)
                ->where(fn ($w) => $w->whereNull('done_at')->orWhere('done_at', '>', now()->subDays(3))),
            'all' => Task::open()->staff()->when($who, fn ($q) => $q->of($who)),
            default => Task::open()->staff()->of($user),
        };
    }

    /** Числа пилюль: открытые, без тихих. @return array<string, int> */
    private function counts(User $user): array
    {
        $loud = fn (Builder $q) => $q->where('quiet', false)->count();

        return array_filter([
            'mine' => $loud(Task::open()->staff()->of($user)),
            'managers' => $loud(Task::open()->where('kind', Kind::Manager->value)),
            'given' => Task::open()->where('origin', Task::MANUAL)->where('author_id', $user->id)->count(),
            'all' => $loud(Task::open()->staff()),
        ]);
    }

    /** Группы по сроку. @param Collection<int, Task> $tasks @return array<string, Collection<int, Task>> */
    public static function group(Collection $tasks): array
    {
        $tz = 'Europe/Moscow';
        $today = now()->setTimezone($tz)->endOfDay();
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

    /** «Все» — по людям: человек, его задачи; кто без задач — не рисуется. @return list<array{user: User, tasks: Collection<int, Task>, late: int}> */
    private static function people(Collection $tasks): array
    {
        $by = [];
        foreach ($tasks as $task) {
            foreach ($task->users as $u) {
                $by[$u->id] ??= ['user' => $u, 'tasks' => collect(), 'late' => 0];
                $by[$u->id]['tasks']->push($task);
                $by[$u->id]['late'] += ! $task->quiet && $task->late() ? 1 : 0;
            }
        }
        usort($by, fn ($a, $b) => [$b['late'], $b['tasks']->count()] <=> [$a['late'], $a['tasks']->count()]);

        return $by;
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
        $view = $task->kind === Kind::Manager ? 'managers' : ($task->assigned($user) ? null : ($task->author_id === $user->id ? 'given' : 'all'));
        $query = array_filter(['view' => $view]);
        if ($task->offer) {
            if (Surface::current() === Surface::Tasks) {
                return redirect('/?'.http_build_query($query + ['car' => $task->offer->number]));
            }

            return redirect('/?'.http_build_query($query + ['peek' => $task->offer->number]));
        }
        if (($task->action['batch'] ?? false) && Surface::current() === Surface::Crm && $task->done_at === null) {
            return redirect($task->action['href']);
        }

        return redirect('/?'.http_build_query($query + ['open' => $task->id]));
    }

    /** XCAR Tasks менеджера: его дела по сделкам; строка — его сделка на сайте шторкой. */
    private function manager(Request $request, User $user)
    {
        $tasks = Task::open()->where('kind', Kind::Manager->value)->of($user)->with(['offer.car', 'deal'])
            ->orderByRaw('tasks.due_at is null, tasks.due_at')->orderBy('tasks.id')->get();

        return view('tasks.manager', ['groups' => self::group($tasks), 'empty' => $tasks->isEmpty()]);
    }

    /** Срок строкой: сегодня и завтра — «до 18:00», дальше — «до 16.12», просрочено — когда вышел. */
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
