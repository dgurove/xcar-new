<?php

namespace App\Billing;

use App\Offers\Deal;
use App\Park\Vehicle;
use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Начисление: за что, сколько и по какой цене; в счёт попадает при выставлении, до того — «не выставлено». */
#[Fillable(['party_id', 'vehicle_id', 'deal_id', 'invoice_id', 'kind', 'title', 'qty', 'unit', 'price', 'amount', 'period_from', 'period_to', 'starts_billing', 'voided_at', 'void_reason', 'created_by'])]
class Charge extends Model
{
    use FastAttributes;

    /** Строка хранения отмечает свои сутки (`StorageDays`): записана в счёт — выставлены ею, снята или погашена — свободны. */
    protected static function booted(): void
    {
        static::saved(function (self $c) {
            StorageDays::follow($c);
            StorageDays::touch();
        });
        static::deleted(function (self $c) {
            StorageDays::release([$c->id]);
            StorageDays::touch();
        });
    }

    protected $table = 'billing_charges';

    protected function casts(): array
    {
        return ['kind' => ChargeKind::class, 'qty' => 'float', 'price' => 'float', 'amount' => 'float', 'period_from' => 'date', 'period_to' => 'date', 'starts_billing' => 'bool', 'voided_at' => 'datetime'];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function unitLabel(): string
    {
        return match ($this->unit) {
            'day' => 'сут', 'km' => 'км', 'h' => 'ч', 'svc' => 'усл', 'ts' => 'ТС', default => 'шт'
        };
    }
}
