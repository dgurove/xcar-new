<?php

namespace App\Park\Actions;

use App\Cars\Vin\Vin;
use App\Mail\Actions\LinkThread;
use App\Mail\Candidate;
use App\Mail\CandidateState;
use App\Mail\Extraction\Patterns;
use App\Mail\Scope;
use App\Park\City;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Support\Nav;
use Illuminate\Support\Collection;

/**
 * Письма о хранении → ТС и заявка заводятся формой `/requests/new?candidate=` с полями из письма;
 * здесь — что после этого: кандидат помечен, кадр карточки больше не нужен, все его ветки привязаны, их файлы едут в дело.
 * Если такую ТС уже завели руками, второй не будет: `existing()` находит её по убытку, VIN, госномеру.
 */
final class RegisterCandidate
{
    public function __construct(private LinkThread $link) {}

    public function attach(Candidate $candidate, Vehicle $vehicle): void
    {
        // У выданной (заведена по факту уже выданной) файлы из писем не нужны — ветки привязываются без импорта.
        $files = $vehicle->state !== VehicleState::Released;
        $candidate->update(['state' => CandidateState::Promoted, 'vehicle_id' => $vehicle->id, 'closed_at' => null]);
        foreach ($candidate->threads() as $thread) {
            if ($thread->vehicle_id !== $vehicle->id) {
                ($this->link)($thread, $vehicle, $files);
            }
            // «Прочитано» не трогаем (30.10.2026, управляющий: письма, которые он не открывал, в ящике уже прочитаны):
            // заведение — это разбор, а не чтение; правило — `MarkThreadRead`.
        }
        // Письма с тем же номером, которые кандидату не достались (наши ответы, «ч.2» до разбора), тоже к ТС.
        $this->link->forVehicle($vehicle, $files);
    }

    /**
     * ТС завели руками, а цепочка о ней уже ждала в «Из писем» — она заводится вместе с ТС: письма к делу,
     * из «Ждут» уходит. Письма о заведённой ТС цепочку не начинают (`ChainBuilder::known`), так что остаётся
     * только этот случай: ТС появилась позже первого письма.
     */
    public function forVehicle(Vehicle $vehicle): int
    {
        // Выданная и отменённая не в счёт: письмо о той же машине — новый заезд, ему место в «Из писем» (как в `ChainBuilder::known`).
        if ($vehicle->state->isFinal()) {
            return 0;
        }
        $candidates = $this->openFor($vehicle);
        foreach ($candidates as $candidate) {
            $this->attach($candidate, $vehicle);
        }
        if ($candidates->isNotEmpty()) {
            Nav::forgetStaffCounts();
        }

        return $candidates->count();
    }

    /**
     * Цепочка ждёт, а её ТС уже заведена: письма легли к ТС сами, и цепочка осталась в «Из писем» (30.12.2026, прицеп Bonum
     * 5891/046/00622/26: «914221» модели прочиталось вторым номером). Та же ТС — по `existing`, а у письма с двумя номерами — по VIN
     * всех писем цепочки: «выдать ТС А и Б» с VIN одной из них сюда не попадёт, если VIN у писем разные или чужой. Часы парковки.
     */
    public function sweep(): int
    {
        $done = 0;
        foreach (Candidate::withoutGlobalScope(City::SCOPE)->where('scope', Scope::Park)->where('state', CandidateState::New)->with('messages.thread')->get() as $candidate) {
            $vehicles = $candidate->threads()->pluck('vehicle_id')->unique();
            if ($vehicles->count() !== 1 || ! $vehicles->first() || ! ($vehicle = Vehicle::withoutGlobalScope(City::SCOPE)->find($vehicles->first()))) {
                continue;
            }
            $vins = $candidate->messages->flatMap(fn ($m) => $m->keys())->filter(fn (string $k) => str_starts_with($k, 'vin:'))->map(fn (string $k) => substr($k, 4))->unique()->values();
            if ($this->existing($candidate)?->is($vehicle) || ($vehicle->vin && $vins->all() === [strtoupper($vehicle->vin)])) {
                $this->attach($candidate, $vehicle);
                $done++;
            }
        }
        if ($done) {
            Nav::forgetStaffCounts();
        }

        return $done;
    }

    /** ТС с тем же номером убытка, VIN или госномером, не выданная и не отменённая. */
    public function existing(Candidate $candidate): ?Vehicle
    {
        $live = fn () => Vehicle::withoutGlobalScope(City::SCOPE)->whereNotIn('state', [VehicleState::Released, VehicleState::Cancelled])->latest();
        $vin = Vin::full((string) $candidate->value('vin'));
        $plate = Patterns::plateKey($candidate->value('plate'));

        return ($candidate->code ? $live()->whereCar('claim_ref_key', Vehicle::keyFor($candidate->code))->first() : null)
            ?? ($vin ? $live()->whereCar('vin', $vin)->first() : null)
            ?? ($plate ? $live()->whereCar('plate', $plate)->first() : null);
    }

    /**
     * Ждущие цепочки стоянки с тождеством этой ТС: грубо запросом, точно — тем же `Code::key`.
     * Архив («Не заявка») не трогаем: это решение человека, и письма там заморожены.
     *
     * @return Collection<int, Candidate>
     */
    private function openFor(Vehicle $vehicle): Collection
    {
        $plate = Patterns::plateKey($vehicle->plate);
        if (! $vehicle->ref_key && ! $vehicle->vin && ! $plate) {
            return collect();
        }

        return Candidate::withoutGlobalScope(City::SCOPE)->where('scope', Scope::Park)->where('state', CandidateState::New)
            ->where(function ($q) use ($vehicle, $plate) {
                $q->whereRaw('false');
                if ($vehicle->ref_key) {
                    $q->orWhereRaw("lower(regexp_replace(coalesce(code, ''), '[^[:alnum:]]', '', 'g')) = ?", [$vehicle->ref_key]);
                }
                if ($vehicle->vin) {
                    $q->orWhereRaw("upper(extracted->'vin'->>'value') = ?", [$vehicle->vin]);
                }
                if ($plate) {
                    $q->orWhereRaw("upper(replace(extracted->'plate'->>'value', ' ', '')) = ?", [$plate]);
                }
            })->get()
            ->filter(fn (Candidate $c) => ($vehicle->ref_key && $c->code && Vehicle::keyFor($c->code) === $vehicle->ref_key)
                || ($vehicle->vin && $c->value('vin') && strtoupper((string) $c->value('vin')) === $vehicle->vin)
                || ($plate && Patterns::plateKey($c->value('plate')) === $plate))
            ->values();
    }
}
