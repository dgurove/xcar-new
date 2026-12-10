<?php

namespace App\Logistics;

use App\Notifications\Notice;
use App\Notifications\TelegramChannel;
use App\Offers\Deal;
use App\Support\Plural;
use App\Support\Surface;
use App\Telegram\Text;
use App\Users\User;
use Illuminate\Support\Str;

/**
 * Уведомление логистики — в logistics.xcar.ru (`category` logistics). Вывоз Совкомбанка — наша обязанность, поэтому
 * громко (17.10.2026, владелец: «уделить ОЧЕНЬ много внимания»): админам — новый вывоз без исполнителя и что дата прошла,
 * исполнителю и логисту — поручение, модератору — отправить документы, исполнителю — трек СДЭК; ход (созвонились,
 * вывезена, привёз) — админам в ленту, «Вывезена» ещё и в Telegram с ключами. Зависшее (`logistics:tick`, 19.01.2027):
 * админам раз в день сводкой — сколько ждут исполнителя и созвона; исполнителю или логисту — «созвонитесь» / «назначьте»;
 * третье «Не дозвонился» подряд — админам сразу.
 */
final class TransportNotice extends Notice
{
    private function __construct(private ?Transport $transport, private string $title, private ?string $text, private bool $critical, private bool $telegram, private ?string $path = null,
        private ?string $batch = null, private bool $quiet = false) {}

    /**
     * Ведущим логистику (админы, модераторы) — пачкой (`Notifications\Batch`, 27.10.2026: «Привёз: …» по одному на машину —
     * 37 за неделю каждому); ход задачи — ещё и тихо, строкой ленты: везёт логист, ведущим знать, а не бежать.
     */
    public function forLeads(string $batch, bool $quiet = false): self
    {
        $copy = new self($this->transport, $this->title, $this->text, $this->critical, $this->telegram, $this->path, $batch, $quiet);

        return $this->variantLabel() ? $copy->variant(Str::after($this->kind(), ':'), $this->variantLabel()) : $copy;
    }

    public function batchKey(): ?string
    {
        return $this->batch;
    }

    public function batchLine(): string
    {
        return $this->transport?->title() ?? $this->title;
    }

    public function quiet(): bool
    {
        return $this->quiet;
    }

    /**
     * Вкладка «Вывоза», чья это забота (26.11.2026, `Responsibility::wants`; владелец про Катю: «ей только по вывозу назначить
     * исполнителя и из других этапов вывоза, если сроки горят»): новый и ждущий — «Назначить исполнителя», документы — «Документы на
     * вывоз», просрочка и сводка — горящее «Везём». Остальное — по машине.
     */
    public function tabs(): ?array
    {
        return match (Str::after($this->kind(), ':')) {
            'requested', 'waiting' => ['pickup_assign'],
            'supplier-wrote' => ['pickup_mail'],
            'docs-needed', 'docs-needed-many' => ['pickup_docs'],
            'late', 'unreachable' => ['pickup_moving'],
            'stale' => ['pickup_assign', 'pickup_moving'],
            default => parent::tabs(),
        };
    }

    /** Исполнитель и логист этого вывоза — лично им. */
    public function personalTo(User $user): bool
    {
        return ($this->transport && in_array($user->id, [$this->transport->executor_id, $this->transport->logist_id], true)) || parent::personalTo($user);
    }

    public function urgent(): bool
    {
        return in_array(Str::after($this->kind(), ':'), ['late', 'unreachable', 'stale', 'supplier-wrote'], true) || parent::urgent();
    }

    /** Поставщик написал о вывозе (`PickupMail`) — ведущим логистику: его слова, ответить или позвонить. */
    public static function supplierWrote(Transport $t, string $words): self
    {
        $vendor = $t->offer?->vendor?->name;

        return (new self($t, ($vendor ?: 'Поставщик').' пишет по '.$t->title(), $words !== '' ? Str::limit($words, 160) : null, true, true))
            ->variant('supplier-wrote', 'Поставщик написал о вывозе');
    }

    /** Новый вывоз — админам: выбрать, кто вывозит. */
    public static function requested(Transport $t): self
    {
        return (new self($t, 'Новый вывоз '.$t->title(), self::where($t), true, true))->variant('requested', 'Новый вывоз');
    }

    /**
     * Новый вывоз два часа без исполнителя — ведущим (07.11.2026, владелец: «уведомления — только где нужен я»; сам новый
     * вывоз приходит строкой в ленте, открывали 0 из 97): тогда уже пора решать, кто везёт.
     */
    public static function waiting(Transport $t): self
    {
        return (new self($t, 'Вывоз ждёт назначения '.$t->title(), self::where($t), false, true, batch: 'transport-waiting'))->variant('waiting', 'Вывоз ждёт назначения');
    }

    /** Поручение исполнителю или логисту. */
    public static function assigned(Transport $t, User $to): self
    {
        return ($t->channel === Channel::Logist && ! $t->isExecutedBy($to)
            ? new self($t, 'Вывоз в регионе '.$t->title(), self::where($t), true, true)
            : new self($t, 'Вывоз поручен '.$t->title(), implode(', ', array_filter([self::where($t), $t->ownerName() ? 'владелец '.$t->ownerName() : null])), true, true,
                // Исполнитель, чей дом — сайт (покупатель или менеджер с галкой «Исполнитель вывоза», 01.12.2026): сразу на страницу задачи
                // без входа, а не в логистику; на сайте она же — группой «Вывезти» в «Гараже».
                $t->isExecutedBy($to) && $t->trip_code && \App\Support\Surface::homeFor($to) === \App\Support\Surface::Site ? '/trip/'.$t->trip_code : null))->variant('assigned', 'Вывоз поручен');
    }

    /** Модератору — оформить и отправить документы СДЭКом. */
    public static function docsNeeded(Transport $t): self
    {
        return (new self($t, 'Отправить документы '.$t->title(), implode(', ', array_filter([$t->executor?->name, $t->executor?->cdek_point])), true, true))->variant('docs-needed', 'Отправить документы');
    }

    /** Исполнителю — трек отправленных документов. */
    public static function docsSent(Transport $t): self
    {
        return (new self($t, 'Документы отправлены СДЭКом '.$t->title(), 'Трек '.$t->docs_track, true, true))->variant('docs-sent', 'Документы отправлены');
    }

    /** Ход задачи — админам: созвонились, вывезена (ключи), привёз, отменили. */
    public static function moved(Transport $t, string $step): self
    {
        $keys = $t->car?->keys_count;
        [$title, $text] = match ($step) {
            'agreed' => ['Созвонились по '.$t->title(), $t->next()],
            'picked' => ['Вывезена '.$t->title(), implode(', ', array_filter([$keys === null ? null : ($keys === 1 ? '1 ключ!' : $keys.' '.Plural::of($keys, ['ключ', 'ключа', 'ключей'])), $t->destinationLabel()]))],
            'delivered' => ['Привезена '.$t->title(), $t->destinationLabel()],
            default => [$t->state->label().' '.$t->title(), $t->cancel_reason],
        };

        return (new self($t, $title, $text, false, $step === 'picked'))->variant('moved', 'Ход вывоза');
    }

    /** Дата вывоза прошла, «Забрал» нет — админам и исполнителю. */
    public static function late(Transport $t): self
    {
        return (new self($t, 'Не вывезли в срок '.$t->title(), $t->carrier(), true, true))->variant('late', 'Не вывезли в срок');
    }

    /**
     * Сводка админам раз в день: сутки без исполнителя и сутки без созвона. Одна строка в ленте (предмет — адрес списка),
     * новая заменяет вчерашнюю.
     */
    public static function stale(int $waiting, int $silent): self
    {
        $parts = array_filter([
            $waiting ? 'без исполнителя '.$waiting : null,
            $silent ? 'без созвона '.$silent : null,
        ]);

        return (new self(null, 'Вывоз ждёт дольше суток', implode(', ', $parts), true, true))->variant('stale', 'Вывоз ждёт');
    }

    /** Сутки без шага — исполнителю «созвонитесь», логисту «назначьте исполнителя». */
    public static function callDue(Transport $t): self
    {
        return ($t->state === TransportState::Logist
            ? new self($t, 'Назначить исполнителя '.$t->title(), self::where($t), true, true)
            : new self($t, 'Созвониться с владельцем '.$t->title(), implode(', ', array_filter([$t->ownerName(), $t->ownerPhone()])), true, true))->variant('call-due', 'Назначить или созвониться');
    }

    /**
     * «Назначить (N)» пачкой — одно уведомление вместо N: исполнителю «Вам вывозов: N», логисту «Вывозы в регионах: N»,
     * модераторам — «Отправьте документы: N» (исполнитель без печати).
     */
    public static function assignedMany(int $n, bool $logist): self
    {
        return ($logist
            ? new self(null, $n.' '.Plural::of($n, ['вывоз', 'вывоза', 'вывозов']).' в регионах', 'нужно назначить исполнителей и цену', true, true, '/transports?preset=logist')
            : new self(null, 'Поручено '.$n.' '.Plural::of($n, ['вывоз', 'вывоза', 'вывозов']), 'нужно созвониться с владельцами', true, true, '/transports?preset=work'))->variant('assigned-many', 'Вывозы поручены');
    }

    public static function docsNeededMany(int $n): self
    {
        return (new self(null, 'Отправить документы по '.$n.' '.Plural::of($n, ['вывозу', 'вывозам', 'вывозам']), null, true, true, '/documents'))->variant('docs-needed-many', 'Отправить документы, пачкой');
    }

    /** Отменили пачкой — другим админам одной строкой. */
    public static function cancelledMany(int $n, ?string $reason): self
    {
        return (new self(null, 'Отменено '.$n.' '.Plural::of($n, ['вывоз', 'вывоза', 'вывозов']), $reason, false, false, '/transports?preset=all'))->variant('cancelled-many', 'Вывозы отменены');
    }

    /**
     * Вывоз сняли — логисту и исполнителю задачи, в Telegram (20.10.2026: Татьяна могла уже отправить водителя, а отмена
     * уходила только ведущим). Пачкой — одно на человека с числом.
     */
    public static function cancelledYours(Transport $t): self
    {
        return (new self($t, 'Вывоз отменён '.$t->title(), $t->cancel_reason, true, true))->variant('cancelled-yours', 'Вывоз отменён');
    }

    /** Покупатель аукциона забрал сам (20.10.2026) — логисту и исполнителю, что уже взяли задачу: ехать не нужно. */
    public static function auctionYours(Transport $t): self
    {
        return (new self($t, 'Вывоз не нужен '.$t->title(), 'забрал покупатель аукциона', true, true, '/transports'))->variant('auction-yours', 'Вывоз не нужен');
    }

    public static function cancelledYoursMany(int $n, ?string $reason): self
    {
        return (new self(null, 'Отменено '.$n.' '.Plural::of($n, ['вывоз', 'вывоза', 'вывозов']), $reason, true, true, '/transports?preset=all'))->variant('cancelled-yours-many', 'Вывозы отменены пачкой');
    }

    /** «Куда везти» поменял не тот, кто везёт, — логисту и исполнителю, у кого задача уже в работе. */
    public static function rerouted(Transport $t): self
    {
        return (new self($t, 'Куда везти '.$t->title(), $t->routeLabel() ?? 'пока неизвестно', true, true))->variant('rerouted', 'Куда везти');
    }

    /**
     * ТС отдали менеджеру — в сделку, другому или в гараж, — пока вывоз в работе (10.11.2026, админ: «когда отдаю — нужно,
     * чтобы исполнителя информировала, что ушла в гараж и какому менеджеру», «и не только в гараж»): логисту и исполнителю —
     * кому и куда теперь везти, в Telegram. Зовёт `Give` (`TellPickupWorkers`).
     */
    public static function given(Transport $t, Deal $deal): self
    {
        $route = $t->routeLabel();

        return (new self($t, ($deal->isGarage() ? 'В гараж: ' : 'В сделку: ').$t->title(),
            implode(', ', array_filter(['менеджер '.($deal->buyer?->shortName() ?? '—'), $route ? 'везти '.$route : null])), true, true))
            ->variant('given', 'Отдали менеджеру');
    }

    /** Везёт сам менеджер — логисту и исполнителю, что уже взяли задачу: ехать не нужно (10.11.2026). */
    public static function selfPickup(Transport $t): self
    {
        return (new self($t, 'Вывоз не нужен '.$t->title(), 'забирает сам менеджер'.(($m = $t->executor?->shortName()) ? ' '.$m : ''), true, true))->variant('self-pickup', 'Забирает менеджер');
    }

    /** «Уже вывезли» пачкой — другим ведущим одной строкой. */
    public static function backdatedMany(int $n): self
    {
        return (new self(null, 'Отмечено вывезенными '.$n, null, false, false, '/transports?preset=done'))->variant('backdated-many', 'Отмечены вывезенными');
    }

    /** Третий раз подряд не дозвонились — админам: решать, что дальше. */
    public static function unreachable(Transport $t): self
    {
        return (new self($t, 'Не дозвонились 3 раза '.$t->title(), implode(', ', array_filter([$t->carrier(), $t->ownerPhone()])), true, true))->variant('unreachable', 'Не дозвонились');
    }

    /** Город и адрес, откуда забирать. */
    private static function where(Transport $t): ?string
    {
        return implode(', ', array_filter([Choices::regionOf($t), $t->fromAddress()])) ?: null;
    }

    public function label(): string
    {
        return $this->variantLabel() ?? 'Вывоз';
    }

    public function title(): string
    {
        return $this->title;
    }

    public function text(): ?string
    {
        return $this->text ?: null;
    }

    public function href(): string
    {
        return Surface::Logistics->url($this->path ?? ($this->transport ? '/transports/'.$this->transport->id : '/transports?preset=new'));
    }

    public function offerNumber(): ?int
    {
        return $this->transport?->saleOffer()?->number;
    }

    public function category(): string
    {
        return 'logistics';
    }

    public function critical(): bool
    {
        return $this->critical;
    }

    public function toTelegram(): ?array
    {
        return $this->telegram ? ['title' => $this->title, 'lines' => [$this->text], 'button' => 'Открыть'] : null;
    }

    /**
     * Под заголовком — чем машину узнать (24.11.2026, менеджер: «Вывоз не нужен: Howo T5G, 2024» — «какой из? их два»):
     * госномер и VIN, сотруднику ещё номер убытка (исполнителю вендора и убытка не даём, как в окне вывоза), дальше откуда
     * забирать, если текст его не говорит, и суть.
     */
    public function telegramFor(User $user): ?array
    {
        $message = $this->toTelegram();
        $t = $this->transport;
        if (! $message || ! $t) {
            return $message;
        }
        $car = $t->car;
        $where = self::where($t);

        return [...$message, 'lines' => [
            Text::codes($car?->plate, $car?->vin, $user->isStaff() ? $car?->claim_ref : null),
            $where && ! str_contains((string) $this->text, $where) ? $where : null,
            $this->text,
        ]];
    }

    /** Машина вывоза — строкой капсулы и Telegram, из заголовка она уходит (`Text::tidy`). */
    public function car(): ?string
    {
        return $this->transport?->title() ?? parent::car();
    }

    /** Кнопка в Telegram — прямо в логистику. */
    public function telegramUrl(): string
    {
        return $this->href();
    }

    public function via(User $user): array
    {
        $via = parent::via($user);

        return $this->telegram ? $via : array_values(array_diff($via, [TelegramChannel::class]));
    }
}
