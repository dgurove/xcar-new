<?php

namespace App\Offers;

use App\Support\FastAttributes;
use App\Users\User;
use App\Workflow\Outcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Просьба модератора согласовать «Беру в работу» за менеджера (07.12.2026, `Offers\TakeApprovals`). `kind`: `exit` — исход
 * менеджера с шага (`exit_id`), `consent` — «Уже согласился»: наш исход «Спросить менеджера» (`exit_id`) и сразу «Беру в работу»,
 * `extra` — «Берёт» доп. просьбы (`extra_ask_id`). `stage_id` — шаг, на котором просили: ушла сделка с него — просьба не нужна.
 * `decision`: `approved`, `declined`, `withdrawn` (отозвал модератор), `void` (не нужна: менеджер ответил сам, шаг сменился).
 */
#[Fillable(['deal_id', 'offer_id', 'kind', 'exit_id', 'stage_id', 'extra_ask_id', 'fields', 'note', 'asked_by', 'pinged_at', 'pings', 'decided_by', 'decided_at', 'decision'])]
final class TakeApproval extends Model
{
    use FastAttributes;

    public const EXIT = 'exit';

    public const CONSENT = 'consent';

    public const EXTRA = 'extra';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    public const VOID = 'void';

    protected function casts(): array
    {
        return ['fields' => 'array', 'pinged_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function exit(): BelongsTo
    {
        return $this->belongsTo(Outcome::class, 'exit_id');
    }

    public function asker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopeOpen(Builder $q): void
    {
        $q->whereNull('decided_at');
    }

    public function isOpen(): bool
    {
        return $this->decided_at === null;
    }

    /** Что просят словами: «Беру в работу» (у гаражной — «Забираю в гараж», доп. просьба — её подпись). */
    public function label(): string
    {
        if ($this->kind === self::EXTRA) {
            return $this->deal ? ExtraAsk::labels($this->deal)['take'] : 'Беру в работу';
        }
        if ($this->kind === self::CONSENT) {
            return 'Беру в работу';
        }

        return $this->exit?->label ?? 'Беру в работу';
    }

    /** «Алина: «Беру в работу» за Виталий Зайцев» — имя менеджера не склоняется. */
    public function phrase(bool $short = true): string
    {
        $who = $this->asker ? ($short ? $this->asker->firstName() : $this->asker->name) : 'Модератор';

        return $who.': «'.$this->label().'» за '.($this->deal?->buyer?->name ?? 'менеджера');
    }
}
