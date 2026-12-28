<?php

namespace App\Offers\Actions;

use App\Offers\Deal;
use App\Offers\Signing;
use App\Users\User;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Outcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Поставщик назвал только день («Ближайшая запись только на завтра», 28.12.2026, Polo 0328/046/01192/26: письмо четыре дня ждало
 * сотрудника): «Поставщик предложил другое время» без часов — менеджера спрашивают, в какой день от этого он сможет
 * (`Signing::nearest`, `Requirement::askFor`), время потом спросим у поставщика, как всегда. Со временем — `OfferSigningSlots`.
 */
final class OfferSigningDay
{
    public function __construct(private TakeExit $take) {}

    public function __invoke(Deal $deal, Outcome $exit, User $by, Carbon $day, ?string $note = null): Deal
    {
        abort_unless(Signing::slotsExit($exit) && $deal->isActive() && $deal->offer?->position()?->stage_id === $exit->stage_id, 404);

        return DB::transaction(function () use ($deal, $exit, $by, $day, $note) {
            // Названный раньше день не подошёл, прежние предложения и отказы не в силе — как у `OfferSigningSlots`.
            $deal->update(['signing_slots' => null, 'signing_at' => null, 'signing_wish' => null, 'signing_declined' => null]);
            ($this->take)($deal->offer, $exit, Actor::Staff, $by, ['nearest' => $day->format('Y-m-d')] + ($note ? ['label' => $exit->label.', '.$note] : []));

            return $deal->refresh();
        });
    }
}
