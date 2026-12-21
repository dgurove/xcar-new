<?php

namespace App\Http\Park;

use App\Park\Actions\ConfirmBuyer;
use App\Park\Actions\RenewPickupLink;
use App\Park\Actions\SendDropoffLink;
use App\Park\Actions\SendPickupLink;
use App\Park\Pass;
use App\Park\Vehicle;
use App\Support\Ago;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Выдача по QR, сторона парковки: проверка отсканированного кода при выдаче, «Страховая подтвердила»,
 * «Не покупатель», ссылка на анкету: завести, отправить страховой, отключить и выдать новую. Сама выдача — RequestController::release.
 */
class PassController
{
    /** Что за код отсканировали: подходит ли для этой ТС и подтверждён ли покупатель. Ответ — плашка сканера. */
    public function check(Request $request, Vehicle $vehicle)
    {
        $pass = Pass::byCode((string) $request->input('code'));
        $pass?->load(['vehicle.yard', 'vehicle']);
        $when = fn (Pass $p) => Str::ucfirst(implode(', ', array_filter([$p->isDeal() ? 'по сделке XCAR' : null, ($w = $p->whenLabel()) ? 'заберёт '.$w : null, 'сверить с паспортом'])));

        $kind = self::intake($request) ? Pass::INTAKE : Pass::RELEASE;
        // Приём по QR (21.12.2026): пропуск на сдачу этой ТС — сразу можно принимать, подтверждение страховой не нужно.
        if ($pass && $pass->kind !== $kind && $pass->vehicle_id === $vehicle->id) {
            return response()->json(['status' => 'other', 'title' => $pass->isIntake() ? 'Это пропуск на сдачу' : 'Это пропуск на получение', 'person' => $pass->name, 'text' => 'Нужен другой QR-код']);
        }
        if ($pass && $pass->isIntake() && $pass->vehicle_id === $vehicle->id) {
            return response()->json(match (true) {
                (bool) $pass->used_at => ['status' => 'used', 'title' => 'По этому QR ТС уже принято', 'person' => $pass->bringer(), 'text' => Ago::day($pass->used_at, true)],
                (bool) $pass->revoked_at => ['status' => 'revoked', 'title' => 'Пропуск погашен', 'person' => $pass->bringer(), 'text' => $pass->revoke_reason ?: 'Анкету заполнили заново'],
                default => ['status' => 'ok', 'code' => $pass->code, 'name' => $pass->bringer(), 'title' => 'Можно принимать', 'person' => $pass->bringer(),
                    'text' => Str::ucfirst(implode(', ', array_filter([$pass->driver_name ? 'водитель, собственник '.$pass->name : 'собственник', ($w = $pass->whenLabel()) ? 'привезёт '.$w : null, 'сверить с паспортом'])))],
            });
        }

        return response()->json(match (true) {
            ! $pass => ['status' => 'unknown', 'title' => 'Это не пропуск XCAR', 'text' => 'Нужен QR-код из письма'],
            $pass->vehicle_id !== $vehicle->id => ['status' => 'other', 'title' => 'QR для другого ТС', 'person' => $pass->vehicle->titleWithYear(),
                'text' => $pass->vehicle->yard ? 'Парковка '.$pass->vehicle->yard->name : '', 'url' => '/cars/'.$pass->vehicle_id],
            (bool) $pass->used_at => ['status' => 'used', 'title' => 'По этому QR ТС уже выдано', 'person' => $pass->name, 'text' => Ago::day($pass->used_at, true)],
            (bool) $pass->revoked_at => ['status' => 'revoked', 'title' => 'Пропуск погашен', 'person' => $pass->name, 'text' => $pass->revoke_reason ?: 'Покупатель сменился'],
            ! $pass->isConfirmed() => ['status' => 'unconfirmed', 'code' => $pass->code, 'name' => $pass->name, 'title' => 'Страховая не подтвердила',
                'person' => $pass->name, 'text' => $when($pass)],
            default => ['status' => 'ok', 'code' => $pass->code, 'name' => $pass->name, 'title' => 'Можно выдавать', 'person' => $pass->name, 'text' => $when($pass)],
        });
    }

    public function confirm(Request $request, Vehicle $vehicle, ConfirmBuyer $confirm)
    {
        $pass = self::intake($request) ? $vehicle->intakePass() : $vehicle->pass();
        abort_unless($pass?->isLive(), 404);
        $confirm($pass, $request->user());

        return back()->with('toast', $pass->isIntake() ? 'Отметили: страховая подтвердила' : 'Покупатель подтверждён');
    }

    /** «Не покупатель» / «Не тот человек»: пропуск гаснет, страховой сама уходит новая ссылка. */
    public function reject(Request $request, Vehicle $vehicle, ConfirmBuyer $confirm)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $pass = self::intake($request) ? $vehicle->intakePass() : $vehicle->pass();
        abort_unless($pass?->isLive(), 404);
        $sent = $confirm->reject($pass, $request->user(), $data['reason']);

        return back()->with('toast', $sent ? 'Пропуск погашен, новая ссылка ушла страховой' : 'Пропуск погашен');
    }

    public function link(Request $request, Vehicle $vehicle, SendPickupLink $pickup, SendDropoffLink $dropoff)
    {
        $sent = self::intake($request) ? $dropoff->send($vehicle, null, $request->user()) : $pickup->send($vehicle, null, $request->user());

        return back()->with('toast', $sent ? 'Ссылка отправлена страховой' : 'Не нашли, кому писать: нет письма страховой и адреса у вендора');
    }

    /** Завести ссылку, не отправляя: скопировать и переслать самим. */
    public function create(Request $request, Vehicle $vehicle)
    {
        self::intake($request) ? $vehicle->dropoffUrl() : $vehicle->pickupUrl();

        return back()->with('toast', 'Ссылка готова');
    }

    public function renew(Request $request, Vehicle $vehicle, RenewPickupLink $renew)
    {
        $renew($vehicle, $request->user(), self::intake($request) ? Pass::INTAKE : Pass::RELEASE);

        return back()->with('toast', 'Прежняя ссылка отключена, новая готова');
    }

    /** Анкета собственника (сдача) — `kind=intake` у формы; без него — анкета покупателя, как было. */
    private static function intake(Request $request): bool
    {
        return $request->input('kind') === Pass::INTAKE;
    }
}
