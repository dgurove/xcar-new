<?php

namespace App\Billing\Bank;

use App\Billing\Invoice;
use App\Billing\Payment;
use App\Offers\Deal;
use App\Search\Term;
use App\Support\FastAttributes;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Операция по расчётному счёту из выписки. Входящая узнаётся по номеру счёта в назначении и становится
 * оплатой (`matched`); не узнанная ждёт сотрудника (`unmatched`): привязать к счёту или «не наше» (`ignored`).
 * Исходящие — `outgoing`. И те и другие привязываются к машине по назначению (`CarMatch` → `deal_id`): по ним «Продано» и
 * «Оплачено» сделки (`StampDealMoney`, 14.11.2026).
 */
#[Fillable(['external_id', 'account', 'booked_at', 'direction', 'amount', 'counterparty', 'counterparty_inn', 'counterparty_account', 'counterparty_bank', 'doc_number', 'purpose',
    'state', 'note', 'invoice_id', 'payment_id', 'decided_by', 'decided_at', 'payload', 'deal_id', 'matched_by', 'refund_of_id'])]
class Transaction extends Model
{
    use FastAttributes;

    public const MATCHED = 'matched';

    public const UNMATCHED = 'unmatched';

    public const IGNORED = 'ignored';

    public const OUTGOING = 'outgoing';

    /** Выписка за прошлое (`bank:history`): только для дат сделок, счетов и оплат не трогает. */
    public const HISTORY = 'history';

    /** Раньше этого дня строку истории храним, только если она про нашу машину. */
    public const HISTORY_KEEP_FROM = '2026-06-01';

    protected $table = 'billing_bank_transactions';

    /**
     * Пометка «Вне системы» (12.11.2026 так отметили 72 входящие разом): деньги наши, а счёт выставлен мимо системы — за машину
     * они считаются (`scopeCarMoney`), в отличие от «Не наше».
     */
    public const OUTSIDE = 'Вне системы';

    /** Поступление целиком вернули покупателю (`ApplyRefund`, 29.12.2026): не деньги за машину и ни в одну сделку не встанет. */
    public const REFUNDED = 'Вернули покупателю';

    /**
     * Деньги за машину (17.11.2026): всё, кроме «Не наше»; «Вне системы» — наше (владелец: «если деньги уже пришли, значит
     * счёт вне системы выставили»). Им считают «Продано» (`StampDealMoney::firstIn`) и сколько пришло (`MoneyIn::received`).
     */
    public function scopeCarMoney(Builder $q): Builder
    {
        return $q->where(fn ($s) => $s->where('state', '!=', self::IGNORED)->orWhere('note', self::OUTSIDE));
    }

    protected function casts(): array
    {
        return ['booked_at' => 'date', 'amount' => 'float', 'decided_at' => 'datetime', 'payload' => 'array'];
    }

    /** Лупа выписки: плательщик, назначение, ИНН целиком. */
    public function scopeSearch(Builder $q, string|Term $term): Builder
    {
        $t = Term::of($term);

        return $t->blank() ? $q : $q->where(fn ($s) => $s->where('counterparty', 'ilike', Term::like($t->raw))
            ->orWhere('purpose', 'ilike', Term::like($t->raw))->orWhere('counterparty_inn', $t->raw));
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    /** Списания, которыми это поступление вернули (`ApplyRefund`). */
    public function refunds(): HasMany
    {
        return $this->hasMany(self::class, 'refund_of_id');
    }

    /** Сколько от поступления осталось у нас: пришло минус возвращённое. */
    public function net(): float
    {
        return max(0, round($this->amount - (float) $this->refunds()->sum('amount'), 2));
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * Кто перевёл, по-человечески: «ПАО Сбербанк//ГАЛИМОВ САХИБ ШАМСИТИНОВИЧ//8000…//» → «Галимов Сахиб Шамситинович»
     * (физлицо через банк-посредник — второй кусок; заглавные — с заглавной буквы), «(ИП)» и «ИП» снимаются.
     */
    public function payerName(): string
    {
        $parts = array_values(array_filter(array_map('trim', explode('//', (string) $this->counterparty)), fn ($p) => $p !== '' && ! preg_match('/^\d+$/', $p)));
        $name = count($parts) > 1 && preg_match('/банк/iu', $parts[0]) ? $parts[1] : ($parts[0] ?? '');
        $name = trim(preg_replace('/\s*\(ИП\)|^ИП\s+|^ИНДИВИДУАЛЬНЫЙ ПРЕДПРИНИМАТЕЛЬ\s+/u', '', $name));
        if (mb_strtoupper($name) === $name && ! preg_match('/^(ООО|АО|ПАО|ОБЩЕСТВО)\b/u', $name)) {
            $name = mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
        }

        return $name;
    }

    public function isIncoming(): bool
    {
        return $this->direction === 'in';
    }

    public function stateLabel(): string
    {
        return match ($this->state) {
            self::MATCHED => 'Привязано',
            self::UNMATCHED => 'Не привязано',
            self::IGNORED => $this->note === self::REFUNDED ? 'Вернули' : 'Не наше',
            self::HISTORY => 'Прошлое',
            default => 'Списание',
        };
    }

    public function tone(): ?string
    {
        return match ($this->state) {
            self::MATCHED => 'open',
            self::UNMATCHED => 'urgent',
            default => 'closed',
        };
    }
}
