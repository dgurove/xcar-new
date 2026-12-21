<?php

namespace App\Park\Actions;

use App\Park\Events\DropoffFormSubmitted;
use App\Park\EventType;
use App\Park\Pass;
use App\Park\Request;
use App\Park\RequestState;
use App\Park\RequestType;
use App\Park\Vehicle;
use App\Support\Ago;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Анкета собственника по ссылке из ответа на заявку на приём (21.12.2026, владелец). Собственник или его представитель
 * пишет себя (ФИО, телефон, почта) и, если машину везёт не он, водителя (ФИО, телефон), выбирает день. Первая отправка
 * заводит пропуск на сдачу: QR сразу на экране и на почте, страховой — кто привезёт, только ФИО, с просьбой подтвердить.
 * Подтверждение приём не держит: пропуск рабочий сразу. День — в план открытой заявки на приём, стоянка видит, кого ждать.
 * Правка: страховой пишем снова, только если сменились люди; QR на почту — на новый адрес.
 */
final class SubmitDropoffForm
{
    public function __construct(private ParkLetter $letters, private MailPass $mail) {}

    /** @param array{name: string, phone: string, email: string, driver_name?: ?string, driver_phone?: ?string, pickup_on: string} $data */
    public function __invoke(Vehicle $vehicle, array $data): Pass
    {
        $fields = [
            'name' => $data['name'], 'phone' => $data['phone'], 'email' => mb_strtolower($data['email']),
            'driver_name' => ($data['driver_name'] ?? null) ?: null, 'driver_phone' => ($data['driver_name'] ?? null) ? ($data['driver_phone'] ?? null) : null,
            'pickup_on' => $data['pickup_on'],
        ];
        [$pass, $before, $emailBefore] = DB::transaction(function () use ($vehicle, $fields) {
            // Под замком ТС: двойное нажатие не заводит два пропуска.
            Vehicle::whereKey($vehicle->id)->lockForUpdate()->first();
            $pass = $vehicle->intakePass();
            if ($pass?->used_at) {
                throw ValidationException::withMessages(['name' => 'ТС уже принято']);
            }
            $before = $pass ? [$pass->name, $pass->driver_name] : null;
            $emailBefore = $pass?->email;
            if ($pass) {
                $pass->update($fields);
            } else {
                do {
                    $code = Pass::freshCode();
                } while (Pass::where('code', $code)->exists());
                $pass = Pass::create($fields + ['vehicle_id' => $vehicle->id, 'kind' => Pass::INTAKE, 'code' => $code, 'submitted_at' => now()]);
            }
            // День приезда — в план заявки на приём (12:00, как день без времени на стоянке).
            Request::where('vehicle_id', $vehicle->id)->where('type', RequestType::Intake)->whereIn('state', RequestState::open())
                ->update(['planned_at' => $pass->pickup_on?->copy()->setTime(12, 0)]);

            return [$pass, $before, $emailBefore];
        });

        $people = [$pass->name, $pass->driver_name];
        if ($before !== $people || ! $emailBefore || $pass->wasChanged('pickup_on')) {
            $vehicle->log(EventType::DropoffForm, null, array_filter(['name' => $pass->name, 'driver' => $pass->driver_name, 'date' => Ago::day($pass->pickup_on)]));
        }
        // Страховой — только когда сменились люди: день её не касается.
        if ($before !== $people) {
            $message = $this->letters->toVendor($vehicle, 'dropoff-check', ['bringer' => self::bringer($pass)]);
            $pass->update(['request_message_id' => $message?->id ?? $pass->request_message_id]);
        }
        if (! $emailBefore || $emailBefore !== $pass->email) {
            ($this->mail)($pass);
        }
        if (! $before) {
            DropoffFormSubmitted::dispatch($pass);
        }

        return $pass;
    }

    /** Кто привезёт словами письма страховой: имена не склоняются, поэтому через запятую. */
    public static function bringer(Pass $pass): string
    {
        return $pass->driver_name
            ? 'ТС привезёт водитель '.$pass->driver_name.".\nСобственник ".$pass->name.'.'
            : 'ТС привезёт собственник '.$pass->name.'.';
    }
}
