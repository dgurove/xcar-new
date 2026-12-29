<?php

namespace App\Workflow\Actions;

use App\Billing\FeeGate;
use App\Billing\FeeTakers;
use App\Offers\Offer;
use App\Offers\SupplierLetters;
use App\Users\User;
use App\Workflow\Actor;
use App\Workflow\Outcome;
use App\Workflow\Position;
use App\Workflow\Stage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Уйти с этапа настроенным исходом. Состояние перечитывается под блокировкой: оффер могли увести другой кнопкой. */
final class TakeExit
{
    public function __construct(private EnterStage $enter) {}

    public function __invoke(Offer $offer, Outcome $exit, Actor $as, ?User $by = null, array $payload = []): Offer
    {
        return DB::transaction(function () use ($offer, $exit, $as, $by, $payload) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $exit->loadMissing(['from.workflow', 'to']);
            $track = $exit->from->workflow->track;
            $position = Position::where('offer_id', $offer->id)->where('track', $track)->first();

            if ($position?->stage_id !== $exit->stage_id) {
                throw ValidationException::withMessages(['exit' => 'Предложение уже не на этом этапе']);
            }
            // Сделка через поставщика: ответ менеджера — сотрудником (`Stage::staffForManager`).
            if ($exit->actor !== $as && ! ($exit->actor === Actor::Manager && $as === Actor::Staff && Stage::staffForManager($offer->deal()->first()))) {
                throw ValidationException::withMessages(['exit' => 'Нет доступа к этому шагу']);
            }
            if (! $exit->fits($offer->deal()->first())) {
                throw ValidationException::withMessages(['exit' => 'В этой сделке такого шага нет']);
            }
            if ($exit->acceptsBid()) {
                throw ValidationException::withMessages(['exit' => 'Подтверждение принимают кнопкой «Принять» у самого подтверждения']);
            }
            if (! $exit->to) {
                throw ValidationException::withMessages(['exit' => 'Следующий шаг не настроен']);
            }

            // «Оплата получена» шага подбора — только когда подбор и правда оплачен (25.12.2026, `Billing\FeeGate`); человек, что его
            // принимает, сначала записывает оплату (`Billing\Actions\TakeFee`).
            if (FeeTakers::paidExit($exit) && FeeGate::holds($offer->deal()->first())) {
                throw ValidationException::withMessages(['exit' => 'Подбор не оплачен. '.FeeTakers::why()]);
            }
            // «Письмо о покупке» вперёд — только когда поставщику писали (24.12.2026, `SupplierLetters::contacted`): одна проверка на кнопку,
            // «запланировать письмо», «Уже согласился» и открытую с утра страницу.
            if ($exit->needsSupplierContact() && ! SupplierLetters::contacted($offer)) {
                throw ValidationException::withMessages(['exit' => 'Поставщику ещё не писали']);
            }

            return ($this->enter)($offer, $exit->to, $by, $payload, $exit);
        });
    }
}
