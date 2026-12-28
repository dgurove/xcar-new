<?php

namespace App\Offers;

use App\Mail\Direction;
use App\Mail\Message;
use Illuminate\Support\Carbon;

/**
 * Ответ поставщика на «Запись на подписание» (13.11.2026, Альфа по BMW X6 № 2610041185: «Никто не просил запись. На сегодня не
 * записан» → «Есть на 13.11.2026 11,12,13. На какое записать?» → наше «13:00» → «записали» — ни одно письмо не разобрали, шаг
 * так и стоял). Что сказал поставщик последним письмом с входа в шаг:
 * — `booked` «записали» / «записан на …» / «запись подтверждена»: время — из письма, иначе из нашего ответа перед ним («13:00»)
 *   и дня из его предложения («13.11») — кнопка «Запись подтверждена» с этим временем (`x-deal.signing-confirm-sheet`);
 * — `slots` «есть на 13.11 11, 12, 13» или «на 12:00 занято, можем на 13:00» (`instead`) — время «Поставщик предложил другое
 *   время»: само (`OnInsurerReply::signingSlots`, 01.12.2026) или шторкой (`x-deal.signing-slots-sheet`);
 * — `day` «ближайшая запись только на завтра», «на среду» (28.12.2026) — день без часов: менеджера спрашивают, в какой день от него
 *   он сможет (`OnInsurerReply::signingDay`);
 * — `none` «никто не просил запись», «не записан» — ход наш, написать снова.
 * «Не записали» шаг не двигает. Другое время — двигает само (01.12.2026). «Записали» с временем в самом письме, равным тому, о
 * котором просили (`exact`), — тоже само (`OnInsurerReply::signingBooked`, 01.12.2026, владелец по Z691/046/01866/26: «как только
 * нам подтвердили — сразу менеджеру, а то мы письмо пропустили и всё сорвалось; только если система не уверена — спрашивать нас»);
 * иначе решает сотрудник одним нажатием.
 */
final class SigningReply
{
    private const BOOKED = '/запис(?:али|ал|ан[аы]?|ь\s+подтвержд)/u';

    /** @param  list<Carbon>  $slots */
    /** `exact` — время «записали» названо в самом письме поставщика, а не выведено из нашего письма. `asked` — о каком просили. */
    private function __construct(public readonly string $kind, public readonly Message $message, public readonly ?Carbon $at = null, public readonly array $slots = [],
        public readonly bool $exact = false, public readonly ?Carbon $asked = null, public readonly ?Carbon $day = null) {}

    public static function of(Deal $deal): ?self
    {
        $position = $deal->offer?->position();
        if (! $position || ! Signing::confirmable($position->stage)) {
            return null;
        }
        $letters = Message::whereHas('thread', fn ($t) => $t->where('offer_id', $deal->offer_id))
            ->where('date_at', '>=', $position->entered_at?->copy()->subDay() ?? now()->subWeek())
            ->orderBy('date_at')->get();
        // Автоответ («я отсутствую на рабочем месте») — не ответ: он не закрывает собой настоящий (25.11.2026, 2610071465). «Записали…»
        // засчитывается и за сутки до входа в шаг: сотрудник написал поставщику руками раньше письма шага, ответ пришёл до него
        // (2611134025: «Записали на 23 число в 11:00» в 16:47:16, письмо шага в 16:47:58).
        $theirs = $letters->filter(fn (Message $m) => $m->direction === Direction::In && ! $m->isAutomatic()
            && ($m->date_at >= $position->entered_at || preg_match(self::BOOKED, self::own($m))));
        $last = $theirs->last();
        if (! $last) {
            return null;
        }
        $text = self::own($last);
        $base = $last->date_at ?? now();
        // Наше письмо перед ответом и день, о котором просили: из него, иначе выбранное время или названное менеджером.
        $ours = $letters->filter(fn (Message $m) => $m->direction === Direction::Out && $m->date_at < $last->date_at)->last();
        $asked = ($ours ? self::date(self::own($ours), $base) : null) ?? $deal->signing_at?->copy()->timezone('Europe/Moscow')
            ?? Signing::days($deal, past: true)?->first() ?? Signing::wish($deal, past: true)?->first();
        // День, о котором и просили, — не «другой»: нужно время, решает сотрудник.
        if (($day = self::nearestDay($text, $base)) && ! self::offered($text, $base) && ! Signing::days($deal, past: true)?->contains(fn (Carbon $d) => $d->isSameDay($day))) {
            return new self('day', $last, day: $day);
        }
        if (preg_match('/никто\s+не\s+просил|не\s+записан|записи\s+нет|не\s+смогли\s+записать/u', $text)) {
            return new self('none', $last);
        }
        if (preg_match(self::BOOKED, $text)) {
            // «Записали на 11:00» без даты — на день, о котором просили, а не на день письма (01.12.2026).
            $at = self::when($text, $base, $asked);
            $exact = $at !== null;
            if (! $at) {
                // «записали» без времени — на то, что мы назвали последним ответом, в день из его предложения.
                $ours = $letters->filter(fn (Message $m) => $m->direction === Direction::Out && $m->date_at < $last->date_at)->last();
                $offer = $theirs->filter(fn (Message $m) => $m->date_at < $last->date_at)->map(fn (Message $m) => self::offered(self::own($m), $m->date_at))->filter()->last();
                $at = $ours ? self::when(self::own($ours), $base, $offer[0] ?? null) : null;
            }

            // О каком времени просили: выбранное (`signing_at`), иначе названное нашим письмом перед ответом.
            $askedAt = $deal->signing_at?->copy()->timezone('Europe/Moscow') ?? ($ours ? self::when(self::own($ours), $ours->date_at ?? $base) : null);

            return new self('booked', $last, $at, [], $exact, $askedAt);
        }
        if ($slots = self::offered($text, $base)) {
            return new self('slots', $last, null, $slots);
        }
        // «На 12:00 занято, можем предложить на 13:00» (24.11.2026, Альфа; 01.12.2026, владелец: «надо спросить менеджера») —
        // день тот, что мы просили. Спрашивали «есть ли время» (менеджер назвал день, 01.12.2026) — время ответа и без «занято».
        $askedTime = $ours && preg_match('/есть\s+ли\s+(?:свободн\w*\s+)?время/u', self::own($ours));
        if ($slots = self::instead($text, $base, $asked, free: (bool) $askedTime)) {
            return new self('slots', $last, null, $slots);
        }

        return null;
    }

    /**
     * @return list<Carbon> «На 12:00 занято, можем предложить на 13:00», «в 12 не получится, есть 14:00 или 15:30»: отказ от нашего
     *                      времени и своё взамен (только «чч:мм» после «можем / есть / свободно»: «12:00» до него — то, что занято). День — из письма,
     *                      иначе `$day`.
     */
    public static function instead(string $text, Carbon $base, ?Carbon $day, bool $free = false): array
    {
        // `free` — мы спрашивали «есть ли время» (01.12.2026): «Есть 11:00 и 14:00», «можем записать на 12:00» — без отказа.
        if (! ($free || preg_match('/занят|не\s+можем|не\s+получится|нет\s+(?:свободн\w*\s+)?(?:времени|мест|окон)/u', $text))
            || ! preg_match('/(?:можем|можно|могу|есть|свободн\w*)(?:\s+(?:предложить|записать))?(?:\s+(?:только|на|в))*(?:\s+(\d{1,2}\.\d{1,2}(?:\.\d{2,4})?)(?:\s+(?:в|на))?)?\s+((?:\d{1,2}:\d{2}\s*(?:,|или|и|\s)\s*(?:на\s+|в\s+)?)*\d{1,2}:\d{2})/u', $text, $m)) {
            return [];
        }
        // День предложения — у самого времени («есть на 05.12 в 11:00»), иначе тот, что мы просили, иначе первый в письме.
        $day = ($m[1] !== '' ? self::date($m[1], $base) : null) ?? $day ?? self::date($text, $base);
        if (! $day) {
            return [];
        }
        preg_match_all('/(\d{1,2}):(\d{2})/u', $m[2], $h, PREG_SET_ORDER);

        return array_values(array_filter(array_map(fn ($x) => (int) $x[1] >= 7 && (int) $x[1] <= 21
            ? Carbon::create($day->year, $day->month, $day->day, (int) $x[1], (int) $x[2], 0, 'Europe/Moscow') : null, $h)));
    }

    private const WEEKDAYS = ['понедельник' => 1, 'вторник' => 2, 'сред' => 3, 'четверг' => 4, 'пятниц' => 5];

    /**
     * «Ближайшая запись только на завтра», «Ближайшая запись на среду» (Альфа, 14.12 и 24.12.2026) — день без часов, от дня письма. Есть
     * время («только пятница: 12:00, 13:00»), «записали» или день уже прошёл — null.
     */
    public static function nearestDay(string $text, Carbon $base): ?Carbon
    {
        if (preg_match(self::BOOKED, $text) || preg_match('/\d{1,2}:\d{2}/u', $text)
            || ! preg_match('/ближайш\w*\s+(?:свободн\w*\s+)?(?:запись|время|дата|день|окно)[^.!?\n]{0,20}?(послезавтра|завтра|понедельник|вторник|сред[уа]|четверг|пятниц[уа]|\d{1,2}(?:\.\d{1,2}(?:\.\d{2,4})?|\s*(?:-?го\s+)?числ))/u', $text, $m)) {
            return null;
        }
        $from = $base->copy()->timezone('Europe/Moscow')->startOfDay();
        $week = collect(self::WEEKDAYS)->first(fn (int $n, string $word) => str_starts_with($m[1], $word));
        $day = match (true) {
            $m[1] === 'завтра' => $from->copy()->addDay(),
            $m[1] === 'послезавтра' => $from->copy()->addDays(2),
            $week !== null => $from->copy()->addDays((($week - $from->dayOfWeekIso + 6) % 7) + 1),
            default => self::date($m[1], $base),
        };

        return $day && $day->gte(now('Europe/Moscow')->startOfDay()) ? $day : null;
    }

    /** Своё письма без шапки цитаты («Исходное письмо, 12.11.2026 13:32, …», «From: … Sent: …») — её дата не наша. */
    private static function own(Message $m): string
    {
        return preg_split('/\n\s*(?:исходное\s+письмо|from:|sent:|-{3,}|отправлено\s+из|\d{1,2}\.\d{1,2}\.\d{4},?\s+\d{1,2}:\d{2},?\s+\S+.*пишет)/u', mb_strtolower($m->replyText()))[0];
    }

    /** Время в тексте: «13.11 в 13:00», «13.11.2026 13:00», «на 13:00» (день — `$day` или из письма). */
    public static function when(string $text, Carbon $base, ?Carbon $day = null): ?Carbon
    {
        $date = self::date($text, $base) ?? $day;
        // Время — только через двоеточие: «13.11» — это день, а не 13:11.
        if (! preg_match('/(?<![\d.])([01]?\d|2[0-3]):([0-5]\d)(?![\d.])/u', $text, $t)) {
            return null;
        }
        $date ??= $base->copy()->timezone('Europe/Moscow');

        return Carbon::create($date->year, $date->month, $date->day, (int) $t[1], (int) $t[2], 0, 'Europe/Moscow');
    }

    /** @return list<Carbon> «есть на 13.11.2026 11,12,13» — день и часы */
    public static function offered(string $text, Carbon $base): array
    {
        if (! preg_match('/(?:есть|свободн\w*)\s+(?:на\s+)?(\d{1,2}\.\d{1,2}(?:\.\d{2,4})?)\s*(?:в\s+)?((?:\d{1,2}(?:[:.]\d{2})?\s*(?:,|и|\s)\s*)*\d{1,2}(?:[:.]\d{2})?)/u', $text, $m)) {
            return [];
        }
        $day = self::date($m[1], $base);
        if (! $day) {
            return [];
        }
        preg_match_all('/(\d{1,2})(?:[:.](\d{2}))?/u', $m[2], $h, PREG_SET_ORDER);

        return array_values(array_filter(array_map(fn ($x) => (int) $x[1] >= 7 && (int) $x[1] <= 21
            ? Carbon::create($day->year, $day->month, $day->day, (int) $x[1], (int) ($x[2] ?? 0), 0, 'Europe/Moscow') : null, $h)));
    }

    /** «13.11» / «13.11.2026» → день (год — ближайший вперёд от письма). */
    private static function date(string $text, Carbon $base): ?Carbon
    {
        if (! preg_match('/(?<!\d)(\d{1,2})\.(\d{1,2})(?:\.(\d{2,4}))?(?![\d:])/u', $text, $d) || (int) $d[2] < 1 || (int) $d[2] > 12 || (int) $d[1] < 1 || (int) $d[1] > 31) {
            // «Записали на 23 число в 11:00» (25.11.2026, 2611134025): день без месяца — ближайшее такое число от письма.
            if (preg_match('/(?<!\d)([12]?\d|3[01])\s*(?:-?го\s+)?числ/u', $text, $n) && (int) $n[1] >= 1) {
                $day = $base->copy()->timezone('Europe/Moscow')->startOfDay();
                $at = $day->copy()->day(min((int) $n[1], $day->daysInMonth));

                if ($at->gte($day)) {
                    return $at;
                }
                $next = $day->copy()->startOfMonth()->addMonth();

                return $next->day(min((int) $n[1], $next->daysInMonth));
            }

            return null;
        }
        $year = isset($d[3]) ? ((int) $d[3] < 100 ? 2000 + (int) $d[3] : (int) $d[3]) : (int) $base->copy()->timezone('Europe/Moscow')->year;

        return Carbon::create($year, (int) $d[2], (int) $d[1], 0, 0, 0, 'Europe/Moscow');
    }

    /** Строка в шаге: «Записали на пт 13.11 в 13:00» (кто — понятно из шага: ждём поставщика). */
    public function line(): string
    {
        return match ($this->kind) {
            'booked' => $this->at ? 'Записали на '.Signing::short($this->at) : 'Записали, время не названо',
            'slots' => 'Предлагают '.$this->slots[0]->format('d.m').': '.implode(', ', array_map(fn (Carbon $s) => $s->format('G:i'), $this->slots)),
            'day' => 'Ближайшая запись '.$this->day->locale('ru')->isoFormat('dd').' '.$this->day->format('d.m'),
            default => 'Не записали',
        };
    }
}
