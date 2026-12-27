<?php

namespace App\Tasks;

use App\Offers\Deal;
use App\Offers\Offer;
use App\Support\FastAttributes;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Задача (13.12.2026). Системная (`origin = system`) — вывод из состояния машины (`Sync`): появляется, когда нужно действие, и
 * закрывается сама, когда его сделали, — кем угодно и где угодно; кнопки «Закрыть» у неё нет. Ручная (`manual`) — поручение:
 * «Готово» у исполнителя, «Отменить» у автора. Исполнитель — `task_user`, один (27.12.2026; у прежних задач бывает несколько).
 */
#[Fillable(['key', 'kind', 'origin', 'offer_id', 'deal_id', 'title', 'note', 'action', 'since', 'due_at', 'quiet', 'urgent', 'count',
    'author_id', 'passed_at', 'passed_by', 'done_at', 'done_by', 'outcome', 'overdue_sent_at', 'snoozed_until', 'snooze_why', 'snoozed_by'])]
final class Task extends Model
{
    use FastAttributes;

    public const SYSTEM = 'system';

    public const MANUAL = 'manual';

    /** Исход: сделали; дело ушло само (сделку отменили, машину сняли); автор отменил поручение. */
    public const DONE = 'done';

    public const MOOT = 'moot';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'kind' => Kind::class,
            'action' => 'array',
            'since' => 'datetime',
            'due_at' => 'datetime',
            'quiet' => 'boolean',
            'urgent' => 'boolean',
            'passed_at' => 'datetime',
            'done_at' => 'datetime',
            'overdue_sent_at' => 'datetime',
            'snoozed_until' => 'datetime',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_user');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function passer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passed_by');
    }

    public function snoozer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'snoozed_by');
    }

    public function doer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNull('tasks.done_at');
    }

    /** Отложена (`Actions\SnoozeTask`, 22.12.2026) — до срока её нет в счётчиках и просрочке. */
    public function snoozed(): bool
    {
        return $this->snoozed_until !== null && $this->snoozed_until->isFuture();
    }

    /** Не отложенные. */
    public function scopeAwake(Builder $q): Builder
    {
        return $q->where(self::awake(...));
    }

    /** То же условием — для запросов мимо модели (`Counts`): `where(Task::awake(...))`. */
    public static function awake($q): void
    {
        $q->whereNull('tasks.snoozed_until')->orWhere('tasks.snoozed_until', '<=', now());
    }

    /**
     * Открытые задачи сотрудников по машине (не дела менеджера) с людьми и аватарами — раз на показ (20.12.2026: окно машины читало
     * их трижды — шторки задач, ход сделки и строка ответа поставщику).
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function openOnCar(int $offerId): \Illuminate\Support\Collection
    {
        return \App\Support\ShowMemo::get('car-tasks:'.$offerId, fn () => self::open()->where('offer_id', $offerId)->where('kind', '!=', Kind::Manager->value)
            ->with(['users' => fn ($u) => $u->with(User::withAvatar())])->get());
    }

    /** Задачи человека. */
    public function scopeOf(Builder $q, User|int $user): Builder
    {
        $id = $user instanceof User ? $user->id : $user;

        return $q->whereExists(fn ($s) => $s->selectRaw('1')->from('task_user')->whereColumn('task_user.task_id', 'tasks.id')->where('task_user.user_id', $id));
    }

    /** Задачи сотрудников — всё, кроме дел менеджеров. */
    public function scopeStaff(Builder $q): Builder
    {
        return $q->where('tasks.kind', '!=', Kind::Manager->value);
    }

    public function isManual(): bool
    {
        return $this->origin === self::MANUAL;
    }

    public function late(): bool
    {
        return $this->due_at !== null && $this->due_at->isPast() && ! $this->snoozed();
    }

    /** Отложить может тот же, кто передать: исполнитель свою, админ любую. */
    public function snoozableBy(User $user): bool
    {
        return ! $this->quiet && ! $this->kind->batch() && $this->passableBy($user);
    }

    /** Исполнитель ли. */
    public function assigned(User $user): bool
    {
        return $this->relationLoaded('users') ? $this->users->contains('id', $user->id)
            : $this->users()->whereKey($user->id)->exists();
    }

    /** Свою передаёт любой исполнитель, чужую — админ; дела менеджеров не передаются. */
    public function passableBy(User $user): bool
    {
        return $this->done_at === null && $this->kind !== Kind::Manager && $user->canEditDeals() && ($user->isAdmin() || $this->assigned($user));
    }

    /** «Готово» у поручения — любой исполнитель или автор. */
    public function finishableBy(User $user): bool
    {
        return $this->done_at === null && $this->isManual() && ($this->assigned($user) || $this->author_id === $user->id);
    }

    public function cancellableBy(User $user): bool
    {
        return $this->done_at === null && $this->isManual() && ($this->author_id === $user->id || $user->isAdmin());
    }

    /** Окно машины задачи в CRM; без машины — сам список с открытым поручением. */
    public function href(): string
    {
        return '/?task='.$this->id;
    }
}
