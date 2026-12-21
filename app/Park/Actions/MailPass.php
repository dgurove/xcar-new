<?php

namespace App\Park\Actions;

use App\Mail\Actions\StoreOutboxFile;
use App\Park\Pass;
use App\Park\PassCover;
use App\Park\PassQr;
use App\Support\Surface;

/**
 * Пропуск на почту: брендовое письмо, QR и знак XCAR — картинками в теле по Content-ID. Сдача — собственнику, получение —
 * покупателю; `ready` — страховая подтвердила покупателя, тот же QR с «Можно забирать» (21.12.2026: письмо пропуска обещает,
 * что код заработает после подтверждения, — о подтверждении сообщаем).
 */
final class MailPass
{
    public function __construct(private ParkLetter $letters, private StoreOutboxFile $outbox) {}

    /** `to` — другой адрес («Отправить на почту» → «Другая почта»): пропуск и его `mailed_at` не меняются. */
    public function __invoke(Pass $pass, bool $ready = false, ?string $to = null): bool
    {
        $pass->loadMissing(['vehicle.yard.settlement', 'vehicle']);
        $vehicle = $pass->vehicle;
        $qr = $this->outbox->put('qr-'.$pass->code.'.png', PassQr::png($pass));
        $logo = $this->outbox->put('xcar.png', (string) file_get_contents(public_path('images/xcar-mail.png')));
        $cid = ['qr' => 'qr-'.strtolower($pass->code).'@xcar.ru', 'logo' => 'logo@xcar.ru'];
        $inline = [$qr => $cid['qr'], $logo => $cid['logo']];
        // Обложка — та же, что на странице: фото, знак и название картинкой (`PassCover`); нет кадра — без неё.
        if ($cover = PassCover::jpeg($vehicle)) {
            $cid['cover'] = 'cover-'.strtolower($pass->code).'@xcar.ru';
            $inline[$this->outbox->put('ts-'.$pass->code.'.jpg', $cover)] = $cid['cover'];
        }
        // Значки строки «Маршрут в картах», как на странице.
        foreach (['place', 'next'] as $icon) {
            $cid[$icon] = $icon.'@xcar.ru';
            $inline[$this->outbox->put($icon.'.png', (string) file_get_contents(public_path('images/mail/'.$icon.'.png')))] = $cid[$icon];
        }
        $page = $pass->isIntake() ? '/dropoff/'.$vehicle->dropoff_code : '/pickup/'.$vehicle->pickup_code;
        $html = view('emails.pass', ['pass' => $pass, 'ready' => $ready, 'cid' => $cid, 'pageUrl' => Surface::Site->url($page)])->render();
        $subject = match (true) {
            $pass->isIntake() => 'QR-код для въезда на стоянку: ',
            $ready => 'Можно забирать ТС: ',
            default => 'QR-код для получения ТС: ',
        };
        $message = $this->letters->toBuyer($vehicle, $to ?? $pass->email, $subject.$vehicle->titleWithYear(), $html, $inline);
        if ($message && ($to === null || $to === $pass->email)) {
            $pass->update(['mailed_at' => now()]);
        }

        return (bool) $message;
    }
}
