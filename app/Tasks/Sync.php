<?php

namespace App\Tasks;

use App\Live\Publisher;
use App\Live\Topics;
use App\Notifications\TaskNotice;
use App\Offers\Deal;
use App\Offers\TabIndex;
use App\Support\Surface;
use App\Tasks\Sources\Approvals;
use App\Tasks\Sources\Batches;
use App\Tasks\Sources\Deals;
use App\Tasks\Sources\Garage;
use App\Tasks\Sources\Managers;
use App\Tasks\Sources\AgreedBids;
use App\Tasks\Sources\NewPrice;
use App\Tasks\Sources\SupplierPay;
use App\Tasks\Sources\Money;
use App\Tasks\Sources\Pickups;
use App\Tasks\Sources\PriceTalks;
use App\Tasks\Sources\Unsorted;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Сверка задач с состоянием — одна дверь (13.12.2026). Зовётся в конце `TabIndex::rebuild()` (все машины и пачки) и
 * `TabIndex::patch($ids)` (тронутые машины в своём POST): черновики источников против открытых системных задач по ключу. Полная
 * считает черновики без общего замка и берёт его на запись (`TabIndex::exclusive`, 26.12.2026). Новое — открыть (исполнители — `Owners`), пропавшее — закрыть (сделал тот, кто в этом запросе поменял машину, иначе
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

        // Порядок — чьё дело по одной машине первое при равной очереди (`plan`, `Kind::turn`): согласование, дело сделки, вывоз, гараж, деньги.
        return [
            ...Approvals::drafts($ids),
            ...Deals::drafts($todos),
            ...Pickups::drafts($ids),
            ...Garage::drafts($ids),
            ...Money::drafts($ids),
            ...Unsorted::drafts($ids),
            ...NewPrice::drafts($ids),
            ...AgreedBids::drafts($ids),
            ...PriceTalks::drafts($ids),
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
        $from = microtime(true);
        $drafts = $loose ? [...Batches::drafts(), ...array_filter(Money::drafts(), fn (Draft $d) => $d->offerId === null)] : self::drafts($ids, $managers);
        if ($loose || $ids !== null) {
            return self::apply($drafts, $owners, $ids, $managers, $loose);
        }

        // Полная: пока считали черновики (около 3 с на проде), чей-то POST мог сверить свою машину сам — её задачи свежее, не трогаем.
        return TabIndex::exclusive(function () use ($drafts, $owners, $managers, $from) {
            $skip = TabIndex::patchedSince($from);

            return self::apply($skip ? array_values(array_filter($drafts, fn (Draft $d) => ! isset($skip[(int) $d->offerId]))) : $drafts,
                $owners, null, $managers, false, array_keys($skip));
        });
    }

    /**
     * Черновики против открытых задач: открыть, обновить, закрыть. `$skip` — машины, чьи задачи не трогать.
     *
     * @param  list<Draft>  $drafts  @param  ?list<int>  $ids  @param  list<int>  $skip
     * @return array{opened: int, closed: int, updated: int}
     */
    private static function apply(array $drafts, Owners $owners, ?array $ids, bool $managers, bool $loose, array $skip = []): array
    {
        $plan = self::plan($drafts, $owners);
        $open = Task::open()->where('origin', Task::SYSTEM)
            ->when($loose, fn ($q) => $q->whereNull('offer_id')->where(fn ($w) => $w->where('key', 'like', 'batch:%')->orWhere('key', 'like', 'money:%')))
            ->when(! $loose && $ids !== null, fn ($q) => $q->whereIn('offer_id', $ids ?: [0]))
            ->when($skip, fn ($q) => $q->where(fn ($w) => $w->whereNull('offer_id')->orWhereNotIn('offer_id', $skip)))
            ->when(! $managers, fn ($q) => $q->where('kind', '!=', Kind::Manager->value))
            ->with('users:id')->get()->keyBy('key');
        $touched = [];
        $stats = ['opened' => 0, 'closed' => 0, 'updated' => 0];
        $fresh = [];

        foreach ($plan as $key => [$draft, $users]) {
            $task = $open->pull($key);
            // С какого момента — не знает источник (пачка из писем): с открытия задачи, иначе срок ехал бы за часами.
            $fields = self::fields($draft, $owners, $task ? ($task->since ?? $task->created_at) : now(), $task?->created_at ?? now());
            if ($task) {
                // Откладывали (`SnoozeTask`) — срок не раньше дня возврата: вернулась сегодняшней, а не «просрочено 19 дней».
                if ($task->snoozed_until && ! empty($fields['due_at']) && $task->snoozed_until->gt($fields['due_at'])) {
                    $fields['due_at'] = $task->snoozed_until->copy()->setTimezone('Europe/Moscow')->setTime(19, 0)->setTimezone(config('app.timezone'));
                }
                // jsonb хранит ключи своим порядком — та же кнопка другим порядком не правка.
                if ($task->action == $fields['action']) {
                    unset($fields['action']);
                }
                // Вид — тоже из правил: дело того же ключа могли отнести к другой стопке (22.12.2026).
                $task->fill($fields + ['kind' => $draft->kind]);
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
                'overdue_sent_at' => isset($fields['due_at']) && $fields['due_at']?->lte(now()) ? now() : null]);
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
            // Вид больше не задача (`Kind::DROPPED`) — тоже не «сделано».
            $moot = in_array($task->kind, Kind::DROPPED, true) || $task->offer_id !== null && ! isset($live[$task->offer_id]) && (str_starts_with($task->key, 'deal:') || str_starts_with($task->key, 'mgr:'));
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
     * Черновики → ключ → [черновик, люди]. Одна машина — одна задача (22.12.2026, владелец: «делать задачи по очереди»; с 13.12 — одна у
     * человека, и по 15 машинам висело по две у разных людей, а в ходе сделки — третье): какое дело первое — `Kind::turn`, внутри
     * очереди — порядок источников (`drafts`); следующее открывается, когда это сделано. Своя очередь — у дорожки вывоза (исполнитель,
     * СДЭК) и у новой цены сделки (28.12.2026: письма и сроки шага во время разговора о цене идут как шли). Пачки, закупки и дела менеджеров не сводятся.
     *
     * @param  list<Draft>  $drafts
     * @return array<string, array{0: Draft, 1: list<int>}>
     */
    public static function plan(array $drafts, Owners $owners): array
    {
        // Устойчиво: при равной очереди — порядок источников.
        usort($drafts, fn (Draft $a, Draft $b) => self::turn($a) <=> self::turn($b));
        $plan = [];
        $busy = [];
        foreach ($drafts as $draft) {
            if (isset($plan[$draft->key])) {
                continue;
            }
            if ($draft->offerId && $draft->kind !== Kind::Manager) {
                $slot = $draft->offerId.match (true) {
                    ! $draft->kind->aside() => '',
                    $draft->kind === Kind::PriceTalk => ':price',
                    default => ':lane',
                };
                if (isset($busy[$slot])) {
                    continue;
                }
                $busy[$slot] = true;
            }
            $plan[$draft->key] = [$draft, $owners->for($draft)];
        }

        return $plan;
    }

    /** Очередь черновика: тихое дело громкого не держит, отказ поставщика — раньше всего. */
    private static function turn(Draft $draft): int
    {
        return match (true) {
            $draft->quiet ?? $draft->kind->quiet() => 9,
            str_ends_with($draft->key, ':reply:declined') => 0,
            default => $draft->kind->turn(),
        };
    }

    /** Поля задачи из черновика: срок по норме вида, тихая — без срока. @return array<string, mixed> */
    private static function fields(Draft $draft, Owners $owners, \DateTimeInterface $opened, \DateTimeInterface $created): array
    {
        $quiet = $draft->quiet ?? $draft->kind->quiet();
        $since = $draft->since ?? \Illuminate\Support\Carbon::instance($opened);
        $due = match (true) {
            $quiet => null,
            $draft->ownDue => $draft->due,
            default => Due::of($owners->norm($draft->kind), $since, $draft->stepDue),
        };

        // Просроченной задача не рождается (22.12.2026: 66 из 361 — «7 дней» с первой минуты): дело стало нашим, когда она открылась, —
        // норма с этого момента. Письмо поставщика ждёт с прихода, у дела менеджера срок свой, согласие на нашу цену красное сразу.
        if ($due && ! in_array($draft->kind, [Kind::Reply, Kind::LetterDecide, Kind::LetterPickup, Kind::PickupMail, Kind::Manager, Kind::AcceptAgreed], true) && $due->lt($created)) {
            $norm = $owners->norm($draft->kind);
            $due = Due::of($norm === 'step' ? 'd1' : $norm, $created);
        }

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
