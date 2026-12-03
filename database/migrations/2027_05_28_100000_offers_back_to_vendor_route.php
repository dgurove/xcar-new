<?php

use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Workflow\Position;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Database\Migrations\Migration;

/**
 * Машины на маршруте чужого вендора (03.12.2026, владелец про Renault Logan 784R/046/02463/26: Альфе ушло письмо
 * Т-Страхования «Просим прислать контакты»): черновик вставал на маршрут прежнего вендора, а смену вендора `StartRoute`
 * не замечал. Logan (сделка идёт, «Письмо о покупке») — на тот же шаг маршрута Альфы: письмо ушло, ждём ответ; черновики —
 * на «Черновик» своего вендора. Архив не трогаем. Впредь `StartRoute` переставляет сам до сделки.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = Position::query()->where('track', Track::Sale)->with('stage.workflow', 'offer.vendor')->get()
            ->filter(fn (Position $p) => $p->offer?->vendor_id && $p->stage?->workflow?->vendor_id
                && (int) $p->stage->workflow->vendor_id !== (int) $p->offer->vendor_id);

        foreach ($rows as $p) {
            $offer = $p->offer;
            $own = $offer->vendor->workflow(Track::Sale);
            if (! $own || ! in_array($offer->state->value, ['draft', 'open', 'sold'], true)) {
                continue;
            }
            $to = Stage::where('workflow_id', $own->id)->where('name', $p->stage->name)->first();
            if (! $to) {
                continue;
            }
            $from = $p->stage;
            $p->update(['stage_id' => $to->id]);
            $offer->log(OfferEventType::StageEntered, null, [
                'track' => Track::Sale->value, 'from' => $from->name, 'to' => $to->name, 'block' => $to->block?->name, 'exit' => null,
                'from_id' => $from->id, 'to_id' => $to->id, 'label' => 'Маршрут вендора '.$offer->vendor->name,
            ]);
        }
    }

    public function down(): void {}
};
