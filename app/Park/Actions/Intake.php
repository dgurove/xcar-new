<?php

namespace App\Park\Actions;

use App\Billing\Actions\IssueTransferObligation;
use App\Park\Events\VehicleAccepted;
use App\Park\EventType;
use App\Park\Inspection;
use App\Park\InspectionKind;
use App\Park\Pass;
use App\Park\Request;
use App\Park\RequestType;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Park\Yard;
use App\Support\Nav;
use App\Users\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Приём на стоянку одной транзакцией: площадка и место, дата, осмотр записью,
 * копия повреждений и показаний на ТС для списков, закрытие переданной заявки
 * и всех открытых приёмов этой ТС, бумаги вендору, событие для CRM.
 * Пропуск на сдачу (21.12.2026): по QR (`$pass` — отсканированное) в акт «Сдал» встаёт водитель или собственник из
 * анкеты; без QR тоже можно (владелец: «принять без QR тоже оставить»), пропуск гаснет приёмом в любом случае.
 */
final class Intake
{
    public function __construct(private OpenDocs $openDocs, private IssueTransferObligation $transfer) {}

    public function __invoke(Vehicle $vehicle, User $by, Yard $yard, ?Carbon $at, array $inspection = [], ?Request $request = null, ?string $spot = null, ?string $pass = null): Vehicle
    {
        Nav::forgetStaffCounts();
        $vehicle = DB::transaction(function () use ($vehicle, $by, $yard, $at, $inspection, $request, $spot, $pass) {
            $vehicle = Vehicle::whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
            if (! $vehicle->state->isBefore()) {
                throw ValidationException::withMessages(['state' => 'ТС уже '.mb_strtolower($vehicle->state->label())]);
            }
            $scanned = null;
            if (filled($pass)) {
                $code = Pass::codeFrom((string) $pass);
                $scanned = $code ? Pass::where('code', $code)->lockForUpdate()->first() : null;
                if (! $scanned || ! $scanned->isIntake() || $scanned->vehicle_id !== $vehicle->id || ! $scanned->isLive()) {
                    throw ValidationException::withMessages(['pass' => 'Это не пропуск на сдачу этой ТС']);
                }
            }
            $live = $scanned ?? $vehicle->intakePasses()->whereNull('revoked_at')->whereNull('used_at')->first();
            $spot = Vehicle::takeSpot($yard, $spot);
            $at ??= now();
            $zones = array_values($inspection['damage_zones'] ?? []);
            // Дата приёма — первая: после перегона между площадками сутки хранения идут дальше, а не заново.
            $vehicle->update([
                'state' => VehicleState::Stored, 'yard_id' => $yard->id, 'spot' => $spot, 'accepted_at' => $vehicle->accepted_at ?? $at,
                'damage_zones' => $zones, 'damage_note' => ($inspection['damage_note'] ?? null) ?: null,
                'mileage' => $inspection['mileage'] ?? $vehicle->mileage, 'fuel' => $inspection['fuel'] ?? $vehicle->fuel,
                // Ключи — факт машины (17.10.2026): один или ни одного — красный «!» у неё везде.
                ...(isset($inspection['keys_count']) && $inspection['keys_count'] !== '' ? ['keys_count' => (int) $inspection['keys_count'], 'has_keys' => (int) $inspection['keys_count'] > 0] : []),
            ]);
            Inspection::create(['vehicle_id' => $vehicle->id, 'request_id' => $request?->id, 'kind' => InspectionKind::Intake, 'at' => $at, 'user_id' => $by->id, 'damage_zones' => $zones]
                + self::fields($inspection) + ($scanned ? ['signer_name' => $scanned->bringer()] : []));
            $live?->update(['used_at' => now(), 'used_by' => $by->id]);
            $vehicle->log(EventType::Accepted, $by, array_filter(['yard' => $yard->name, 'yard_id' => $yard->id, 'spot' => $spot, 'day' => $at->toDateString(),
                'pass' => $scanned?->id, 'without_qr' => $live && ! $scanned ? true : null]));
            Request::closeOpen($vehicle, [RequestType::Intake], $by, $request);
            ($this->openDocs)($vehicle);

            return $vehicle;
        });
        ($this->transfer)($vehicle, $by);
        VehicleAccepted::dispatch($vehicle, $request, $by);

        return $vehicle;
    }

    /** Поля осмотра из формы: пустое не пишется, флаги «требует ремонта» — тройкой да/нет/не смотрели. */
    public static function fields(array $in): array
    {
        $tri = fn ($v) => $v === null || $v === '' ? null : (bool) $v;

        return [
            'mileage' => $in['mileage'] ?? null,
            'fuel' => $in['fuel'] ?? null,
            'keys_count' => $in['keys_count'] ?? null,
            'docs' => array_values($in['docs'] ?? []),
            'equipment' => array_values($in['equipment'] ?? []),
            'repair' => array_map($tri, array_intersect_key($in['repair'] ?? [], Inspection::REPAIR)),
            'damage_note' => ($in['damage_note'] ?? null) ?: null,
            'transit_damage' => ($in['transit_damage'] ?? null) ?: null,
            'missing_parts' => ($in['missing_parts'] ?? null) ?: null,
            'replaced_units' => ($in['replaced_units'] ?? null) ?: null,
        ];
    }
}
