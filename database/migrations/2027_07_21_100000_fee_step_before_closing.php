<?php

use App\Billing\FeeGate;
use App\Billing\FeeTakers;
use App\Offers\OfferState;
use App\Workflow\Actions\RevalidateWorkflow;
use App\Workflow\Block;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\Workflow;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Оплата подбора» перед «Сделка закрыта» — в маршрутах, где её нет: Альфа, Совкомбанк, Каркаде, Энергогарант (25.12.2026, владелец:
 * «пока подбор не оплачен, сделку закрывать ни в коем случае нельзя»; по Logan 784R/046/02463/26 последний шаг закрывал сразу). Шаги —
 * те же, что у Т-Страхования (`Route::selectionSegment`): оплата и проверка. Кнопка на шаг не ведёт — ставит дверь закрытия
 * (`Billing\FeeGate`). Живые сделки не двигаются.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Workflow::where('track', Track::Sale)->orderBy('id')->get() as $workflow) {
            $closed = Stage::where('workflow_id', $workflow->id)->where('offer_state', OfferState::Delivered)->first();
            if (! $closed || FeeGate::stage($workflow->id)) {
                continue;
            }
            $was = $workflow->problems();
            DB::transaction(function () use ($workflow, $closed) {
                $at = (int) Block::whereKey($closed->block_id)->value('position');
                DB::table('workflow_blocks')->where('workflow_id', $workflow->id)->where('position', '>=', $at)->increment('position');
                $block = $workflow->blocks()->create(FeeGate::BLOCK + ['position' => $at]);
                $make = fn (array $row) => Stage::create($row + ['workflow_id' => $workflow->id, 'block_id' => $block->id,
                    'deadline_source' => 'own', 'fields' => [], 'staff_fields' => []]);
                $pay = $make(['name' => FeeGate::PAY_STAGE, 'position' => 0, 'waits_for' => 'manager', 'limit_minutes' => 14 * 1440, 'asks' => 'document',
                    'ask_title' => 'Оплатить подбор', 'ask_text' => 'Оплатить можно по ссылке под счётом по СБП или банковской картой, оплата отметится сама. Или по реквизитам из счёта, тогда нужно приложить документ об оплате']);
                $check = $make(['name' => FeeTakers::CHECK_STAGE, 'position' => 1, 'waits_for' => 'us', 'limit_minutes' => 1440, 'asks' => 'nothing']);
                $pay->exits()->create(['label' => 'Оплатил, документ приложен', 'actor' => 'manager', 'to_stage_id' => $check->id, 'position' => 0]);
                $check->exits()->create(['label' => FeeTakers::PAID_EXIT, 'actor' => 'staff', 'to_stage_id' => $closed->id, 'position' => 0]);
                $check->exits()->create(['label' => 'Оплата не поступила', 'actor' => 'staff', 'to_stage_id' => $pay->id, 'position' => 1]);
            });
            app(RevalidateWorkflow::class)($workflow->fresh());
            if ($new = array_diff($workflow->fresh()->problems(), $was)) {
                throw new RuntimeException("Маршрут {$workflow->id}: ".implode('; ', $new));
            }
        }
    }

    public function down(): void {}
};
