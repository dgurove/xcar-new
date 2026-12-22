<?php

namespace App\Tasks;

use App\Live\Publisher;
use App\Live\Topics;
use App\Notifications\TaskNotice;
use App\Offers\Deal;
use App\Support\Surface;
use App\Tasks\Sources\Approvals;
use App\Tasks\Sources\Batches;
use App\Tasks\Sources\Deals;
use App\Tasks\Sources\Garage;
use App\Tasks\Sources\Managers;
use App\Tasks\Sources\NewPrice;
use App\Tasks\Sources\SupplierPay;
use App\Tasks\Sources\Money;
use App\Tasks\Sources\Pickups;
use App\Tasks\Sources\Unsorted;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Сверка задач с состоянием — одна дверь (13.12.2026). Зовётся в конце `TabIndex::rebuild()` (все машины и пачки) и
 * `TabIndex::patch($ids)` (тронутые машины в своём POST) под тем же замком: черновики источников против открытых системных задач по
 * ключу. Новое — открыть (исполнители — `Owners`), пропавшее — закрыть (сделал тот, кто в этом запросе поменял машину, иначе
 * система; сделку отменили, машину сняли — молча, `moot`), изменилось — обновить молча. Переданную руками раскладка не трогает.
 *
 * Пуш — только по решению владельца: срочное сразу (если оно свежее), срок вышел — один раз (`TickTasks`), передали — `PassTask`.
 * Остальное тихо: строкой и числом.
 */
final class Sync
{
    /** Свежая срочная задача — пуш; старше — открылась при первой сверке или после простоя, будить не за что. */
    private const FRESH_MINUTES = 30;

    /** Без пушей и живых обновлений (первый прогон `tasks:sync`, проверка `--dry`). */
    public static bool $silent = false;

    /**
     * Все машины и пачки (`TabIndex::rebuild`). Дела менеджеров — не чаще раза в 4 минуты (их правила — 600 запросов на сотню
     * сделок, а полная сборка идёт после каждого события); их сделки, тронутые в запросе, — сразу (`only`). managers: true — всегда.
     *
     * @return array{opened: int, closed: int, updated: int}
     */
    public static function full(?bool $managers = null): array
    {
        $managers ??= \Illuminate\Support\Facades\Cache::add('tasks:managers-synced', true, 240);

        return self::guard(fn () => \Illuminate\Support\Facades\Cache::lock('tasks:batches', 60)->block(30, fn () => self::run(null, $managers)));
    }

    /**
     * Только эти машины (`TabIndex::patch`). Пачки — после ответа (`looseLater`): машина ушла из пачки — её число сразу, а не через
     * полную сборку (16.12.2026, «Оценить 48» после цены оставалось бы 48), но не ценой кнопки. @param list<int> $offerIds
     * @return array{opened: int, closed: int, updated: int}
     */
    public static function only(array $offerIds): array
    {
        if (! $offerIds) {
            return ['opened' => 0, 'closed' => 0, 'updated' => 0];
        }
        self::looseLater();

        return self::guard(fn () => self::run(array_values(array_unique(array_map('intval', $offerIds))), true));
    }

    /**
     * Задачи без машины заново — после ответа, один раз на запрос (`defer` по имени): пачки и деньги без сделки («Оплатить вывоз»).
     * Их меняют и не машины: строка выписки «Не наше», оплаченный счёт вывоза (`AppServiceProvider`). В консоли и очереди — по
     * окончании команды или задания.
     */
    public static function looseLater(): void
    {
        if (self::$silent) {
            return;
        }
        \Illuminate\Support\defer(fn () => self::loose(), 'tasks:loose')->always();
    }

    /** Задачи без машины: их черновики против открытых; под замком — две сверки разом открыли бы одну задачу дважды. */
    public static function loose(): array
    {
        // Замок занят — идёт полная сверка или такая же: она и сверит.
        return self::guard(fn () => \Illuminate\Support\Facades\Cache::lock('tasks:batches', 30)->get(fn () => self::run(null, false, loose: true))
            ?: ['opened' => 0, 'closed' => 0, 'updated' => 0]);
    }

    /** Задачи не роняют раскладку вкладок: ошибка — в журнал, индекс собран. */
    private static function guard(\Closure $run): array
    {
        try {
            return $run();
        } catch (Throwable $e) {
            report($e);

            return ['opened' => 0, 'closed' => 0, 'updated' => 0];
        }
    }

    /** Черновики источников. @param ?list<int> $ids @return list<Draft> */
    public static function drafts(?array $ids, bool $managers = true, bool $batches = true): array
    {
        $todos = DB::table('offer_tab_index')->where('kind', 'deal')->whereNotNull('todo')
            ->when($ids !== null, fn ($q) => $q->whereIn('offer_id', $ids ?: [0]))->pluck('todo', 'offer_id')
            ->map(fn ($t) => json_decode($t, true))->all();

        // Порядок — чьё дело главнее у человека по одной машине (`dedupe`): согласование, дело сделки, вывоз, гараж, деньги.
        return [
            ...Approvals::drafts($ids),
            ...Deals::drafts($todos),
            ...Pickups::drafts($ids),
            ...Garage::drafts($ids),
            ...Money::drafts($ids),
            ...Unsorted::drafts($ids),
            ...NewPrice::drafts($ids),
            ...SupplierPay::drafts($ids),
            // Пачки — у полной сборки; у `only` — после ответа (`looseLater`).
            ...($batches && $ids === null ? Batches::drafts() : []),
            ...($managers ? Managers::drafts($ids) : []),
        ];
    }

    /** @param ?list<int> $ids @return array{opened: int, closed: int, updated: int} */
    private static function run(?array $ids, bool $managers, bool $loose = false): array
    {
        $owners = new Owners;
        $drafts = $loose ? [...Batches::drafts(), ...array_filter(Money::drafts(), fn (Draft $d) => $d->offerId === null)] : self::drafts($ids, $managers);
        $plan = self::plan($drafts, $owners);
        $open = Task::open()->where('origin', Task::SYSTEM)
            ->when($loose, fn ($q) => $q->whereNull('offer_id')->where(fn ($w) => $w->where('key', 'like', 'batch:%')->orWhere('key', 'like', 'money:%')))
            ->when(! $loose && $ids !== null, fn ($q) => $q->whereIn('offer_id', $ids ?: [0]))
            ->when(! $managers, fn ($q) => $q->where('kind', '!=', Kind::Manager->value))
            ->with('users:id')->get()->keyBy('key');
        $touched = [];
        $stats = ['opened' => 0, 'closed' => 0, 'updated' => 0];
        $fresh = [];

        foreach ($plan as $key => [$draft, $users]) {
            $task = $open->pull($key);
            // С какого момента — не знает источник (пачка из писем): с открытия задачи, иначе срок ехал бы за часами.
            $fields = self::fields($draft, $owners, $task ? ($task->since ?? $task->created_at) : now());
            if ($task) {
                // jsonb хранит ключи своим порядком — та же кнопка другим порядком не правка.
                if ($task->action == $fields['action']) {
                    unset($fields['action']);
                }
                $task->fill($fields);
                // Срок отодвинулся (новый срок шага) — просрочку снова можно сказать.
                if ($task->isDirty('due_at') && $task->due_at?->isFuture()) {
                    $task->overdue_sent_at = null;
                }
                $was = $task->users->pluck('id')->map(fn ($id) => (int) $id)->all();
                $changedUsers = $task->passed_at === null && $draft->kind !== Kind::Manager ? self::syncUsers($task, $was, $users) : false;
                if ($task->isDirty() || $changedUsers) {
                    $task->save();
                    $stats['updated']++;
                    array_push($touched, ...$was, ...$users);
                }

                continue;
            }
            $task = Task::create($fields + ['key' => $key, 'kind' => $draft->kind, 'origin' => Task::SYSTEM,
                // Срок уже вышел, когда задача только открылась (после простоя или первой сверки), — пуша о просрочке не будет.
                'overdue_sent_at' => isset($fields['due_at']) && $fields['due_at']?->isPast() ? now() : null]);
            $task->users()->sync($users);
            $stats['opened']++;
            array_push($touched, ...$users);
            if ($task->urgent && ! $task->quiet && $draft->kind !== Kind::Manager && (! $task->since || $task->since->gt(now()->subMinutes(self::FRESH_MINUTES)))) {
                $fresh[] = $task;
            }
        }

        // Пропали — сделано (кем — `Actor`), или дело ушло само: сделку закрыли, машину сняли.
        $live = $open->isEmpty() ? [] : Deal::active()->whereIn('offer_id', $open->pluck('offer_id')->filter()->unique())->pluck('offer_id')->flip()->all();
        foreach ($open as $task) {
            $moot = $task->offer_id !== null && ! isset($live[$task->offer_id]) && (str_starts_with($task->key, 'deal:') || str_starts_with($task->key, 'mgr:'));
            $task->forceFill(['done_at' => now(), 'outcome' => $moot ? Task::MOOT : Task::DONE, 'done_by' => $moot ? null : Actor::id()])->save();
            $stats['closed']++;
            array_push($touched, ...$task->users->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        self::touched(array_values(array_unique($touched)));
        foreach ($fresh as $task) {
            self::urgentNotice($task);
        }

        return $stats;
    }

    /**
     * Черновики → ключ → [черновик, люди]. Одна машина — одна задача у человека (владелец: «только текущее действие»): дело
     * поменьше по той же машине ждёт, пока у человека есть главное (порядок источников — `drafts`); никого не осталось — не
     * открывается. Пачки и дела менеджеров не сводятся.
     *
     * @param  list<Draft>  $drafts
     * @return array<string, array{0: Draft, 1: list<int>}>
     */
    public static function plan(array $drafts, Owners $owners): array
    {
        $plan = [];
        $busy = [];
        foreach ($drafts as $draft) {
            if (isset($plan[$draft->key])) {
                continue;
            }
            $users = $owners->for($draft);
            if ($draft->offerId && $draft->kind !== Kind::Manager) {
                // Одно дело на машину у человека — своё у сделки и своё у вывоза (14.12.2026): у вывоза в окне машины свой исполнитель
                // (`x-task.owner` у шага «Вывоза»), и задача вывоза не прячется за делом сделки того же человека (машины Каркаде
                // целиком у Андрея: «Назначить исполнителя вывоза» пропадало за «Заявкой Каркаде»).
                $slot = $draft->offerId.($draft->kind->lane() ? ':lane' : '');
                $users = array_values(array_filter($users, fn (int $u) => ! isset($busy[$slot][$u])));
                if (! $users) {
                    continue;
                }
                foreach ($users as $u) {
                    $busy[$slot][$u] = true;
                }
            }
            $plan[$draft->key] = [$draft, $users];
        }

        return $plan;
    }

    /** Поля задачи из черновика: срок по норме вида, тихая — без срока. @return array<string, mixed> */
    private static function fields(Draft $draft, Owners $owners, \DateTimeInterface $opened): array
    {
        $quiet = $draft->quiet ?? $draft->kind->quiet();
        $since = $draft->since ?? \Illuminate\Support\Carbon::instance($opened);
        $due = match (true) {
            $quiet => null,
            $draft->ownDue => $draft->due,
            default => Due::of($owners->norm($draft->kind), $since, $draft->stepDue),
        };

        return [
            'title' => mb_substr($draft->title, 0, 240),
            'offer_id' => $draft->offerId,
            'deal_id' => $draft->dealId,
            'action' => $draft->action,
            'since' => $since,
            'due_at' => $due,
            'quiet' => $quiet,
            'urgent' => $draft->urgent || $owners->urgent($draft->kind),
            'count' => $draft->count,
        ];
    }

    /** Исполнители по раскладке поменялись (правка «Кто что делает») — тихо. @param list<int> $was @param list<int> $now */
    private static function syncUsers(Task $task, array $was, array $now): bool
    {
        sort($was);
        sort($now);
        if ($was === $now) {
            return false;
        }
        $task->users()->sync($now);

        return true;
    }

    /** Числа и открытые списки тронутых людей — заново. @param list<int> $userIds */
    public static function touched(array $userIds): void
    {
        if (! $userIds) {
            return;
        }
        // Число главного администратора — задачи всей команды (`Counts::of`): тронули любого — сбрасываем и его.
        Counts::forget([...$userIds, ...Counts::ownerIds()]);
        if (self::$silent) {
            return;
        }
        $users = User::whereIn('id', $userIds)->get(['id', 'roles']);
        if ($users->contains(fn (User $u) => $u->isStaff())) {
            $users = $users->merge(User::whereIn('id', array_diff(Counts::ownerIds(), $userIds))->get(['id', 'roles']));
        }
        $publisher = app(Publisher::class);
        $staff = $users->filter(fn (User $u) => $u->isStaff())->map(fn (User $u) => Topics::user($u->id))->values()->all();
        $managers = $users->reject(fn (User $u) => $u->isStaff())->map(fn (User $u) => Topics::user($u->id))->values()->all();
        if ($staff) {
            $publisher->refresh($staff, ['/'], null, Surface::Crm);
            $publisher->badges($staff);
        }
        if ($managers) {
            $publisher->refresh($managers, ['/'], null, Surface::Tasks);
            $publisher->badges($managers);
        }
    }

    private static function urgentNotice(Task $task): void
    {
        if (self::$silent) {
            return;
        }
        $users = $task->users()->get();
        if ($users->isNotEmpty()) {
            Notification::send($users, new TaskNotice($task->id, TaskNotice::URGENT, $task->title, self::carLine($task)));
        }
    }

    /** Машина строкой для уведомления: «Kia Rio 2019, 2610111703». */
    public static function carLine(Task $task): ?string
    {
        $offer = $task->offer_id ? \App\Offers\Offer::find($task->offer_id) : null;

        return $offer ? $offer->titleWithYear().', '.$offer->number : null;
    }
}
