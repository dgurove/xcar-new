<?php

namespace App\Http\Site;

use App\Media\MediaUrl;
use App\Park\Actions\MailPass;
use App\Park\Actions\SubmitBuyerForm;
use App\Park\Actions\SubmitDropoffForm;
use App\Park\EventType;
use App\Park\Pass;
use App\Park\PassQr;
use App\Park\Vehicle;
use App\Park\VehicleEvent;
use App\Park\VehicleState;
use App\Support\Phone;
use App\Support\Surface;
use App\Users\Section;
use Illuminate\Http\Request;

/**
 * Анкеты и пропуска стоянки, сторона человека (без входа). `/pickup/{код ТС}` — анкета покупателя (получение),
 * `/dropoff/{код ТС}` — анкета собственника (сдача, 21.12.2026); после отправки — пропуск с QR. Вид у маршрута — `kind`
 * (`defaults` в `routes/web.php`). `/p/{код пропуска}` — то, что открывается камерой телефона по QR: пояснение для
 * человека, а вошедшему сотруднику парковки — сразу дело ТС с кодом.
 */
class PickupController
{
    public function show(string $code, string $kind = Pass::RELEASE)
    {
        $vehicle = $this->vehicle($code, $kind);
        $pass = $kind === Pass::INTAKE ? $vehicle->intakePass() : $vehicle->pass();
        $editing = request()->query('edit');

        $photo = self::photo($vehicle);
        if ($pass && ! $editing) {
            return view('site.pickup.pass', ['vehicle' => $vehicle, 'pass' => $pass, 'qr' => PassQr::svg($pass), 'kind' => $kind, 'photo' => $photo,
                'path' => $this->path($vehicle, $kind)]);
        }

        return view('site.pickup.form', ['vehicle' => $vehicle, 'pass' => $pass, 'kind' => $kind, 'photo' => $photo, 'path' => $this->path($vehicle, $kind),
            'dateOnly' => $pass?->isConfirmed() && $kind === Pass::RELEASE, 'closed' => ! $this->open($vehicle, $kind)]);
    }

    public function store(Request $request, string $code, SubmitBuyerForm $buyer, SubmitDropoffForm $owner, string $kind = Pass::RELEASE)
    {
        $vehicle = $this->vehicle($code, $kind);
        $back = $this->path($vehicle, $kind);
        // Приманка для роботов: людям поле не видно.
        if (filled($request->input('website'))) {
            return redirect($back);
        }
        if (! $this->open($vehicle, $kind)) {
            return redirect($back);
        }
        // Согласие — строкой над «Получить QR-код» (нажатие и есть согласие), в форме — скрытым полем.
        $intake = $kind === Pass::INTAKE;
        $dateOnly = ! $intake && (bool) $vehicle->pass()?->isConfirmed();
        // Фамилия, имя и отчество — тремя полями, все обязательны (21.12.2026, владелец: «будут просто писать „Ваня“ и всё»);
        // в пропуске — одной строкой ФИО (`name`, `driver_name`), как было.
        $word = ['required', 'string', 'min:2', 'max:60', "regex:/^\\p{L}[\\p{L}\\s'’.\\-]*$/u"];
        $phone = ['required', 'string', 'max:20', 'regex:/^[\d\s()+\-]{10,20}$/'];
        $driver = $intake && $request->input('who') === 'driver';
        $fio = fn (string $p) => [$p.'last_name' => $word, $p.'first_name' => $word, $p.'middle_name' => $word];
        $said = fn (string $p, string $whose) => [
            $p.'last_name' => 'Нужна фамилия'.$whose, $p.'first_name' => 'Нужно имя'.$whose, $p.'middle_name' => 'Нужно отчество'.$whose,
        ];
        $data = $request->validate(($dateOnly ? [] : $fio('') + [
            'phone' => $phone,
            'email' => ['required', 'email:rfc', 'max:160'],
            'consent' => ['accepted'],
        ]) + ($driver ? $fio('driver_') + ['driver_phone' => $phone] : []) + [
            'pickup_on' => ['required', 'date', 'after_or_equal:today', 'before:+6 months'],
        ], $said('', '') + $said('driver_', ' водителя') + [
            'phone.required' => 'Нужен телефон', 'driver_phone.required' => 'Нужен телефон водителя',
            'email.required' => 'Нужна почта',
            'email.email' => 'Почта с ошибкой', 'pickup_on.required' => 'Нужен день приезда', 'pickup_on.before' => 'Нужна дата в ближайшие полгода',
            'phone.regex' => 'Номер телефона с ошибкой', 'driver_phone.regex' => 'Номер телефона с ошибкой',
            'pickup_on.after_or_equal' => 'Нужна дата не раньше сегодня',
            'consent.accepted' => 'Нужно согласие на обработку данных',
        ]);
        foreach (['' => 'name', 'driver_' => 'driver_name'] as $p => $key) {
            if (isset($data[$p.'last_name'])) {
                $data[$key] = collect([$data[$p.'last_name'], $data[$p.'first_name'], $data[$p.'middle_name']])
                    ->map(fn ($w) => preg_replace('/\s+/u', ' ', trim($w)))->implode(' ');
            }
        }
        foreach (['phone', 'driver_phone'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = Phone::normalize($data[$key]) ?? trim($data[$key]);
            }
        }
        $intake ? $owner($vehicle, $data) : $buyer($vehicle, $data);

        return redirect($back);
    }

    /** «Отправить на почту» (шторка): на почту из анкеты или на другую — её вписывают тут же, пропуск она не меняет. */
    public function resend(Request $request, string $code, MailPass $mail, string $kind = Pass::RELEASE)
    {
        $vehicle = $this->vehicle($code, $kind);
        $pass = $kind === Pass::INTAKE ? $vehicle->intakePass() : $vehicle->pass();
        abort_unless($pass?->isLive(), 404);
        $data = $request->validate([
            'to' => ['nullable', 'in:same,other'],
            'email' => ['required_if:to,other', 'nullable', 'email:rfc', 'max:160'],
        ], ['email.required_if' => 'Нужен адрес', 'email.email' => 'Адрес с ошибкой']);
        $to = ($data['to'] ?? 'same') === 'other' ? mb_strtolower(trim($data['email'])) : $pass->email;
        $mail($pass, to: $to);

        return redirect($this->path($vehicle, $kind))->with('toast', 'Отправили на '.$to);
    }

    /** QR отсканировали обычной камерой телефона. */
    public function scanned(Request $request, string $code)
    {
        $pass = Pass::byCode($code)?->load(['vehicle.yard.settlement', 'vehicle']);
        $user = $request->user();
        if ($pass && $user?->canAccess(Section::Park)) {
            // Пропуск на сдачу — сразу окно приёма с кодом; на получение — дело с кодом в форме выдачи.
            $case = '/cars/'.$pass->vehicle_id;

            return redirect()->away(Surface::Park->url($pass->isIntake() ? $case.'?window='.rawurlencode($case.'/window/intake?pass='.$pass->code) : $case.'?pass='.$pass->code));
        }

        return view('site.pickup.scanned', ['pass' => $pass, 'photo' => $pass ? self::photo($pass->vehicle) : null]);
    }

    /**
     * QR-код по ссылке, без анкеты (`/pass/{код пропуска}`): пропуск по сделке XCAR (18.10.2026: менеджер отправил получателю)
     * и «Поделиться» с любого пропуска (21.12.2026: собственник — водителю, покупатель — тому, кто поедет). Без входа: код в 100 бит и есть ключ. Тот же вид, без «Изменить» и почты.
     */
    public function dealPass(string $code)
    {
        $pass = Pass::where('code', strtoupper($code))->with(['vehicle.yard.settlement', 'vehicle'])->first();
        abort_unless($pass, 404);
        abort_if($pass->revoked_at, response()->view('site.pickup.gone', ['kind' => $pass->kind], 410));

        return view('site.pickup.pass', ['vehicle' => $pass->vehicle, 'pass' => $pass, 'qr' => PassQr::svg($pass), 'deal' => true,
            'kind' => $pass->kind, 'photo' => self::photo($pass->vehicle), 'path' => null]);
    }

    /**
     * Фото ТС для обложки анкеты и QR-кода (21.12.2026, владелец: «вместо госномера фото, как в App Store»): главный кадр
     * предложения (его отобрали для продажи), иначе первый свой кадр ТС — из писем страховой. Кадры отдаются без входа.
     */
    public static function photo(Vehicle $vehicle): ?string
    {
        $media = $vehicle->offer?->mainPhoto() ?? $vehicle->mainPhoto();

        return $media ? MediaUrl::for($media, 'w960') : null;
    }

    private function vehicle(string $code, string $kind): Vehicle
    {
        $intake = $kind === Pass::INTAKE;
        $vehicle = Vehicle::where($intake ? 'dropoff_code' : 'pickup_code', strtoupper($code))->with(['yard.settlement', 'vendor'])->first();
        // Ссылку заменили («Отключить и выдать новую», «Не тот человек») — говорим это, а не «не найдено».
        $renewed = $intake ? EventType::DropoffLinkRenewed : EventType::PickupLinkRenewed;
        if (! $vehicle && VehicleEvent::where('type', $renewed)->where('payload->old', strtoupper($code))->exists()) {
            abort(response()->view('site.pickup.gone', ['kind' => $kind], 410));
        }
        abort_unless($vehicle, 404);

        return $vehicle;
    }

    /** Анкета принимается: сдача — пока ТС ждут, получение — пока она стоит. */
    private function open(Vehicle $vehicle, string $kind): bool
    {
        return $kind === Pass::INTAKE ? $vehicle->state === VehicleState::Expected : $vehicle->state === VehicleState::Stored;
    }

    private function path(Vehicle $vehicle, string $kind): string
    {
        return $kind === Pass::INTAKE ? '/dropoff/'.$vehicle->dropoff_code : '/pickup/'.$vehicle->pickup_code;
    }
}
