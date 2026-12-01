<?php

namespace App\Billing\Receipts;

use App\Billing\Acquiring\AcquiringPayment;
use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Документ кассы Эвотор по оплате счёта (СБП по наклейке, «Плати QR»): приход или возврат прихода (`Actions\Fiscalize`). */
#[Fillable(['attempt_id', 'payment_id', 'operation', 'amount', 'external_id', 'uuid', 'status', 'error', 'payload'])]
class Receipt extends Model
{
    use FastAttributes;

    protected $table = 'billing_receipts';

    public const SELL = 'sell';

    public const REFUND = 'sell_refund';

    protected function casts(): array
    {
        return ['amount' => 'float', 'payload' => 'array'];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(AcquiringPayment::class, 'attempt_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(\App\Billing\Payment::class);
    }

    public function done(): bool
    {
        return $this->status === 'done';
    }
}
