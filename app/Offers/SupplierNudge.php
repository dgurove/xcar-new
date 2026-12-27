<?php

namespace App\Offers;

use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Template;
use App\Mail\Thread;
use App\Support\Settings;
use App\Vendors\DealFormat;
use App\Workflow\Position;
use App\Workflow\SupplierWait;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Напомнить поставщику (30.11.2026, владелец: «в „Ждём счёт“ не хватает кнопки „Напомнить поставщику“», «каждый рабочий день в
 * 12:00 автоматически», «так же с подтверждением оплаты — долбить, пока не подтвердят»; 01.12.2026: «в настройках раздел
 * „Напоминания поставщикам“ — частота, статистика»; «Альфа просила не писать — у них процессы по полгода; если не отвечают больше
 * месяца — ненавязчиво: „Дублирую“ и текст прошлого письма»). Одна дверь: на каком шаге что просим, когда пора само.
 * Шаг ждёт поставщика, наше письмо шага ушло, а ответа нет (`Position::letterStatus` `sent`):
 * - «Письмо о покупке» — нет (07.12.2026, начальник: второе «Выражаем интерес» Альфа читает как подтверждение покупки,
 *   `Offers\InterestLetter`); до того `purchase` — «Дублирую» и текст письма шага (с 03.12.2026 только кнопкой);
 * - «Письмо с реквизитами» — `invoice`, «Просьба отправить счёт»;
 * - «Подтверждение оплаты» — `payment`, «Просьба подтвердить оплату»;
 * - «Письмо с реквизитами», а поставщик присылает не счёт, а договор (ИНСАЙТ, 02.12.2026, владелец: «мы счёт не формируем, оплата
 *   по реквизитам в ДКП» — а мы им «Просьба отправить счёт» каждый день) — `contract`, «Просьба прислать договор». Что ждём —
 *   по выходам шага (`Workflow\SupplierWait`), как в строке «Ждём от поставщика …».
 * Правила — «Настройки → Напоминания поставщикам» (`app_settings` `supplier_nudges`, `rule`): когда первое, как часто, сколько раз,
 * сколько писем в день одному поставщику, кому нет. Пишет `Actions\NudgeSupplier`, журнал — `supplier_nudges`
 * (`SupplierNudgeLog`), само — `offers:nudge-suppliers` по рабочим дням в 12:00.
 */
final class SupplierNudge
{
    /** Шаг → что просим. `purchase` («Дублирую» письма о покупке) снят 07.12.2026: остался только в журнале (`ASKS`, `TITLES`). */
    public const STAGES = ['Письмо с реквизитами' => 'invoice', \App\Workflow\Stage::REISSUE => 'invoice', 'Подтверждение оплаты' => 'payment'];

    /** Что просим — в «Историю» и переспрос кнопки. */
    public const ASKS = ['purchase' => 'Дублирую', 'invoice' => 'Просьба отправить счёт', 'payment' => 'Просьба подтвердить оплату', 'contract' => 'Просьба прислать договор'];

    /** Название правила в настройках. */
    public const TITLES = ['purchase' => 'Письмо о покупке', 'invoice' => 'Ждём счёт', 'payment' => 'Подтверждение оплаты', 'contract' => 'Ждём договор'];

    /**
     * Правила по умолчанию: `on` — напоминать само, `first` — через сколько дней молчания после письма шага, `repeat` — через сколько
     * дней повтор (1 — каждый рабочий день: команда идёт по будням), `max` — сколько раз всего (0 — без ограничения), `cap` — писем
     * в день одному поставщику (0 — без ограничения), `except` — вендоры, кому не напоминаем.
     */
    public const DEFAULTS = [
        'invoice' => ['on' => true, 'first' => 1, 'repeat' => 1, 'max' => 0, 'cap' => 0, 'except' => []],
        'payment' => ['on' => true, 'first' => 1, 'repeat' => 1, 'max' => 0, 'cap' => 0, 'except' => []],
        'contract' => ['on' => true, 'first' => 1, 'repeat' => 1, 'max' => 0, 'cap' => 0, 'except' => []],
    ];

    public const SETTING = 'supplier_nudges';

    /** @return array{on: bool, first: int, repeat: int, max: int, cap: int, except: list<int>} */
    public static function rule(string $kind): array
    {
        $saved = (array) (Settings::get(self::SETTING, [])[$kind] ?? []);
        $rule = array_replace(self::DEFAULTS[$kind], array_intersect_key($saved, self::DEFAULTS[$kind]));
        $rule['except'] = array_values(array_map('intval', (array) $rule['except']));

        return $rule;
    }

    /**
     * Это письмо — напоминание (для уведомления, 22.12.2026): по словам письма — журнал пишется после письма, уведомление может успеть
     * раньше; шаблон в настройках переписали — по журналу.
     */
    public static function isNudge(Message $letter): bool
    {
        $words = (string) $letter->shownText();

        return collect(self::ASKS)->contains(fn (string $ask) => str_contains($words, $ask)) || SupplierNudgeLog::where('message_id', $letter->id)->exists();
    }

    /** На какое наше письмо нет ответа — то, на которое отвечает напоминание; не наше или не нашли — null. */
    public static function unanswered(Message $letter): ?Carbon
    {
        $parent = $letter->in_reply_to ? Message::where('account_id', $letter->account_id)->where('message_id', $letter->in_reply_to)->where('direction', Direction::Out)->first() : null;

        return $parent ? ($parent->date_at ?? $parent->sent_at) : null;
    }

    /** Что напоминать на этом шаге (кнопка «Напомнить поставщику»); нечего — null. */
    public static function kindOf(?Position $position): ?string
    {
        $kind = self::STAGES[$position?->stage?->name ?? ''] ?? null;
        if (! $kind || $position->track !== Track::Sale || $position->waitsFor() !== WaitsFor::Supplier || $position->letterStatus() !== 'sent') {
            return null;
        }
        // Поставщик сам ждёт от нас ответа (27.12.2026, `ReplyReview::ASKED`: вопрос у менеджера) — торопить его не с чем. Разбор закрытой сделки не в счёт.
        if (ReplyReview::open()->where('offer_id', $position->offer_id)->whereHas('deal', fn ($q) => $q->active())->exists()) {
            return null;
        }
        // Оптом (Каркаде) поставщик отвечает списком — по одной машине не напоминаем.
        if ($position->offer?->vendor?->deal_format === DealFormat::Wholesale) {
            return null;
        }

        return $kind === 'invoice' && SupplierWait::what($position->stage) === 'договор' ? 'contract' : $kind;
    }

    /** Когда ушло наше письмо шага. */
    public static function letterAt(Position $position): ?Carbon
    {
        $at = $position->payload['letter_at'] ?? null;

        return $at ? Carbon::parse($at) : null;
    }

    /** Напоминания на этом шаге (с входа в него). */
    public static function onStep(Position $position): Collection
    {
        return SupplierNudgeLog::where('offer_id', $position->offer_id)->where('sent_at', '>=', $position->entered_at ?? now()->subYear())
            ->orderBy('sent_at')->get();
    }

    /** Когда напоминали на этом шаге в последний раз. */
    public static function lastAt(Position $position): ?Carbon
    {
        return self::onStep($position)->last()?->sent_at;
    }

    /**
     * Пора ли напомнить само: правило включено, вендор не исключён, молчание после письма шага — не меньше `first` дней, после
     * прошлого напоминания — не меньше `repeat`, раз меньше `max`. Не пора — почему (строка отчёта команды), пора — null.
     */
    public static function wait(Position $position, string $kind, ?Carbon $now = null): ?string
    {
        $now ??= now();
        $rule = self::rule($kind);
        $nudges = self::onStep($position);
        $letter = self::letterAt($position);

        return match (true) {
            ! $rule['on'] => 'правило выключено',
            in_array((int) $position->offer?->vendor_id, $rule['except'], true) => 'вендору не напоминаем',
            ! $letter => 'нет письма шага',
            // Поставщик уже ответил (счёт, вопрос, «в работе») — напоминать нечего, письмо ждёт нас во «Поставщик ответил»
            // (11.12.2026, Prado 8392/046/02875/26: счёт пришёл в 09:57, а в 12:00 два дня подряд уходило «Просьба отправить счёт»).
            // Разобранный «Ответ не нужен» ответ не в счёт (`SupplierLetters::replies`): «ждём его» и дальше напоминаем.
            (bool) ($replied = self::repliedAt($position, collect([$letter, $nudges->last()?->sent_at])->filter()->max())) => 'ответили '.$replied->format('d.m'),
            $rule['max'] > 0 && $nudges->count() >= $rule['max'] => 'напоминали '.$nudges->count().' раз',
            $nudges->isEmpty() && self::days($letter, $now) < $rule['first'] => 'молчат '.self::days($letter, $now).' дн',
            $nudges->isNotEmpty() && self::days($nudges->last()->sent_at, $now) < $rule['repeat'] => 'напоминали '.$nudges->last()->sent_at->format('d.m'),
            default => null,
        };
    }

    /** Поставщик писал по этой машине после `$since` — когда, самое новое (`SupplierLetters::replies`: без автоответов, кроме разобранных). */
    public static function repliedAt(Position $position, Carbon $since): ?Carbon
    {
        // Ответ на доп. запрос (ПТС, осмотр) — не ответ про счёт: шаг его не засчитывает, и напоминание не молчит (`answersStep`).
        return SupplierLetters::replies($position->offer ?? Offer::findOrFail($position->offer_id), $since)
            ->first(fn (Message $m) => SupplierLetters::answersStep($position, $m))?->date_at;
    }

    /** Полных дней между датами (по календарю, утро и вечер одного дня — 0). */
    private static function days(Carbon $from, Carbon $to): int
    {
        return (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay());
    }

    /**
     * Все шаги, где ждём поставщика с нашим письмом: сделка, позиция и что просим — команде и разделу настроек. Самые давние
     * письма — первыми (потолок в день берёт их).
     *
     * @return Collection<int, array{offer: Offer, position: Position, kind: string}>
     */
    public static function candidates(): Collection
    {
        return Deal::active()->whereHas('offer.positions', fn ($p) => $p->where('track', Track::Sale->value)
            ->whereHas('stage', fn ($s) => $s->whereIn('name', array_keys(self::STAGES))))->with('offer.vendor')->get()
            ->map(function (Deal $deal) {
                $offer = $deal->offer;
                $position = $offer?->position(Track::Sale)?->setRelation('offer', $offer);
                $kind = self::kindOf($position);

                return $kind ? ['offer' => $offer, 'position' => $position, 'kind' => $kind] : null;
            })->filter()->sortBy(fn ($c) => self::letterAt($c['position'])?->getTimestamp() ?? 0)->values();
    }

    public static function template(string $kind): ?Template
    {
        return match ($kind) {
            'payment' => Template::askPaymentConfirm(),
            'invoice' => Template::askInvoice(),
            'contract' => Template::askContract(),
            default => null,
        };
    }

    /** Сегодня поставщику по этой машине уже писали (письмо шага, напоминание, руками) — само не напоминаем. */
    public static function wroteToday(Offer $offer): bool
    {
        $threads = Thread::where('offer_id', $offer->id)->pluck('id');

        return $threads->isNotEmpty() && Message::whereIn('thread_id', $threads)->where('direction', Direction::Out)
            ->where('date_at', '>=', now()->startOfDay())->exists();
    }

    /** Ответ поставщика по машине — напоминания до него отвечены (статистика раздела). */
    public static function answered(Offer $offer, Message $message): void
    {
        if (! SupplierLetters::isReply($message)) {
            return;
        }
        SupplierNudgeLog::where('offer_id', $offer->id)->whereNull('answered_at')->where('sent_at', '<', $message->date_at ?? now())
            ->update(['answered_at' => $message->date_at ?? now()]);
    }
}
