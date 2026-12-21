<?php

namespace App\Park\Actions;

use App\Park\Events\BuyerFormSubmitted;
use App\Park\EventType;
use App\Park\Pass;
use App\Park\Vehicle;
use App\Support\Ago;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Анкета покупателя по ссылке. Первая отправка заводит пропуск: QR сразу на экране и на почте, страховой — кто заберёт,
 * только ФИО, с просьбой подтвердить (21.12.2026, владелец: «без телефона и почты»). Правка до подтверждения меняет данные,
 * и при новом имени запрос уходит заново; после подтверждения меняется только дата — подтверждали человека, а не день.
 */
final class SubmitBuyerForm
{
    public function __construct(private ParkLetter $letters, private MailPass $mail) {}

    /** @param array{name?: string, phone?: string, email?: string, pickup_on: string} $data */
    public function __invoke(Vehicle $vehicle, array $data): Pass
    {
        $identity = fn (?Pass $p) => $p ? [$p->name, $p->email, $p->pickup_on?->toDateString()] : null;
        [$pass, $before, $locked] = DB::transaction(function () use ($vehicle, $data, $identity) {
            // Под замком ТС: двойное нажатие не заводит два пропуска.
            Vehicle::whereKey($vehicle->id)->lockForUpdate()->first();
            $pass = $vehicle->pass();
            if ($pass?->used_at) {
                throw ValidationException::withMessages(['name' => 'ТС уже выдано']);
            }
            $locked = (bool) $pass?->isConfirmed();
            $fields = $locked ? ['pickup_on' => $data['pickup_on']] : [
                'name' => $data['name'], 'phone' => $data['phone'], 'email' => mb_strtolower($data['email']), 'pickup_on' => $data['pickup_on'],
            ];
            $before = $identity($pass);
            if ($pass) {
                $pass->update($fields);
            } else {
                do {
                    $code = Pass::freshCode();
                } while (Pass::where('code', $code)->exists());
                $pass = Pass::create($fields + ['vehicle_id' => $vehicle->id, 'kind' => Pass::RELEASE, 'code' => $code, 'submitted_at' => now()]);
            }

            return [$pass, $before, $locked];
        });
        $after = $identity($pass->fresh());
        if ($before === $after) {
            return $pass;
        }
        $emailBefore = $before[1] ?? null;

        $vehicle->log(EventType::BuyerForm, null, ['name' => $pass->name, 'date' => Ago::day($pass->pickup_on)]);
        // Страховой — только пока не подтвердила и только новое имя: почта и день её не касаются.
        if (! $locked && ($before[0] ?? null) !== $pass->name) {
            $message = $this->letters->toVendor($vehicle, 'buyer-check', ['buyer_name' => $pass->name]);
            $pass->update(['request_message_id' => $message?->id ?? $pass->request_message_id]);
        }
        // QR на почту — при первой отправке и на новый адрес; смена даты письма не шлёт, пропуск тот же.
        if (! $emailBefore || $emailBefore !== $pass->email) {
            ($this->mail)($pass);
        }
        BuyerFormSubmitted::dispatch($pass);

        return $pass;
    }
}
