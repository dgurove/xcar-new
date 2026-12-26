<?php

namespace App\Workflow\Actions;

use App\Billing\FeeGate;
use App\Workflow\Position;
use App\Workflow\Stage;
use Illuminate\Validation\ValidationException;

final class DeleteStage
{
    public function __construct(private RevalidateWorkflow $revalidate) {}

    public function __invoke(Stage $stage): void
    {
        if (Position::where('stage_id', $stage->id)->exists()) {
            throw ValidationException::withMessages(['stage' => "На этапе «{$stage->name}» стоят предложения"]);
        }
        // Без шагов подбора сделку с долгом не закрыть и не поставить на оплату (`Billing\FeeGate`).
        if (FeeGate::isStep($stage)) {
            throw ValidationException::withMessages(['stage' => "Этап «{$stage->name}» удалить нельзя: на нём сделка ждёт оплату подбора"]);
        }
        $workflow = $stage->workflow;
        $stage->delete();
        ($this->revalidate)($workflow);
    }
}
