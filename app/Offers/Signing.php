<?php

namespace App\Offers;

use App\Billing\WorkDays;
use App\Mail\LetterPrompt;
use App\Mail\Template;
use App\Users\User;
use App\Workflow\Actor;
use App\Workflow\Outcome;
use App\Workflow\Path;
use App\Workflow\Position;
use App\Workflow\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Запись на подписание у поставщика — как бронь (11.11.2026, Альфа; владелец: «запись на встречу должна быть красиво
 * оформлена, а не тупо текстом»): мы вносим свободное время и адрес филиала (`deals.signing_slots|address`, исход «Поставщик
 * прислал время» — шторкой `x-deal.signing-slots-sheet`), менеджер выбирает плиткой (`deals.signing_at`, исход «Время
 * согласовано»), дальше карточка встречи `x-deal.appointment` с «В календарь» и «Маршрут».
 */
final class Signing
{
    // Альфа на «запишите на …» отвечает «свободно» или своим временем (11.11.2026): её время — слотами, менеджер выбирает снова.
    public const SLOTS_EXIT = 'поставщик предложил другое время';

    public const PICK_EXIT = 'время согласовано';

    /**
     * Шаблон письма «Записи на подписание» для окна письма (`Offer::vendorLetterUrl`). С 08.12.2026 письмо само не уходит
     * (владелец: Алина нажала «Показать менеджеру», а Альфе ушло «есть ли время… сегодня»; «нажатие — только редактор»):
     * время поставщика не подошло (`signing_declined`) — «предложите другое время» (`Template::otherTime`); менеджер назвал дни
     * без часов — «есть ли время» (`Template::askTime`); иначе — шаблон шага «Просим записать».
     */
    public static function letterTemplate(Deal $deal, Stage $stage): ?Template
    {
        if (! $deal->signing_at && ! self::named($deal) && self::declined($deal)->isNotEmpty()) {
            return Template::otherTime();
        }
        if (! $deal->signing_at && self::days($deal) !== null) {
            return Template::askTime();
        }

        return $stage->template_id ? Template::find($stage->template_id) : null;
    }

    /**
     * Сотрудник нажал, и сделка встала на «Запись» с неотправленным письмом — сразу вопрос с черновиком (`LetterPrompt`),
     * как после «Принять». Письмо уходит только из редактора (08.12.2026).
     */
    public static function promptLetter(Offer $offer, User $by): void
    {
        $fresh = $offer->fresh();
        $now = $fresh?->stage();
        if ($now && self::confirmable($now->loadMissing('exits')) && $fresh->position()?->letterStatus() === 'unsent' && ($url = $fresh->vendorLetterUrl($now))) {
            LetterPrompt::ask($by, $offer, $url.'&then=close');
        }
    }

    /** Исход «Поставщик прислал время»: только со слотами — шторкой, голым нажатием нельзя. */
    public static function slotsExit(?Outcome $exit): bool
    {
        return $exit !== null && $exit->actor === Actor::Staff && mb_strtolower(trim($exit->label)) === self::SLOTS_EXIT;
    }

    /** Исход менеджера «Время согласовано»: только выбранным временем (`PickSigningTime`). */
    public static function pickExit(?Outcome $exit): bool
    {
        return $exit !== null && $exit->actor === Actor::Manager && mb_strtolower(trim($exit->label)) === self::PICK_EXIT;
    }

    /** Этап, где менеджер выбирает время. */
    public static function picks(?Stage $stage): bool
    {
        return (bool) $stage?->loadedExits()->contains(fn (Outcome $e) => self::pickExit($e));
    }

    /** @return Collection<int, Carbon> свободное время поставщика, ещё не прошедшее, по порядку */
    public static function slots(Deal $deal): Collection
    {
        return collect($deal->signing_slots ?? [])->map(fn ($s) => Carbon::parse($s))->filter(fn (Carbon $c) => $c->isFuture())->sort()->values();
    }

    /** Адрес филиала, что вписали в прошлый раз у этого вендора, — по умолчанию в шторке слотов. */
    public static function lastAddress(Deal $deal): ?string
    {
        return Deal::whereNotNull('signing_address')->where('id', '!=', $deal->id)
            ->whereHas('offer', fn ($q) => $q->where('vendor_id', $deal->offer?->vendor_id))->latest('updated_at')->value('signing_address');
    }

    /**
     * Этап, на котором заранее спрашиваем менеджера, когда покупатель сможет подписать (11.11.2026, владелец: «спрашивать,
     * когда Альфа пишет, что договор начали готовить»): «Подготовка договора» — её исход ведёт на выбор времени.
     */
    public static function asksTime(?Stage $stage): bool
    {
        // «Запись на подписание» тоже ведёт на выбор («Поставщик предложил другое время») — но там уже пишем, не спрашиваем.
        return $stage !== null && ! self::awaitsSlots($stage)
            && $stage->loadedExits()->contains(fn (Outcome $e) => $e->to?->loadedExits()->contains(fn (Outcome $x) => self::pickExit($x)));
    }

    /** Этап, где ждём ответа поставщика на запись: у него исход «Поставщик предложил другое время». */
    public static function awaitsSlots(?Stage $stage): bool
    {
        return (bool) $stage?->loadedExits()->contains(fn (Outcome $e) => self::slotsExit($e));
    }

    /** В маршруте шага есть запись на подписание (Альфа): шаг «Запись на подписание» с исходом «Поставщик предложил другое время». */
    public static function routeBooks(Stage $stage): bool
    {
        // На запрос: страница сделки спрашивает несколько раз (Octane — статика живёт между запросами, отсюда ключ запроса).
        if (self::$booksFor !== spl_object_id(request())) {
            [self::$books, self::$booksFor] = [[], spl_object_id(request())];
        }

        return self::$books[$stage->workflow_id] ??= (Path::readStages($stage->workflow_id) ?? Stage::where('workflow_id', $stage->workflow_id)->with('exits')->get())->contains(fn (Stage $s) => self::awaitsSlots($s));
    }

    /** @var array<int, bool> */
    private static array $books = [];

    private static ?int $booksFor = null;

    /** Шаг подписания до записи: «Подготовка договора», «Время подписания», «Запись на подписание». */
    public static function beforeBooking(Stage $stage): bool
    {
        $stage->loadMissing('exits.to.exits');

        return self::asksTime($stage) || self::picks($stage) || self::awaitsSlots($stage);
    }

    public const CONFIRM_EXIT = 'запись подтверждена';

    /** Шаг ждёт подтверждения записи от поставщика («Запись на подписание»: есть исход «Запись подтверждена»). */
    public static function confirmable(?Stage $stage): bool
    {
        return (bool) $stage?->loadedExits()->contains(fn (Outcome $e) => self::confirmExit($e));
    }

    /** Исход «Запись подтверждена»: только с временем, что подтвердил поставщик, — шторкой (`ConfirmSigning`). */
    public static function confirmExit(?Outcome $exit): bool
    {
        return $exit !== null && $exit->actor === Actor::Staff && mb_strtolower(trim($exit->label)) === self::CONFIRM_EXIT;
    }

    /**
     * Когда покупатель может подписать (`signing_wish.slots`, 11.11.2026, владелец: «следующие 5 рабочих дней и по часам слоты,
     * выбрать сколько угодно — в одни дни может в 12 и 14, в другие только в 9 и 16»): ещё не прошедшие слоты по порядку.
     *
     * @return Collection<int, Carbon>|null
     */
    public static function wish(Deal $deal, bool $past = false): ?Collection
    {
        $slots = collect($deal->signing_wish['slots'] ?? [])->map(function ($s) {
            try {
                return Carbon::createFromFormat('Y-m-d G:i', (string) $s, 'Europe/Moscow');
            } catch (\Throwable) {
                return null;
            }
        })->filter(fn (?Carbon $c) => $c && ($past || $c->isFuture()))->sort()->values();

        return $slots->isNotEmpty() ? $slots : null;
    }

    /**
     * Дни, что назвал менеджер (`signing_wish.days`, 01.12.2026, владелец: «сначала спрашиваем у менеджера дату, потом страховую —
     * есть ли в этот день время, потом говорим менеджеру время»): ещё не прошедшие, по порядку. Прежние пожелания с часами — `wish`.
     *
     * @return Collection<int, Carbon>|null
     */
    public static function days(Deal $deal, bool $past = false): ?Collection
    {
        $today = now('Europe/Moscow')->startOfDay();
        $days = collect($deal->signing_wish['days'] ?? [])->map(function ($d) {
            try {
                return Carbon::createFromFormat('!Y-m-d', (string) $d, 'Europe/Moscow');
            } catch (\Throwable) {
                return null;
            }
        })->filter(fn (?Carbon $c) => $c && ($past || $c->gte($today)))->sort()->values();

        return $days->isNotEmpty() ? $days : null;
    }

    /**
     * Названное заранее ещё впереди — после сегодняшнего дня (08.12.2026, Mazda CX-5: менеджер 03.12 назвал вт 08.12, «Договор готов»
     * пришёл 08.12 в 13:17, Альфа: «на сегодня записи нет»). Сегодня и раньше — само не проходит (`ApplySigningWish`): шаг спрашивает
     * менеджера заново, один раз, когда договор уже готов, а не по кругу, пока поставщик готовит.
     */
    public static function ahead(Deal $deal): bool
    {
        $end = now('Europe/Moscow')->endOfDay();

        return (bool) (self::days($deal)?->contains(fn (Carbon $d) => $d->gt($end)) || self::wish($deal)?->contains(fn (Carbon $c) => $c->gt($end)));
    }

    /** Менеджер назвал, когда покупатель может: дни (с 01.12.2026) или прежние «день + час». */
    public static function named(Deal $deal, bool $past = false): bool
    {
        return self::days($deal, $past) !== null || self::wish($deal, $past) !== null;
    }

    /** Ключ дня в форме и в `signing_wish.days`: «2026-12-02». */
    public static function dayKey(Carbon $day): string
    {
        return $day->copy()->timezone('Europe/Moscow')->format('Y-m-d');
    }

    /**
     * Время поставщика, что покупателю не подошло (`deals.signing_declined`, `DeclineSigningSlots`, 01.12.2026): письмо «предложите
     * другое время» и строка шага. @return Collection<int, Carbon>
     */
    public static function declined(Deal $deal): Collection
    {
        return collect($deal->signing_declined ?? [])->map(fn ($s) => Carbon::parse($s, 'Europe/Moscow'))->sort()->values();
    }

    /** «03.12 в 14:00», несколько — «03.12 в 14:00 и 15:30». */
    public static function declinedWords(Deal $deal): string
    {
        return self::declined($deal)->groupBy(fn (Carbon $c) => $c->format('d.m'))
            ->map(fn ($day, $d) => $d.' в '.$day->map(fn (Carbon $c) => $c->format('G:i'))->implode(' и '))->implode(', ');
    }

    /** Ключ слота в форме и в `signing_wish.slots`: «2026-11-12 9:00». */
    public static function slotKey(Carbon $at): string
    {
        return $at->copy()->timezone('Europe/Moscow')->format('Y-m-d G:i');
    }

    /**
     * Что значит город подписания (11.12.2026, владелец: «чуть понятнее пояснить, но без нейрослопа»): Москва — по записи, другой — без
     * записи и что скажем, когда договор будет готов. Под строкой города и в его выборе (`x-deal.signing-city`).
     */
    public static function cityMeans(Deal $deal): string
    {
        return $deal->signsByAppointment()
            ? 'По записи, день и время выберем, когда поставщик пригласит на подписание'
            : 'Без записи, когда договор будет готов, напишем, куда приехать';
    }

    /**
     * Пока поставщик готовит договор, день — предварительный (11.12.2026, менеджеры: «просят выбрать день, а Альфа может ещё очень долго не
     * спрашивать»): подсказка над днями (`x-deal.signing-when prelim`).
     */
    // Подпись над днями и пояснение под ними, как в iOS (11.12.2026, владелец выбрал из макетов вариант А).
    public const PRELIM_CAP = 'Предварительный день';

    public const PRELIM_FOOT = 'Окончательные день и время выберем, когда поставщик пригласит на подписание';

    /** Тост после сохранения дня: пока поставщик готовит договор — «Предварительный день …», иначе «Покупатель может …». */
    public static function savedToast(Deal $deal): string
    {
        $prelim = self::asksTime($deal->offer?->unsetRelation('positions')->position()?->stage?->loadMissing('exits.to.exits'));

        return ($prelim ? 'Предварительный день ' : 'Покупатель может ').self::wishLine($deal);
    }

    /** Дело «Предварительный день подписания»: спросили заранее, не ответил и время ещё не выбрано. */
    public static function wishDue(Deal $deal): bool
    {
        // Не в Москве — без записи, дня нет (11.12.2026, смена города после вопроса).
        // Договор уже подписан (письмом поставщика, выдачей ТС) — дня не ждём (28.12.2026: вопрос висел и после подписания).
        return $deal->signing_asked_at !== null && ! self::named($deal) && $deal->signing_at === null && $deal->isActive() && ! $deal->contractSigned()
            && $deal->signsByAppointment();
    }

    /**
     * Слоты по дням: [день => [«9:00», …]].
     *
     * @return list<array{day: Carbon, times: list<string>}>
     */
    public static function byDay(Deal $deal, bool $past = false): array
    {
        return self::wish($deal, $past)?->groupBy(fn (Carbon $c) => $c->toDateString())
            ->map(fn (Collection $g) => ['day' => $g->first()->copy()->startOfDay(), 'times' => $g->map(fn (Carbon $c) => $c->format('G:i'))->values()->all()])
            ->values()->all() ?? [];
    }

    /**
     * Вопрос о дне подписания в чате сделки (`AskSigningTime`, `ask = signing`) — последний живой: на него отвечают сообщением «Могу
     * подписать: …» с цитатой (12.12.2026, строки с галкой под ним нет).
     */
    public static function askMessage(Deal $deal): ?\App\Chats\Message
    {
        return \App\Chats\Message::where('ask', 'signing')->whereNull('deleted_at')
            ->whereHas('chat', fn ($q) => $q->where('offer_id', $deal->offer_id)->where('user_id', $deal->buyer_id)->whereNull('manager_id'))
            ->latest('id')->first();
    }

    /** «чт 12.11 в 12:00 или 14:00, пт 13.11 в 9:00» — строкой шага и чата; null — не названо. `past` — и прошедшие (запись о прошлом, `ExitWhat`). */
    public static function wishLine(Deal $deal, bool $past = false): ?string
    {
        // Дни без часов (01.12.2026): «ср 02.12, чт 03.12».
        if ($named = self::days($deal, $past)) {
            return $named->map(fn (Carbon $d) => $d->locale('ru')->isoFormat('dd').' '.$d->format('d.m'))->implode(', ');
        }
        $days = array_map(fn ($d) => $d['day']->locale('ru')->isoFormat('dd').' '.$d['day']->format('d.m').' в '.self::either($d['times']), self::byDay($deal, $past));

        return $days ? implode(', ', $days) : null;
    }

    /** В письме: «в четверг 12.11 в 12:00 или 14:00; в пятницу 13.11 в 9:00». */
    public static function wishWords(Deal $deal): string
    {
        // Дни без часов (01.12.2026): «в среду 02.12 или в четверг 03.12».
        if ($named = self::days($deal)) {
            return self::either($named->map(fn (Carbon $d) => self::on($d).' '.$d->format('d.m'))->all());
        }
        $days = array_map(fn ($d) => self::on($d['day']).' '.$d['day']->format('d.m').' в '.self::either($d['times']), self::byDay($deal));

        // Дни — через «;»: внутри дня уже «или» («в 12:00 или 14:00»).
        return implode('; ', $days);
    }

    /** «a», «a или b», «a, b или c». @param list<string> $items */
    private static function either(array $items): string
    {
        return count($items) > 1 ? implode(', ', array_slice($items, 0, -1)).' или '.end($items) : (string) ($items[0] ?? '');
    }

    /** «в четверг», «во вторник», «в среду». */
    private static function on(Carbon $c): string
    {
        return match ($c->dayOfWeekIso) {
            1 => 'в понедельник', 2 => 'во вторник', 3 => 'в среду', 4 => 'в четверг', 5 => 'в пятницу', 6 => 'в субботу', default => 'в воскресенье',
        };
    }

    /** «чт 12.11 в 15:00» — строкой шага и чата. */
    public static function short(Carbon $at): string
    {
        $m = $at->copy()->timezone('Europe/Moscow');

        return $m->locale('ru')->isoFormat('dd').' '.$m->format('d.m').' в '.$m->format('G:i');
    }

    /** «в четверг 12.11 в 15:00» — в письме поставщику (`{{ signing_when }}`). */
    public static function words(Carbon $at): string
    {
        $m = $at->copy()->timezone('Europe/Moscow');

        return self::on($m).' '.$m->format('d.m').' в '.$m->format('G:i');
    }

    /** @return list<string> «9:00» … «17:00» — по часу в часах филиала (последний — за час до закрытия) */
    public static function times(Deal $deal): array
    {
        $office = self::office($deal);
        $from = (int) substr($office['from'], 0, 2) + (substr($office['from'], 3, 2) !== '00' ? 1 : 0);
        $to = (int) substr($office['to'], 0, 2) - 1;

        return array_map(fn (int $h) => sprintf('%d:00', $h), $to >= $from ? range($from, $to) : range(9, 17));
    }

    /**
     * Филиал вендора для подписания (`vendors.signing_office`): адрес, рабочие дни (ISO, 1 — пн), часы, «по записи», контакты.
     *
     * @return array{address: ?string, days: list<int>, from: string, to: string, by_appointment: bool, contacts: list<array{name: string, phone: ?string, ext: ?string}>}
     */
    public static function office(?Deal $deal): array
    {
        $o = $deal?->offer?->vendor?->signing_office ?? [];

        return [
            'address' => ($o['address'] ?? null) ?: null,
            'days' => array_values(array_map('intval', $o['days'] ?? [1, 2, 3, 4, 5])) ?: [1, 2, 3, 4, 5],
            'from' => $o['from'] ?? '09:00',
            'to' => $o['to'] ?? '18:00',
            'by_appointment' => (bool) ($o['by_appointment'] ?? false),
            'contacts' => array_values($o['contacts'] ?? []),
        ];
    }

    /** Адрес по умолчанию в шторке слотов: у сделки → филиал вендора → прошлый у вендора. */
    public static function defaultAddress(Deal $deal): ?string
    {
        return $deal->signing_address ?? self::office($deal)['address'] ?? self::lastAddress($deal);
    }

    /**
     * @return Collection<int, Carbon> ближайшие рабочие дни филиала — строки сетки времени. С сегодня, если у филиала сегодня
     *                                 ещё остался час (25.11.2026, владелец: «бесит, что дату подписания сегодняшнюю нельзя выбрать»; до того — с завтра).
     */
    public static function workdays(Deal $deal, int $count = 5): Collection
    {
        $office = self::office($deal);
        $nearest = self::nearest($deal->offer?->position());
        $day = $nearest?->copy() ?? now('Europe/Moscow')->startOfDay();
        $out = collect();
        for ($i = 0; $out->count() < $count && $i < 28; $i++, $day->addDay()) {
            // День, что назвал сам поставщик, предлагаем и в праздник: он в этот день работает.
            $open = $nearest?->isSameDay($day) || (in_array($day->dayOfWeekIso, $office['days'], true) && ! WorkDays::holiday($day));
            if ($open && (! $day->isToday() || self::todayTimes($deal)->isNotEmpty())) {
                $out->push($day->copy());
            }
        }

        return $out;
    }

    /**
     * Ближайшая запись поставщика — днём без часов («Ближайшая запись только на завтра», 28.12.2026, `SigningReply` `day`): лежит у
     * позиции «Времени подписания» (`OfferSigningDay`), раньше неё дни не предлагаем. Прошла или шаг другой — null.
     */
    public static function nearest(?Position $position): ?Carbon
    {
        $day = $position?->payload['nearest'] ?? null;
        $day = $day ? Carbon::createFromFormat('!Y-m-d', (string) $day, 'Europe/Moscow') : null;

        return $day && $day->gte(now('Europe/Moscow')->startOfDay()) ? $day : null;
    }

    /** Часы филиала, что сегодня ещё впереди: начало слота не раньше, чем через час. @return Collection<int, Carbon> */
    private static function todayTimes(Deal $deal): Collection
    {
        $today = now('Europe/Moscow')->toDateString();
        $edge = now()->addHour();

        return collect(self::times($deal))->map(fn (string $t) => Carbon::createFromFormat('Y-m-d G:i', $today.' '.$t, 'Europe/Moscow'))
            ->filter(fn (Carbon $c) => $c->gte($edge))->values();
    }

    /** @return Collection<string, Collection<int, Carbon>> сетка выбора: 5 рабочих дней филиала × часы филиала (сегодня — оставшиеся) */
    public static function grid(Deal $deal): Collection
    {
        $times = self::times($deal);

        return self::workdays($deal)->mapWithKeys(fn (Carbon $d) => [$d->toDateString() => $d->isToday()
            ? self::todayTimes($deal)
            : collect($times)->map(fn (string $t) => Carbon::createFromFormat('Y-m-d G:i', $d->toDateString().' '.$t, 'Europe/Moscow'))]);
    }

    /** Время вне часов филиала — словами, иначе null. */
    public static function outsideHours(Deal $deal, Carbon $at): ?string
    {
        $office = self::office($deal);
        $m = $at->copy()->timezone('Europe/Moscow');
        if (! in_array($m->dayOfWeekIso, $office['days'], true)) {
            return $m->format('d.m').' филиал не работает';
        }
        if ($m->format('H:i') < $office['from'] || $m->format('H:i') >= $office['to']) {
            return $m->format('d.m H:i').' вне часов филиала, '.$office['from'].'–'.$office['to'];
        }

        return null;
    }

    /** Карточка встречи: время выбрано и сделка идёт. */
    public static function booked(?Deal $deal): bool
    {
        return $deal?->signing_at !== null && $deal->isActive();
    }

    /** Файл календаря: встреча на час. */
    public static function ics(Deal $deal): string
    {
        $at = $deal->signing_at->copy()->utc();
        $esc = fn (string $s) => str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $s);
        $title = 'Подписание договора: '.$deal->offer->titleWithYear();

        return implode("\r\n", array_filter([
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//XCAR//Signing//RU', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:signing-'.$deal->id.'-'.$at->format('YmdHi').'@xcar.ru',
            'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'),
            'DTSTART:'.$at->format('Ymd\THis\Z'),
            'DTEND:'.$at->copy()->addHour()->format('Ymd\THis\Z'),
            'SUMMARY:'.$esc($title),
            $deal->signing_address ? 'LOCATION:'.$esc($deal->signing_address) : null,
            'END:VEVENT', 'END:VCALENDAR', '',
        ]));
    }
}
