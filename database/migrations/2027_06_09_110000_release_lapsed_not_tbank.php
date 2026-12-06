<?php

use App\Offers\Actions\LapseRefused;
use App\Offers\Offer;
use App\Offers\OfferState;
use Illuminate\Database\Migrations\Migration;

// Вернули в продажу после отказа до 06.12.2026 — у любого вендора сутки и «не актуально» (`lapse_since`). Теперь так только у
// Т-Страхования (`vendors.refusal_not_actual`): у остальных авто-снятие гаснет, срок — поставщика (`LapseRefused::release`).
// На проде 06.12 — одна Belgee X50 Альфы.
return new class extends Migration
{
    public function up(): void
    {
        Offer::query()->where('state', OfferState::Open)->whereNotNull('lapse_since')
            ->whereHas('vendor', fn ($v) => $v->where('refusal_not_actual', false))
            ->get()->each(fn (Offer $o) => LapseRefused::release($o));
    }

    public function down(): void {}
};
