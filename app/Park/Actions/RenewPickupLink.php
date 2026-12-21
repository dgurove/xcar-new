<?php

namespace App\Park\Actions;

use App\Park\City;
use App\Park\EventType;
use App\Park\Pass;
use App\Park\Vehicle;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * «Отключить и выдать новую»: ссылку переслали не тому или потеряли, страховая ответила «не тот человек». Живой пропуск
 * этого вида гаснет, у ТС новый код анкеты, прежний остаётся в ленте (`old`) — по нему анкета отвечает «ссылка больше не
 * действует», а не «код не найден». Анкета покупателя — `pickup_code`, собственника — `dropoff_code` (21.12.2026).
 */
final class RenewPickupLink
{
    public function __invoke(Vehicle $vehicle, ?User $by, string $kind = Pass::RELEASE): void
    {
        $column = $kind === Pass::INTAKE ? 'dropoff_code' : 'pickup_code';
        DB::transaction(function () use ($vehicle, $by, $kind, $column) {
            $old = $vehicle->{$column};
            $vehicle->revokePass('ссылка заменена', $kind);
            do {
                $code = Pass::freshCode();
            } while (Vehicle::withoutGlobalScope(City::SCOPE)->where($column, $code)->exists());
            $vehicle->forceFill([$column => $code])->saveQuietly();
            if ($old) {
                $vehicle->log($kind === Pass::INTAKE ? EventType::DropoffLinkRenewed : EventType::PickupLinkRenewed, $by, ['old' => $old]);
            }
        });
    }
}
