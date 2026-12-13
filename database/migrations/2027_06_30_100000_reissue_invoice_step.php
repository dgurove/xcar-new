<?php

use App\Mail\Template;
use App\Offers\Actions\BuyerChangedForSupplier;
use App\Workflow\Actions\RevalidateWorkflow;
use App\Workflow\Outcome;
use App\Workflow\Stage;
use App\Workflow\Workflow;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Поменялся покупатель» после счёта поставщика (13.12.2026, владелец по Prado 8392/046/02875/26: «шаг не откатывать, а следующий
 * шаг опциональный — новые реквизиты отправлены, потом новый счёт получен»). В маршруты, где поставщик выставляет счёт на
 * покупателя («Письмо с реквизитами» и «Оплата счёта»: Альфа, Энергогарант), — шаг «Новые реквизиты» в блоке оплаты сразу после
 * «Оплаты счёта»: письмо «Поставщику: перевыставить счёт», ждём поставщика 2 дня. Выход «Поменялся покупатель» с «Оплаты счёта» —
 * веткой `reissue`: кнопкой он не рисуется и в «Дальше» не встаёт, его проходит только смена покупателя (`BuyerChangedForSupplier`).
 * Из шага — «Новый счёт получен» обратно на «Оплату счёта».
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Workflow::all() as $workflow) {
            $stages = Stage::where('workflow_id', $workflow->id)->with('template')->get();
            $letter = $stages->first(fn (Stage $s) => $s->name === 'Письмо с реквизитами' && $s->isRequisitesStep());
            $pay = $stages->firstWhere('name', 'Оплата счёта');
            if (! $letter || ! $pay || $stages->contains('name', Stage::REISSUE)) {
                continue;
            }
            DB::transaction(function () use ($workflow, $letter, $pay) {
                $template = Template::reissue($letter->template);
                // Сразу за «Оплатой счёта»: порядок в блоке — порядок пути.
                DB::table('workflow_stages')->where('block_id', $pay->block_id)->where('position', '>', $pay->position)->increment('position');
                $reissue = Stage::create([
                    'workflow_id' => $workflow->id, 'block_id' => $pay->block_id, 'position' => $pay->position + 1,
                    'name' => Stage::REISSUE, 'waits_for' => 'supplier', 'limit_minutes' => 2 * 1440, 'deadline_source' => 'own', 'asks' => 'nothing',
                    'ask_text' => 'Покупатель сменился, поставщик перевыставляет счёт', 'template_id' => $template->id, 'fields' => [], 'staff_fields' => [],
                ]);
                $pay->exits()->create(['label' => BuyerChangedForSupplier::EXIT, 'actor' => 'staff', 'to_stage_id' => $reissue->id,
                    'position' => (int) $pay->exits()->max('position') + 1, 'branch' => Outcome::REISSUE]);
                $reissue->exits()->create(['label' => BuyerChangedForSupplier::NEW_INVOICE, 'actor' => 'staff', 'to_stage_id' => $pay->id, 'position' => 0]);

                app(RevalidateWorkflow::class)($workflow->fresh());
                if ($problems = $workflow->fresh()->problems()) {
                    throw new RuntimeException('Маршрут '.$workflow->id.': '.implode('; ', $problems));
                }
            });
        }
    }

    public function down(): void {}
};
