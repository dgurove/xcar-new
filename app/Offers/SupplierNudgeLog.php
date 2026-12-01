<?php

namespace App\Offers;

use App\Mail\Message;
use App\Support\FastAttributes;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Напоминание поставщику (`supplier_nudges`, `SupplierNudge`): что, кому, когда, ответил ли после него. */
#[Fillable(['offer_id', 'deal_id', 'vendor_id', 'kind', 'message_id', 'by_id', 'sent_at', 'answered_at'])]
final class SupplierNudgeLog extends Model
{
    use FastAttributes;

    protected $table = 'supplier_nudges';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'answered_at' => 'datetime'];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class)->withoutGlobalScopes();
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function by(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_id');
    }
}
