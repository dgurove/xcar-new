<?php

namespace App\Park;

use App\Mail\Message;
use App\Offers\Deal;
use App\Support\Ago;
use App\Support\FastAttributes;
use App\Support\Surface;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Пропуск с QR, двух видов (`kind`). **Получение** (`release`): анкета покупателя по ссылке `Vehicle::pickupUrl()`;
 * работает после подтверждения страховой (`confirmed_at`), гаснет при выдаче (`used_at`), отказе покупателя или «не
 * покупатель» (`revoked_at`); живой у ТС один — `Vehicle::pass()`. **Сдача** (`intake`, 21.12.2026): анкета собственника по
 * ссылке `Vehicle::dropoffUrl()` — сам собственник или его представитель (`name`, `phone`, `email`) и водитель, если везёт
 * не он (`driver_*`), день приезда — `pickup_on`; работает сразу, гаснет приёмом ТС; живой — `Vehicle::intakePass()`.
 */
#[Fillable(['vehicle_id', 'kind', 'code', 'name', 'phone', 'email', 'driver_name', 'driver_phone', 'pickup_on', 'submitted_at', 'confirmed_at', 'confirmed_by', 'confirm_note',
    'request_message_id', 'mailed_at', 'used_at', 'used_by', 'revoked_at', 'revoke_reason', 'deal_id', 'planned_at'])]
class Pass extends Model
{
    use FastAttributes;

    protected $table = 'park_passes';

    public const RELEASE = 'release';

    public const INTAKE = 'intake';

    /** Crockford base32 без I, L, O, U: код читают глазами и вводят руками, путать нечего. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    protected function casts(): array
    {
        return ['pickup_on' => 'date', 'planned_at' => 'datetime', 'submitted_at' => 'datetime', 'confirmed_at' => 'datetime', 'mailed_at' => 'datetime', 'used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** Случайный код в 20 знаков (100 бит): и для пропуска, и для ссылки на анкету. */
    public static function freshCode(): string
    {
        $code = '';
        foreach (str_split(random_bytes(20)) as $byte) {
            $code .= self::ALPHABET[ord($byte) & 31];
        }

        return $code;
    }

    /** Код из того, что прочитал сканер или ввёл человек: адрес пропуска или голый код, любой регистр. */
    public static function codeFrom(string $scanned): ?string
    {
        $s = strtoupper(trim($scanned));
        if (preg_match('~/P/([0-9A-Z]{20})(?:[/?#]|$)~', $s, $m) || preg_match('~^([0-9A-Z]{20})$~', $s, $m)) {
            return $m[1];
        }

        return null;
    }

    public static function byCode(string $scanned): ?self
    {
        $code = self::codeFrom($scanned);

        return $code ? self::where('code', $code)->first() : null;
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** Пропуск по сделке XCAR (18.10.2026): выдан нами, подтверждён самой сделкой — анкеты и страховой у него нет. */
    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function isDeal(): bool
    {
        return $this->deal_id !== null;
    }

    public function isIntake(): bool
    {
        return $this->kind === self::INTAKE;
    }

    /** Кто привезёт: водитель, если указан, иначе сам собственник или его представитель. */
    public function bringer(): string
    {
        return $this->driver_name ?: $this->name;
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function requestMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'request_message_id');
    }

    /** Адрес в QR — заглавными: так QR кодируется буквенно-цифровым режимом, модули крупнее, старые камеры читают. */
    public function qrText(): string
    {
        return strtoupper(Surface::Site->url('/p/'.$this->code));
    }

    public function url(): string
    {
        return Surface::Site->url('/p/'.$this->code);
    }

    public function isLive(): bool
    {
        return ! $this->revoked_at && ! $this->used_at;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /** Состояние словом и тоном: для анкеты, страницы скана и сканера. */
    public function status(): array
    {
        if ($this->isIntake()) {
            return match (true) {
                (bool) $this->used_at => ['ТС принято', 'closed'],
                (bool) $this->revoked_at => ['Недействителен', 'danger'],
                default => [$this->awaited() ?? 'Можно привозить', 'open'],
            };
        }

        return match (true) {
            (bool) $this->used_at => ['Выдан', 'closed'],
            (bool) $this->revoked_at => ['Недействителен', 'danger'],
            $this->isDeal(), $this->isConfirmed() => ['Можно забирать', 'open'],
            default => ['Ждём подтверждения страховой', 'urgent'],
        };
    }

    /** «Ждём сегодня», «Ждём во вторник, 22 декабря»; день прошёл или не назван — null. */
    public function awaited(): ?string
    {
        $day = $this->pickup_on?->copy()->startOfDay();
        if (! $day || $day->lt(today())) {
            return null;
        }
        if ($day->isToday() || $day->isTomorrow()) {
            return 'Ждём '.($day->isToday() ? 'сегодня' : 'завтра');
        }
        $weekday = ['в понедельник', 'во вторник', 'в среду', 'в четверг', 'в пятницу', 'в субботу', 'в воскресенье'][$day->dayOfWeekIso - 1];

        return 'Ждём '.$weekday.', '.$day->isoFormat('D MMMM');
    }

    /**
     * День словами для людей со стороны (21.12.2026, владелец: «не 23.12, а 23 декабря»): «Среда, 23 декабря», по сделке со
     * временем — «Среда, 23 декабря, 14:00». У сотрудников — по-прежнему «23.12» (`Ago`).
     */
    public function dayWords(): ?string
    {
        $when = $this->planned_at ?? $this->pickup_on;
        if (! $when) {
            return null;
        }
        $text = \Illuminate\Support\Str::ucfirst($when->isoFormat('dddd, D MMMM'));

        return $this->planned_at ? $text.', '.$when->format('H:i') : $text;
    }

    /** Когда заберут словами: анкета — день, сделка — день и время, если менеджер его назвал; иначе null. */
    public function whenLabel(string $day = 'j F'): ?string
    {
        return $this->planned_at?->translatedFormat($day.', H:i') ?? $this->pickup_on?->translatedFormat($day);
    }

    /** «Иванов И. И.» — на странице, которую откроет любой, кто отсканирует код. */
    public function shortName(): string
    {
        return self::shorten($this->name);
    }

    public static function shorten(?string $name): string
    {
        $parts = preg_split('/\s+/u', trim((string) $name)) ?: [];
        $first = array_shift($parts) ?? '';

        return trim($first.' '.implode(' ', array_map(fn ($p) => mb_substr($p, 0, 1).'.', $parts)));
    }
}
