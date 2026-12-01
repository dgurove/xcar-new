<?php

namespace App\Offers\Debts;

use App\Offers\Deal;
use App\Offers\Offer;
use App\Support\FastAttributes;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Заморозка доступа менеджера по одной сделке (01.12.2026, `Offers\Debts\Freezes`). `key` — что ждём (`Debt::STEP`, `FEE`, `CAR`,
 * `ORIGINALS`), `anchor` — отпечаток этого ожидания (просьба шага, счёт, позиция): сменился — менеджер сделал, заморозка гаснет.
 * `task` и `waiting_since` — как было при заморозке (окно менеджера и CRM; живое — у `ManagerDebts`).
 */
#[Fillable(['manager_id', 'deal_id', 'offer_id', 'key', 'anchor', 'task', 'waiting_since', 'frozen_by', 'frozen_at', 'lifted_at', 'lifted_by', 'lift_reason'])]
class DebtFreeze extends Model
{
    use FastAttributes;

    /** Сделал то, чего ждали. */
    public const DONE = 'done';

    /** Сделка закрыта или отменена. */
    public const CLOSED = 'closed';

    /** Снял поставивший админ. */
    public const ADMIN = 'admin';

    protected function casts(): array
    {
        return ['waiting_since' => 'datetime', 'frozen_at' => 'datetime', 'lifted_at' => 'datetime'];
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNull('debt_freezes.lifted_at');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'frozen_by');
    }

    public function isOpen(): bool
    {
        return $this->lifted_at === null;
    }

    /** Снять может только тот, кто поставил (владелец 01.12.2026: «другой админ не может снять блокировку, которую установил другой»). */
    public function liftableBy(?User $user): bool
    {
        return $user !== null && $this->isOpen() && $this->frozen_by === $user->id && $user->isAdmin();
    }
}
