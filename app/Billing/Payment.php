<?php

namespace App\Billing;

use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Оплата по счёту: частями, откуда пришла, номер платёжки и её скан (`slip`); отменённая остаётся с `voided_at`.
 * Заявленная менеджером (`claimed`) в `paid` не входит, пока сотрудник не подтвердит; не поступившая — `rejected`.
 */
#[Fillable(['invoice_id', 'party_id', 'amount', 'paid_at', 'source', 'ref', 'note', 'state', 'reject_reason', 'decided_at', 'voided_at', 'created_by', 'credit_invoice_id'])]
class Payment extends Model implements HasMedia
{
    use FastAttributes;
    use InteractsWithMedia;

    protected $table = 'billing_payments';

    /** Заявили оплату, подтвердили, отклонили — «Оплаты» перечитываются у всех (`Invoice::refreshLists`). */
    protected static function booted(): void
    {
        static::saved(fn (self $p) => $p->wasRecentlyCreated || $p->wasChanged('state') ? $p->invoice?->refreshLists() : null);
    }

    protected function casts(): array
    {
        return ['amount' => 'float', 'paid_at' => 'date', 'source' => PaymentSource::class, 'state' => PaymentState::class, 'decided_at' => 'datetime', 'voided_at' => 'datetime'];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('slip')->useDisk('private')->singleFile();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** Номер платёжки без «п/п» и «№», которые вписывают вместе с ним: «п/п п/п 15» на экране было. */
    public function refNumber(): ?string
    {
        $ref = trim((string) preg_replace('/^\s*(п\s*\/?\s*п\.?|№)\s*№?\s*/ui', '', (string) $this->ref));

        return $ref !== '' ? $ref : null;
    }

    public function slip(): ?Media
    {
        return $this->getFirstMedia('slip');
    }

    /**
     * Заявку менеджера проверяем мы — «Поступила / Не поступила» (04.12.2026, владелец по Sitrak C7H: кнопки стояли у заявки без
     * документа — «обязательно платёжку должны прикладывать», «у ПРАЙМ и Альфы этих кнопок не надо, только у Р.О.С.»): наличные — да;
     * перевод на ПРАЙМ — нет, его подтверждает выписка (`MatchTransaction`); на Р.О.С. — только с документом об оплате (выписки
     * Р.О.С. у нас нет); парковка — как было. Счёт Альфы не наш: документ уходит ей, ждём её ответа шагом.
     */
    public function staffChecks(): bool
    {
        return $this->staffWait() === null;
    }

    /** Чего ждём, если заявку проверяем не мы (или ещё не можем): словом в строке заявки; null — проверяем. */
    public function staffWait(): ?string
    {
        if ($this->source === PaymentSource::Cash) {
            return null;
        }

        return match ($this->invoice?->seller) {
            Seller::Prime => 'ждём выписку',
            Seller::Ros => $this->slip() ? null : 'нет документа об оплате',
            default => null,
        };
    }
}
