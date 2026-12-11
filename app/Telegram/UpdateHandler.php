<?php

namespace App\Telegram;

use App\Billing\Actions\ConfirmPayment;
use App\Billing\Actions\RecordPayment;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Billing\PaymentState;
use App\Billing\Robot;
use App\Chats\Actions\PostMessage;
use App\Chats\Message;
use App\Notifications\CounterOfferedNotice;
use App\Notifications\ExtraAskDecisionNotice;
use App\Notifications\RepriceAskNotice;
use App\Notifications\TakeApprovalNotice;
use App\Notifications\TelegramChannel;
use App\Notifications\YourTurnNotice;
use App\Offers\Actions\AnswerCounter;
use App\Offers\Actions\AnswerReprice;
use App\Offers\Actions\ApplyValuations;
use App\Offers\Actions\SettleExtraAsk;
use App\Offers\Bid;
use App\Offers\Deal;
use App\Offers\DiscloseDraft;
use App\Offers\ExtraAsk;
use App\Offers\RepriceAsk;
use App\Offers\TakeApproval;
use App\Offers\TakeApprovals;
use App\Offers\ValuationSheet;
use App\Offers\ValuationText;
use App\Offers\Warnings;
use App\Support\Ago;
use App\Support\Money;
use App\Support\Plural;
use App\Support\Surface;
use App\Telegram\Actions\DecideLogin;
use App\Telegram\Actions\LinkChat;
use App\Telegram\Actions\LogoutTelegram;
use App\Telegram\Actions\UnlinkChat;
use App\Telegram\Jobs\ValuationFromChat;
use App\Telegram\Messages\InvoiceOverdue;
use App\Telegram\Messages\PaymentClaimed;
use App\Telegram\Offers\OffersBot;
use App\Telegram\Offers\Subscriber;
use App\Users\Access\AccessCode;
use App\Users\Access\DecideCode;
use App\Users\User;
use App\Workflow\Actions\AnswerRequirement;
use App\Workflow\Actions\RemindAsks;
use App\Workflow\Requirement;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Одно обновление Telegram: нажатие кнопки под сообщением, личное
 * сообщение боту (`/start` — привязка и вход) или блокировка бота. Исключение наружу не выходит — одно битое обновление не
 * должно останавливать опрос.
 */
final class UpdateHandler
{
    public function __construct(private Bot $bot, private Journal $journal) {}

    /** @param array<string, mixed> $update */
    public function handle(array $update): void
    {
        // В переписку — до ответа бота, чтобы в диалоге вопрос стоял раньше ответа.
        $this->journal->received($update);
        try {
            if (is_array($update['callback_query'] ?? null)) {
                $this->press($update['callback_query']);
            } elseif (is_array($update['message'] ?? null)) {
                $this->message($update['message']);
            } elseif (is_array($update['my_chat_member'] ?? null)) {
                $this->member($update['my_chat_member']);
            }
        } catch (Throwable $e) {
            Log::error('Telegram: обновление не разобрано', ['update' => $update['update_id'] ?? null, 'error' => $e->getMessage()]);
        }
    }

    private function press(array $query): void
    {
        $press = Press::parse($query);
        if (! $press) {
            $this->bot->answer((string) ($query['id'] ?? ''), 'Кнопка устарела.');

            return;
        }
        // Вход подтверждает только тот, к чьему аккаунту привязан чат.
        if ($press->topic === 'login') {
            $this->login($press);

            return;
        }
        // Код от бота: «Продолжить» / «Войти» или «Это не я» — тоже только хозяин аккаунта.
        if ($press->topic === 'code') {
            $this->code($press);

            return;
        }
        // «Проставить / Завести» по оценке из фото — админу, тому, кто прислал (`ValuationFromChat`).
        if ($press->topic === 'valuation') {
            $this->valuation($press);

            return;
        }
        // Контрпредложение — менеджеру, отвечает он сам.
        if ($press->topic === 'counter') {
            $this->counter($press);

            return;
        }
        // Выросла закупочная — менеджеру, отвечает он сам.
        if ($press->topic === 'reprice') {
            $this->reprice($press);

            return;
        }
        // Согласие взять сделку — менеджеру, отвечает он сам.
        if ($press->topic === 'turn') {
            $this->turn($press);

            return;
        }
        // Ответ поставщика на доп. просьбу — берёт ли менеджер (18.11.2026, `Offers\ExtraAsk`).
        if ($press->topic === 'extra') {
            $this->extra($press);

            return;
        }
        // Согласовать «Беру в работу» за менеджера, нажатое модератором (07.12.2026, `Offers\TakeApprovals`) — любой админ.
        if ($press->topic === 'approve') {
            $this->approve($press);

            return;
        }
        // «Показать менеджеру» под письмом поставщика и кнопки его предпросмотра (11.12.2026, `LetterShow`) — сотрудник сделок.
        if ($press->topic === 'show') {
            $this->show($press);

            return;
        }
        if ($press->topic === 'disclose') {
            $this->disclose($press);

            return;
        }
        // Кнопки лежат в чатах владельца и админов, но переслать сообщение и нажать может кто угодно.
        if (! in_array($press->fromId, $this->bot->ownerChats(), true)) {
            $this->bot->answer($press->queryId, 'Кнопка не для этого аккаунта');

            return;
        }
        match ($press->topic) {
            'invoice' => $this->invoice($press),
            'claim' => $this->claim($press),
            default => $this->bot->answer($press->queryId, 'Кнопка устарела.'),
        };
    }

    /**
     * Ответ кнопкой из бота с переспросом той же строкой кнопок — одна дверь для контрпредложения, новой цены и согласия
     * (28.10.2026: три копии одного и того же). Действие из `$asks` — вопрос и «Да, …» / «Назад» (`{тема}:{id}:sure{действие}`);
     * «back» — исходные кнопки; «sure…» или действие без вопроса — ответ: `$answer(действие)` отдаёт [тост, строка итога,
     * кнопки после] или null — кнопка устарела; ValidationException — его текстом в ответ на нажатие.
     *
     * @param  callable(string): string  $text  тело сообщения со строкой итога
     * @param  list<array<string, string>>  $buttons  исходная строка кнопок
     * @param  list<list<array<string, mixed>>>  $open  ряд «Открыть …»
     * @param  array<string, array{0: string, 1: string}>  $asks  действие → [вопрос, подпись «Да, …»]
     * @param  callable(string): ?array{0: string, 1: string, 2?: list<list<array<string, mixed>>>}  $answer
     * @param  array<string, string>  $aliases  старые действия кнопок, что уже лежат в чатах («sure» контрпредложения)
     */
    private function confirmed(Press $press, string $topic, callable $text, array $buttons, array $open, array $asks, callable $answer, array $aliases = []): void
    {
        $action = $aliases[$press->action] ?? $press->action;
        if ($action === 'back' || isset($asks[$action])) {
            // Третьим — своё «нет» (19.11.2026, «Вы уверены?»: «Ещё подумаю», `Offers\Warnings`), иначе «Назад».
            [$question, $yes, $no] = ($asks[$action] ?? ['', '']) + [2 => 'Назад'];
            $this->bot->answer($press->queryId, $question !== '' ? 'Нужно подтвердить' : '');
            // Кнопки — рядом или рядами (согласие: «Беру в работу», под ним «Отказываюсь» и «Напомнить через…»).
            $this->bot->edit($press->chatId, $press->messageId, $text($question), [
                ...($action === 'back' ? self::rows($buttons) : [[['text' => $yes, 'callback_data' => "{$topic}:{$press->id}:sure{$action}"], ['text' => $no, 'callback_data' => "{$topic}:{$press->id}:back"]]]),
                ...$open]);

            return;
        }
        try {
            $done = $answer(str_starts_with($action, 'sure') ? substr($action, 4) : $action);
        } catch (ValidationException $e) {
            $this->bot->answer($press->queryId, (string) collect($e->errors())->flatten()->first());

            return;
        }
        if (! $done) {
            $this->bot->answer($press->queryId, 'Кнопка устарела.');

            return;
        }
        $this->bot->answer($press->queryId, $done[0]);
        $this->bot->edit($press->chatId, $press->messageId, $text($done[1]), $done[2] ?? $open);
    }

    /** Один ряд кнопок или уже ряды — рядами. @return list<list<array<string, string>>> */
    private static function rows(array $buttons): array
    {
        return isset($buttons[0]['text']) ? [$buttons] : $buttons;
    }

    /**
     * «Напомнить через…» в боте (19.11.2026, начальник): ряд кнопок 1–6 ч (`RemindAsks::CHOICES`) и «Назад»; выбор ставит
     * `remind_at` (`RemindAsks::set`) и правит сообщение «Напомним в 18:30», кнопки ответа остаются.
     *
     * @return array{0: string, 1: string, 2: list<list<array<string, string>>>}|null
     */
    private static function remind(Press $press, string $topic, string $which, Requirement|ExtraAsk $ask, User $user, array $buttons, array $open): ?array
    {
        if ($which === 'remind') {
            $hours = collect(RemindAsks::CHOICES)->map(fn ($label, $when) => ['text' => str_replace([' часов', ' часа', ' час'], ' ч', $label), 'callback_data' => "{$topic}:{$press->id}:in{$when}"])->values();

            return ['', 'Напомнить через', [...$hours->chunk(3)->map(fn ($row) => $row->values()->all())->all(), [['text' => 'Назад', 'callback_data' => "{$topic}:{$press->id}:back"]], ...$open]];
        }
        $at = str_starts_with($which, 'in') ? RemindAsks::at(substr($which, 2)) : null;
        if (! $at) {
            return null;
        }
        RemindAsks::set($ask, $at, $user);
        $when = 'Напомним '.RemindAsks::when($at);

        return [$when, $when, [...self::rows($buttons), ...$open]];
    }

    /** Строки уведомления — HTML-текстом сообщения бота: заголовок жирным, строки, ниже строка итога. */
    private static function body(string $title, array $lines): callable
    {
        // VIN — готовый HTML (`Text::vin`, <code>): приведение к строке его экранировало, и после нажатия кнопки в сообщении
        // вместо моноширинного VIN стояло «&lt;code&gt;».
        $lines = implode("\n", array_map(fn ($l) => $l instanceof Htmlable ? $l->toHtml() : e((string) $l), array_filter($lines, fn ($l) => $l !== null && $l !== '')));

        return fn (string $status) => '<b>'.e($title).'</b>'."\n".$lines.($status !== '' ? "\n\n".$status : '');
    }

    /**
     * Ответ на контрпредложение из бота (26.10.2026): «Отказаться» — сразу, «Согласен» — переспрашивает: согласие сразу
     * открывает сделку. Нажать может только сам менеджер.
     */
    private function counter(Press $press): void
    {
        $bid = Bid::with('offer')->find($press->id);
        $user = User::where('telegram_chat_id', $press->fromId)->first();
        if (! $bid || ! $user || $bid->user_id !== $user->id) {
            $this->bot->answer($press->queryId, 'Кнопка не для этого аккаунта');

            return;
        }
        // Строки — до ответа: согласие переписывает цену подтверждения, и «N вместо N» стало бы бессмысленным.
        $text = self::body(CounterOfferedNotice::telegramTitle($bid), CounterOfferedNotice::telegramLines($bid));
        $page = '/offers/'.$bid->offer->number;
        $open = [[TelegramChannel::button('Открыть', Surface::Site->url($page))]];
        if (! $bid->hasPendingCounter()) {
            $this->bot->answer($press->queryId, 'Контрпредложение уже не действует');
            $this->bot->edit($press->chatId, $press->messageId, $text('Уже не действует'), $open);

            return;
        }
        $this->confirmed($press, 'counter', $text,
            [['text' => 'Согласен', 'callback_data' => "counter:{$bid->id}:yes"], ['text' => 'Отказаться', 'callback_data' => "counter:{$bid->id}:no"]], $open,
            ['yes' => [Warnings::telegram('ТС закрепится за вами по этой цене.'), 'Да, согласен', Warnings::CANCEL],
                'no' => [Warnings::telegram(Warnings::BID_OFF), 'Да, отказываюсь', Warnings::CANCEL]],
            function (string $which) use ($bid, $user, $open) {
                if (! in_array($which, ['yes', 'no'], true)) {
                    return null;
                }
                $agree = $which === 'yes';
                app(AnswerCounter::class)($bid, $user, $agree);
                $deal = $agree ? $bid->offer->deal()->first() : null;

                return [$agree ? 'Сделка открыта' : 'Отказались',
                    $agree ? 'Согласие '.Ago::day(now(), true).', сделка открыта' : 'Отказ, прежняя цена в силе',
                    $deal ? [[TelegramChannel::button('Открыть сделку', Surface::Site->url($deal->href()))]] : $open];
            }, ['sure' => 'sureyes']);
    }

    /**
     * Ответ на новую цену из бота (28.10.2026, `RepriceAsk`): с 10.11.2026 цену называют на странице («Ввести цену»), здесь —
     * «Отказываюсь» с переспросом: отменяет сделку или снимает подтверждение. Нажать может только сам менеджер.
     */
    private function reprice(Press $press): void
    {
        $ask = RepriceAsk::with(['offer', 'deal', 'bid'])->find($press->id);
        $user = User::where('telegram_chat_id', $press->fromId)->first();
        if (! $ask || ! $user || $ask->user_id !== $user->id) {
            $this->bot->answer($press->queryId, 'Кнопка не для этого аккаунта');

            return;
        }
        $text = self::body(RepriceAskNotice::telegramTitle($ask), RepriceAskNotice::telegramLines($ask));
        $open = [[TelegramChannel::button($ask->agreesOnly() ? 'Открыть' : 'Ввести цену', Surface::Site->url($ask->deal_id ? $ask->deal->href() : '/offers/'.$ask->offer->number))]];
        if (! $ask->alive()) {
            $this->bot->answer($press->queryId, 'Уже не действует');
            $this->bot->edit($press->chatId, $press->messageId, $text('Уже не действует'), $open);

            return;
        }
        $this->confirmed($press, 'reprice', $text, RepriceAskNotice::buttons($ask), $open,
            ['no' => [Warnings::telegram($ask->declineMeans()), 'Да, отказываюсь', Warnings::CANCEL],
                'yes' => [Warnings::telegram('Закупочная станет '.Money::rub($ask->to_price).'.'), 'Да, согласен', Warnings::CANCEL]],
            function (string $which) use ($ask, $user) {
                // Гаражная — «Согласен» на новую закупочную (17.11.2026, `RepriceAsk::agreesOnly`).
                if ($which === 'yes' && $ask->agreesOnly()) {
                    app(AnswerReprice::class)->agreeCost($ask, $user);

                    return ['Согласились', 'Согласие '.Ago::day(now(), true)];
                }
                // Цену называют на странице (10.11.2026); прежнее «Согласен» из старых сообщений — туда же.
                if ($which !== 'no') {
                    return null;
                }
                app(AnswerReprice::class)->decline($ask, $user);

                return ['Отказались', 'Отказ '.Ago::day(now(), true)];
            });
    }

    /**
     * Согласие менеджера из бота (27.10.2026, владелец: «в боте сразу кнопки»): «Беру в работу» и «Отказываюсь» переспрашивают
     * — первое необратимо (дальше письмо поставщику «актуально»), второе отменяет сделку; «Напомнить через…» — часы (`remind`). Ответ — тот же
     * `AnswerRequirement`, что кнопка на странице сделки. Нажать может только сам менеджер.
     */
    private function turn(Press $press): void
    {
        $r = Requirement::with(['offer', 'deal', 'stage'])->find($press->id);
        $user = User::where('telegram_chat_id', $press->fromId)->first();
        if (! $r || ! $user || $r->user_id !== $user->id) {
            $this->bot->answer($press->queryId, 'Кнопка не для этого аккаунта');

            return;
        }
        $text = self::body(YourTurnNotice::telegramTitle($r), YourTurnNotice::telegramLines($r));
        $open = [[TelegramChannel::button('Открыть сделку', Surface::Site->url($r->deal?->href() ?? "/deals/{$r->deal_id}"))]];
        if (! $r->isOpen()) {
            $this->bot->answer($press->queryId, 'Уже отвечено');
            // Ответил за него админ — так и пишем (`Requirement::closeOpen`, `closed_by: staff`).
            $who = ($r->answer['closed_by'] ?? null) === 'staff' ? 'Ответили за менеджера: ' : 'Уже отвечено: ';
            $this->bot->edit($press->chatId, $press->messageId, $text($who.mb_lcfirst((string) ($r->answer['exit'] ?? ''))), $open);

            return;
        }
        $this->confirmed($press, 'turn', $text, YourTurnNotice::consentButtons($r), $open,
            ['take' => [Warnings::telegram(Warnings::TAKE), 'Да, беру', Warnings::CANCEL], 'drop' => [Warnings::telegram(Warnings::DEAL_OFF), 'Да, отказываюсь', Warnings::CANCEL]],
            function (string $which) use ($r, $user, $press, $open) {
                if ($which === 'remind' || str_starts_with($which, 'in')) {
                    return self::remind($press, 'turn', $which, $r, $user, YourTurnNotice::consentButtons($r), $open);
                }
                $exit = in_array($which, ['take', 'drop'], true) ? YourTurnNotice::consentExit($r, $which) : null;
                if (! $exit) {
                    return null;
                }
                app(AnswerRequirement::class)($r, $exit, $user);

                return [$exit->label, $exit->label.' '.Ago::day(now(), true)];
            });
    }

    /** «Беру в работу» / «Отказываюсь» по доп. просьбе (`ExtraAskDecisionNotice`): нажать может только менеджер сделки. */
    private function extra(Press $press): void
    {
        $ask = ExtraAsk::with(['offer', 'deal'])->find($press->id);
        $user = User::where('telegram_chat_id', $press->fromId)->first();
        if (! $ask || ! $user || ! $ask->deal || $ask->deal->buyer_id !== $user->id) {
            $this->bot->answer($press->queryId, 'Кнопка не для этого аккаунта');

            return;
        }
        $notice = ExtraAskDecisionNotice::class;
        $text = self::body($notice::question($ask).': '.$ask->offer->titleWithYear(), Text::lines($ask->offer, 'Поставщик ответил на просьбу: '.$ask->phrase()));
        $open = [[TelegramChannel::button('Открыть сделку', Surface::Site->url($ask->deal->href()))]];
        $labels = ExtraAsk::labels($ask->deal);
        if (! $ask->isOpen() || ! $ask->deal->isActive()) {
            $this->bot->answer($press->queryId, 'Уже отвечено');
            $this->bot->edit($press->chatId, $press->messageId, $text('Уже отвечено'), $open);

            return;
        }
        $this->confirmed($press, 'extra', $text, $notice::buttons($ask), $open,
            ['take' => [Warnings::telegram(Warnings::TAKE), 'Да, беру', Warnings::CANCEL], 'drop' => [Warnings::telegram(Warnings::DEAL_OFF), 'Да, отказываюсь', Warnings::CANCEL]],
            function (string $which) use ($ask, $user, $labels, $press, $open, $notice) {
                if ($which === 'remind' || str_starts_with($which, 'in')) {
                    return $ask->phase() === ExtraAsk::MANAGER ? self::remind($press, 'extra', $which, $ask, $user, $notice::buttons($ask), $open) : null;
                }
                if (! in_array($which, [ExtraAsk::TAKE, ExtraAsk::DROP], true)) {
                    return null;
                }
                app(SettleExtraAsk::class)->decide($ask->deal, $which, $user);

                return [$labels[$which], $labels[$which].' '.Ago::day(now(), true)];
            });
    }

    /**
     * От админа — в очередь чтения: фото, скрин, картинка файлом, таблица (`ValuationSheet::EXTENSIONS`: Альфа шлёт оценки
     * Excel-файлом, 03.11.2026 — бот их молча пропускал, хотя окно «Оценить → Из текста» их читает) или текст «номер сумма».
     * Подпись к файлу читается вместе с ним. false — не это.
     */
    private function valuationMessage(int $chatId, array $message): bool
    {
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        $doc = is_array($message['document'] ?? null) ? $message['document'] : null;
        $photo = is_array($message['photo'] ?? null) && $message['photo'] ? end($message['photo']) : null;
        $file = match (true) {
            $photo !== null => ['kind' => ValuationFromChat::PHOTO] + $photo,
            $doc && str_starts_with((string) ($doc['mime_type'] ?? ''), 'image/') => ['kind' => ValuationFromChat::PHOTO] + $doc,
            $doc && in_array(strtolower(pathinfo((string) ($doc['file_name'] ?? ''), PATHINFO_EXTENSION)), ValuationSheet::EXTENSIONS, true) => ['kind' => ValuationFromChat::SHEET] + $doc,
            default => null,
        };
        $rows = ! $file && $text !== '' && ! str_starts_with($text, '/') ? ValuationText::parse($text)['rows'] : [];
        if (! $file && ! collect($rows)->contains(fn ($r) => $r['amount'] !== null)) {
            return false;
        }
        $user = User::where('telegram_chat_id', $chatId)->first();
        if (! $user?->isAdmin()) {
            return false;
        }
        ValuationFromChat::dispatch($chatId, $user->id,
            $file ? ['kind' => $file['kind'], 'file_id' => (string) $file['file_id'], 'file_unique_id' => (string) $file['file_unique_id']] : null,
            $text === '' ? null : $text);
        $this->reply($chatId, match ($file['kind'] ?? null) {
            ValuationFromChat::PHOTO => 'Читаю фото…',
            ValuationFromChat::SHEET => 'Читаю таблицу…',
            default => 'Разбираю…',
        }, null);

        return true;
    }

    /**
     * «Проставить N» — закупочные строк, что встают без спора (`fill`); «Завести N» — черновики по номерам, которых в CRM
     * нет. Нажимает только тот админ, что прислал; разбор живёт сутки и срабатывает один раз.
     */
    private function valuation(Press $press): void
    {
        $user = User::where('telegram_chat_id', $press->fromId)->first();
        $saved = Cache::get("valuation-bot:{$press->id}");
        if (! $user?->isAdmin() || ! $saved || $saved['user'] !== $user->id) {
            $this->bot->answer($press->queryId, $saved ? 'Кнопка не для этого аккаунта' : 'Разбор устарел, нужно прислать фото ещё раз');

            return;
        }
        if (! in_array($press->action, ['apply', 'create'], true)) {
            $this->bot->answer($press->queryId, 'Кнопка устарела.');

            return;
        }
        $create = $press->action === 'create';
        // Двойное нажатие (бывает на телефоне) — второе ждёт первое и видит уже сделанное, а не пишет ещё раз: иначе по
        // машине с подтверждениями встала бы вторая переоценка и второе уведомление админам.
        $lock = Cache::lock("valuation-bot:{$press->id}:press", 60);
        if (! $lock->block(30)) {
            $this->bot->answer($press->queryId, 'Ещё записываю прошлое нажатие');

            return;
        }
        try {
            $saved = Cache::get("valuation-bot:{$press->id}") ?? $saved;
            // Подозрительные суммы кнопкой не берутся — их решают в окне оценки (`MatchValuations::suspicious`).
            // Архивное — тоже нет (14.11.2026): убранное возвращают только галкой в окне.
            $sure = array_keys(array_filter($saved['create'] ?? [], fn ($row) => ! ($row['suspicious'] ?? false) && ! ($row['archived'] ?? false)));
            // «Завести N» заводит черновики и только: VIN и город найденных машин пишет «Проставить» (и только своих строк).
            $r = $create
                ? app(ApplyValuations::class)($user, ['vin' => [], 'city' => []] + $saved, [], create: $sure)
                : app(ApplyValuations::class)($user, $saved, $saved['sure'] ?? $saved['checkable']);
            // Нажатая часть больше не повторяется; вторая кнопка остаётся, пока её не нажали.
            $create ? $saved['create'] = [] : $saved['checkable'] = $saved['sure'] = $saved['vin'] = $saved['city'] = [];
            Cache::put("valuation-bot:{$press->id}", $saved, now()->addDay());
        } finally {
            $lock->release();
        }
        $said = array_filter([$r['done'] ? 'Проставлено '.$r['done'] : null, $r['repriced'] ? 'на переоценку '.$r['repriced'].', у них уже есть подтверждения' : null,
            $r['created'] ? 'заведено '.count($r['created']) : null, $r['vin'] ? 'VIN вписан: '.$r['vin'] : null, $r['city'] ? 'город вписан: '.$r['city'] : null,
            $r['vin_taken'] ? 'VIN занят другим предложением: '.$r['vin_taken'] : null]);
        $line = $said ? Str::ucfirst(implode(', ', $said)) : 'Ничего не изменилось';
        $this->bot->answer($press->queryId, $line);
        $this->bot->send($press->chatId, $line, null, replyTo: $press->messageId);
    }

    /** «Оплачен» под просроченным счётом — оплата на весь остаток от имени владельца. */
    private function invoice(Press $press): void
    {
        $invoice = Invoice::with(['party', 'vehicle'])->find($press->id);
        if (! $invoice) {
            $this->bot->answer($press->queryId, 'Счёт удалён.');

            return;
        }
        $message = new InvoiceOverdue($invoice);
        if ($invoice->state !== InvoiceState::Issued || $invoice->remaining() <= 0) {
            $this->bot->answer($press->queryId, 'Уже '.mb_strtolower($invoice->state->label()).'.');
            $this->bot->edit($press->chatId, $press->messageId, $message->text($invoice->state->label()), $message->afterDecision());

            return;
        }
        // Подбор — только принимающий оплату подбора (08.12.2026, `FeeTakers`).
        if (! \App\Billing\FeeTakers::may(User::where('telegram_chat_id', $press->fromId)->first(), $invoice)) {
            $this->bot->answer($press->queryId, \App\Billing\FeeTakers::why().'.');

            return;
        }
        $owner = Robot::user();
        app(RecordPayment::class)($invoice, $owner, $invoice->remaining(), null, PaymentSource::Bank, null, 'из Telegram');
        $this->bot->answer($press->queryId, 'Оплачен.');
        $this->bot->edit($press->chatId, $press->messageId, $message->text('Оплачен '.Ago::day(now(), true)), $message->afterDecision());
    }

    /** «Поступило» под сообщением менеджера — заявленная оплата становится оплатой. */
    private function claim(Press $press): void
    {
        $payment = Payment::with(['invoice.party', 'invoice.deal.offer', 'invoice.deal.buyer'])->find($press->id);
        if (! $payment) {
            $this->bot->answer($press->queryId, 'Заявка удалена.');

            return;
        }
        $message = new PaymentClaimed($payment);
        if ($payment->state !== PaymentState::Claimed) {
            $this->bot->answer($press->queryId, 'Уже '.mb_strtolower($payment->state->label()).'.');
            $this->bot->edit($press->chatId, $press->messageId, $message->text($payment->state->label()), $message->afterDecision());

            return;
        }
        // Кнопка старого сообщения у заявки, которую проверяем не мы (`Payment::staffChecks`): словами, без подтверждения.
        if ($wait = $payment->staffWait()) {
            $this->bot->answer($press->queryId, 'Нельзя подтвердить: '.$wait.'.');

            return;
        }
        if (! \App\Billing\FeeTakers::may(User::where('telegram_chat_id', $press->fromId)->first(), $payment->invoice)) {
            $this->bot->answer($press->queryId, \App\Billing\FeeTakers::why().'.');

            return;
        }
        $owner = Robot::user();
        app(ConfirmPayment::class)($payment, $owner);
        $this->bot->answer($press->queryId, 'Поступила.');
        $this->bot->edit($press->chatId, $press->messageId, $message->text('Поступила '.Ago::day(now(), true)), $message->afterDecision());
    }

    /**
     * «Согласовать» / «Не согласовать» под просьбой модератора (`TakeApprovalNotice`): одно нажатие, без переспроса — скорость
     * важнее, ошибку отменяют «Отменить шаг» в CRM. Нажать может только админ; сообщение становится итогом, копии у других
     * админов снимаются (`TakeApprovals::decide`).
     */
    private function approve(Press $press): void
    {
        $user = User::where('telegram_chat_id', $press->fromId)->first();
        if (! $user?->isAdmin()) {
            $this->bot->answer($press->queryId, 'Кнопка не для этого аккаунта');

            return;
        }
        $a = TakeApproval::with(['asker', 'exit', 'deal.buyer', 'offer', 'decider'])->find($press->id);
        if (! $a?->offer) {
            $this->bot->answer($press->queryId, 'Просьбы уже нет');

            return;
        }
        $text = self::body($a->phrase(), TakeApprovalNotice::lines($a));
        $open = [[TelegramChannel::button('Открыть сделку', Surface::Crm->url('/offers/'.$a->offer->number))]];
        $said = fn (TakeApproval $x) => match ($x->decision) {
            TakeApproval::APPROVED => 'Согласовал '.($x->decider?->name ?? 'админ').' '.Ago::day($x->decided_at ?? now(), true),
            TakeApproval::DECLINED => 'Не согласовал '.($x->decider?->name ?? 'админ').' '.Ago::day($x->decided_at ?? now(), true),
            TakeApproval::WITHDRAWN => 'Просьбу отозвали',
            default => 'Уже не нужно: сделка ушла с этого шага',
        };
        if (! $a->isOpen()) {
            $this->bot->answer($press->queryId, 'Уже решено');
            $this->bot->edit($press->chatId, $press->messageId, $text($said($a)), $open);

            return;
        }
        // Нажатое сообщение остаётся итогом: снимаются только копии (`Retract` по предмету).
        ChatMessage::where('chat_id', $press->chatId)->where('message_id', $press->messageId)->update(['subject' => null]);
        try {
            $done = TakeApprovals::decide($a, $press->action === 'ok', $user);
        } catch (ValidationException $e) {
            $this->bot->answer($press->queryId, (string) collect($e->errors())->flatten()->first());

            return;
        }
        $done = $done?->fresh(['decider']) ?? $a->fresh(['decider']);
        $this->bot->answer($press->queryId, $done->decision === TakeApproval::APPROVED ? 'Согласовано' : ($done->decision === TakeApproval::DECLINED ? 'Не согласовано' : 'Уже не нужно'));
        $this->bot->edit($press->chatId, $press->messageId, $text($said($done)), $open);
    }

    /**
     * «Показать менеджеру» под письмом поставщика (11.12.2026, владелец: «чтобы не приходилось в CRM лезть», `LetterShow`): письмо ждёт
     * разбора — предпросмотр того, что уйдёт, ответом на уведомление (`DiscloseDraft`: то же, что окно «Что видит менеджер» ставит само,
     * `LetterView`). Свой открытый черновик того же письма — тот же, предпросмотр заново внизу.
     */
    private function show(Press $press): void
    {
        $user = User::where('telegram_chat_id', $press->fromId)->first();
        if (! $user?->canEditDeals()) {
            $this->bot->answer($press->queryId, 'Кнопка не для этого аккаунта');

            return;
        }
        $review = \App\Offers\ReplyReview::pending()->where('message_id', $press->id)->with(['deal.offer', 'deal.buyer', 'message.thread'])->first();
        $deal = $review?->deal;
        $letter = $review?->message;
        if (! $deal?->buyer_id || ! $deal->isActive() || ! $letter || \App\Offers\InsurerReplies::announces($letter)) {
            $this->bot->answer($press->queryId, 'Письмо уже разобрано');

            return;
        }
        $draft = DiscloseDraft::where('user_id', $user->id)->where('message_id', $letter->id)->where('state', DiscloseDraft::DRAFT)->latest('id')->first();
        if (! $draft) {
            $view = \App\Offers\LetterView::of($deal, collect([$letter]), $letter);
            $items = $view['items']->keyBy('key');
            // Файл — именем, как его прислали («Дк и акт Scania.pdf»), а не именем на диске с дефисами; счёт — «Счёт поставщика».
            $attached = \App\Offers\LetterFiles::of($letter);
            $label = function (string $k) use ($items, $attached, $deal): string {
                $i = $items[$k];
                $sent = ($i['media'] ?? null)
                    ? $attached->first(fn ($a) => \App\Offers\LetterFiles::existing($deal->offer, $a)?->id === $i['media']->id)?->filename
                    : ($i['file'] ?? null);

                return match (true) {
                    $k === \App\Offers\ManagerView::CONTACT => 'Контакт для получения',
                    ($i['short'] ?? null) === 'счёт' => 'Счёт поставщика',
                    (bool) $sent => (string) $sent,
                    default => (string) $i['label'],
                };
            };
            $draft = DiscloseDraft::create([
                'deal_id' => $deal->id, 'message_id' => $letter->id, 'user_id' => $user->id, 'chat_id' => $press->chatId, 'state' => DiscloseDraft::DRAFT,
                'show' => array_map(fn ($k) => ['key' => $k, 'label' => $label($k)], $view['show']),
                'lines' => $view['lines']->pluck('value')->values()->all(),
                'text' => $view['draft'],
                'step_id' => $view['stepOn'] ? $view['step']?->id : null,
            ]);
        }
        $this->bot->answer($press->queryId, 'Проверьте, что уйдёт менеджеру');
        $this->preview($draft, $press->messageId);
    }

    /** Предпросмотр черновика внизу чата; прежний — удаляется. */
    private function preview(DiscloseDraft $draft, ?int $replyTo = null): void
    {
        $old = $draft->preview_id;
        $message = new \App\Telegram\Messages\DisclosePreview($draft);
        $sent = $this->bot->send((int) $draft->chat_id, $message->text(), $message->keyboard(), false, $replyTo);
        $sent && $draft->update(['preview_id' => (int) $sent->message_id]);
        if ($old && $old !== (int) $sent?->message_id) {
            $this->forget((int) $draft->chat_id, (int) $old);
        }
    }

    private function forget(int $chatId, int $messageId): void
    {
        try {
            $this->bot->delete($chatId, $messageId);
        } catch (Throwable) {
            // Старше 48 часов или уже удалено — остаётся в чате, кнопки у него устарели.
        }
    }

    /** «Отправить / Изменить текст / Отмена» под предпросмотром — только тот, кто открыл. */
    private function disclose(Press $press): void
    {
        $user = User::where('telegram_chat_id', $press->fromId)->first();
        $draft = DiscloseDraft::with(['deal.offer', 'deal.buyer', 'letter', 'step'])->find($press->id);
        if (! $draft || ! $user || $draft->user_id !== $user->id) {
            $this->bot->answer($press->queryId, 'Кнопка не для этого аккаунта');

            return;
        }
        if (! $draft->isOpen()) {
            $this->bot->answer($press->queryId, $draft->state === DiscloseDraft::SENT ? 'Уже показано менеджеру' : 'Отменено');

            return;
        }
        if ($press->action === 'no') {
            $draft->update(['state' => DiscloseDraft::CANCELLED]);
            $this->bot->answer($press->queryId, 'Отменено');
            $this->forget($press->chatId, $press->messageId);

            return;
        }
        if ($press->action === 'edit') {
            $this->bot->answer($press->queryId, '');
            $now = trim((string) $draft->text);
            $ask = $this->bot->ask($press->chatId, 'Напишите текст, который отправить менеджеру'.($now !== '' ? "\n\n<code>".e(mb_substr($now, 0, 3000)).'</code>' : ''), 'Текст менеджеру', $press->messageId);
            $ask?->update(['subject' => 'disclose-text:'.$draft->id]);

            return;
        }
        $this->sendDraft($press, $draft, $user);
    }

    /** Показать менеджеру то, что в черновике: та же дверь, что окно CRM (`SetManagerView`, одно письмо). */
    private function sendDraft(Press $press, DiscloseDraft $draft, User $user): void
    {
        $deal = $draft->deal;
        $letter = $draft->letter;
        $message = new \App\Telegram\Messages\DisclosePreview($draft);
        // Пока смотрели, письмо разобрали в CRM или показал другой сотрудник — второй раз не показываем.
        if (! $letter || ! $deal?->isActive() || ! \App\Offers\ReplyReview::pending()->where('message_id', $letter->id)->exists()) {
            $draft->update(['state' => DiscloseDraft::CANCELLED]);
            $this->bot->answer($press->queryId, 'Письмо уже разобрано');
            $this->bot->edit($press->chatId, $press->messageId, str_replace('Показать менеджеру', 'Не показали менеджеру', $message->text('Письмо уже разобрано')));

            return;
        }
        $show = array_column($draft->show ?? [], 'key');
        try {
            \App\Offers\Actions\SetManagerView::guard($show, [], $draft->text, $letter);
            $done = app(\App\Offers\Actions\SetManagerView::class)($deal, $user, $show, [], $draft->text, $letter, $draft->step, $draft->lines ?? []);
        } catch (ValidationException $e) {
            $this->bot->answer($press->queryId, (string) collect($e->errors())->flatten()->first());

            return;
        }
        $draft->update(['state' => DiscloseDraft::SENT]);
        // Шаг ушёл на этап с нашим письмом — вопрос про письмо на следующей странице CRM, как после окна (`DisclosureController::view`).
        $offer = $deal->offer->fresh();
        if ($done['moved'] && $offer->position()?->letterStatus() === 'unsent' && ($url = $offer->vendorLetterUrl())) {
            \App\Mail\LetterPrompt::ask($user, $offer, $url.'&then=close');
        }
        $this->bot->answer($press->queryId, $done['moved'] ? 'Показано менеджеру, шаг пройден' : 'Показано менеджеру');
        $this->bot->edit($press->chatId, $press->messageId, $message->text($user->shortName().' '.Ago::day(now(), true)));
    }

    /** Новый текст показа — ответом на «Напишите текст…»: в черновик, предпросмотр заново внизу. */
    private function discloseText(int $chatId, int $draftId, array $message): void
    {
        $user = User::where('telegram_chat_id', $chatId)->first();
        $draft = DiscloseDraft::find($draftId);
        if (! $draft || ! $user || $draft->user_id !== $user->id || ! $draft->isOpen()) {
            $this->reply($chatId, 'Этот показ уже закрыт', null);

            return;
        }
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        if ($text === '') {
            $this->reply($chatId, 'Нужен текст сообщением', null);

            return;
        }
        try {
            \App\Offers\SupplierPhones::guardText($text, ['text']);
        } catch (ValidationException $e) {
            $this->reply($chatId, e((string) collect($e->errors())->flatten()->first()), null);

            return;
        }
        $draft->update(['text' => mb_substr($text, 0, 5000)]);
        ($to = (int) data_get($message, 'reply_to_message.message_id', 0)) && $this->forget($chatId, $to);
        $this->preview($draft);
    }

    /** «Войти» или «Это не я» под «Вход на xcar.ru». */
    private function login(Press $press): void
    {
        $token = StartLink::tokenOf($press->id);
        $attempt = $token ? StartLink::attempt($token) : null;
        $user = User::where('telegram_chat_id', $press->fromId)->first();
        if (! $attempt || ! $user || ($attempt['user'] ?? $user->id) !== $user->id) {
            $this->bot->answer($press->queryId, 'Ссылка устарела');
            $this->bot->edit($press->chatId, $press->messageId, '<b>Вход на xcar.ru</b>'."\n".'Ссылка устарела');

            return;
        }
        if ($attempt['state'] !== 'wait') {
            $this->bot->answer($press->queryId, $attempt['state'] === 'ok' ? 'Уже вошли' : 'Уже отклонено');

            return;
        }
        $allow = $press->action === 'ok';
        app(DecideLogin::class)($token, $user, $allow);
        $this->bot->answer($press->queryId, $allow ? 'Входим' : 'Вход отклонён');
        $this->bot->edit($press->chatId, $press->messageId, '<b>Вход на xcar.ru</b>'."\n".e($attempt['device'])."\n\n".($allow ? 'Вошли ' : 'Отклонено ').Ago::day(now(), true));
    }

    /**
     * Привязка из окна замка: чат — к аккаунту, а запись привязки одобрена — браузер, который её просил, сразу заводится
     * устройством без кода (владение этим Telegram только что доказано нажатием «Запустить»).
     */
    private function linkFromLock(int $chatId, int $id, ?string $username): void
    {
        $access = AccessCode::with('user')->find($id);
        if (! $access || $access->purpose !== 'link' || ! $access->isLive() || $access->approved_at || ! $access->user) {
            $this->reply($chatId, 'Ссылка устарела, нужно ещё раз нажать «Подключить Telegram»', null);

            return;
        }
        $user = $access->user;
        app(LinkChat::class)($user, $chatId, $username);
        app(DecideCode::class)($access, true);
        [$line, $button] = $this->welcome($user);
        $this->reply($chatId, '<b>'.e($user->firstName()).', готово</b>'."\n".$line, [[$button]]);
    }

    /** Кнопка под кодом (Access\SendCode): браузер, который ждёт, закончит сам. */
    private function code(Press $press): void
    {
        $access = AccessCode::with('user')->find($press->id);
        if (! $access || (int) $access->user?->telegram_chat_id !== $press->fromId) {
            $this->bot->answer($press->queryId, 'Код устарел');

            return;
        }
        if ($access->approved_at || ! $access->isLive()) {
            $this->bot->answer($press->queryId, $access->approved_at ? 'Уже подтверждено' : 'Код устарел');
            $access->approved_at || $this->bot->edit($press->chatId, $press->messageId, 'Код устарел'."\n".e($access->label));

            return;
        }
        $allow = $press->action === 'ok';
        app(DecideCode::class)($access, $allow);
        $this->bot->answer($press->queryId, $allow ? 'Готово, возвращайтесь в XCAR' : 'Отклонено');
        $word = $allow ? ($access->purpose === 'login' ? 'Вошли ' : 'Подтверждено ') : 'Отклонено ';
        $this->bot->edit($press->chatId, $press->messageId, $word.now()->format('H:i')."\n".e($access->label));
    }

    /** Человек заблокировал бота — уведомлениям туда больше не пробиться. */
    private function member(array $update): void
    {
        if (data_get($update, 'chat.type') === 'private' && in_array(data_get($update, 'new_chat_member.status'), ['kicked', 'left'], true)) {
            app(UnlinkChat::class)->byChat((int) data_get($update, 'chat.id'));
        }
    }

    /** Личное сообщение: `/start` со ссылкой из приложения — привязка или вход; голый `/start` — кто на связи; остальное — молча. */
    private function message(array $message): void
    {
        $chatId = (int) data_get($message, 'chat.id', 0);
        if ($chatId === 0 || data_get($message, 'chat.type', 'private') !== 'private') {
            return;
        }
        if (preg_match('~^/logout(?:@\w+)?$~', trim((string) ($message['text'] ?? ''))) === 1) {
            $out = app(LogoutTelegram::class)($chatId);
            $this->reply($chatId, match (true) {
                $out === LogoutTelegram::LOCKED => 'Выйти нельзя, пока вход в XCAR только через Telegram',
                $out instanceof User => 'Выход из аккаунта '.e($out->name),
                default => 'Вход не выполнен',
            }, $out === LogoutTelegram::LOCKED ? null : [[['text' => 'Войти через XCAR', 'url' => ConnectLink::url(ConnectLink::MAIN)]]]);

            return;
        }
        // Ссылка из приложения — `L…`, `K…`, `I…`; прочее (`?start=hi` из приглашения владельца) — как голый /start.
        if (preg_match('~^/start(?:@\w+)?\s+([LKI]\S*)$~', trim((string) ($message['text'] ?? '')), $m) === 1) {
            $this->start($chatId, $m[1], data_get($message, 'from.username'));

            return;
        }
        // Ответ (свайп) на сообщение чата от бота — в этот чат на сайте (19.11.2026).
        if ($this->replied($chatId, $message)) {
            return;
        }
        // Скрин СМС с оценками или текст «номер сумма» от админа — закупочные (28.10.2026, `ValuationFromChat`): читается
        // очередью, ответ — что по каждому номеру и кнопка «Проставить N».
        if ($this->valuationMessage($chatId, $message)) {
            return;
        }
        // Нераспознанное — молча (решение владельца 30.09.2026: «Бот на связи» на каждое слово раздражал);
        // на голый /start — кто на связи: это первое, что человек нажимает в боте.
        if (preg_match('~^/start(?:@\w+)?(?:\s+\S+)?$~', trim((string) ($message['text'] ?? ''))) !== 1) {
            return;
        }
        // Владельцу — тот же ответ, что всем (21.10.2026: молчание на /start выглядело как сломанный бот).
        $owner = $this->bot->ownerChatId();
        if ($owner === null) {
            $this->reply($chatId, "Ваш chat_id: <code>{$chatId}</code>\nВпишите его в TELEGRAM_OWNER_CHAT_ID и перезапустите приложение", null);

            return;
        }
        $linked = User::where('telegram_chat_id', $chatId)->first();
        if ($linked) {
            $this->reply($chatId, 'Привязан к аккаунту '.e($linked->name).' на xcar.ru', [[$this->open()], ...$this->offersBot($linked)]);

            return;
        }
        // Уже подключён к боту предложений (id личного чата у ботов один) — узнаём без второго входа (21.10.2026).
        // Только у кого основной ещё не привязан: иначе уведомления молча переехали бы с его прежнего Telegram сюда.
        $known = Subscriber::where('chat_id', $chatId)->first()?->user;
        if ($known && $known->telegram_chat_id === null && ConnectLink::allows($known)) {
            $this->connected($known, $chatId, data_get($message, 'from.username'));

            return;
        }
        // Незнакомый: два бота и вход через XCAR (21.10.2026, владелец: «скинул ссылку на бота — и менеджеры залогинились»).
        $this->reply($chatId, ConnectLink::intro(), [[['text' => 'Войти через XCAR', 'url' => ConnectLink::url(ConnectLink::MAIN)]]]);
    }

    /** Ссылка привязки (`/start L…`, из приложения или «Войти через XCAR») или узнали по боту предложений: привязка и первое слово о деле. */
    public function connected(User $user, int $chatId, ?string $username): void
    {
        app(LinkChat::class)($user, $chatId, $username);
        [$line, $button] = $this->welcome($user);
        $this->reply($chatId, '<b>'.e($user->firstName()).', готово</b>'."\n".$line, [[$button], ...$this->offersBot($user)]);
    }

    /**
     * Кнопка «Подключить @xcar_offers_bot» — тому, кому бот предложений служит и кто на него ещё не подписан.
     *
     * @return list<list<array{text: string, url: string}>>
     */
    private function offersBot(User $user): array
    {
        $url = app(OffersBot::class)->startUrl('hi');
        if (! $url || ! Subscriber::eligible($user) || Subscriber::subscribed($user)) {
            return [];
        }

        return [[['text' => 'Подключить @'.app(OffersBot::class)->username(), 'url' => $url]]];
    }

    private function start(int $chatId, string $payload, ?string $username): void
    {
        $link = StartLink::parse($payload);
        if ($link === null) {
            $this->reply($chatId, 'Ссылка не подходит, нужно ещё раз нажать «Привязать» в профиле', [[$this->profile()]]);

            return;
        }
        if ($link[0] === 'login') {
            $this->askLogin($chatId, $link[1]);

            return;
        }
        if ($link[0] === 'code') {
            $this->linkFromLock($chatId, $link[1], $username);

            return;
        }
        [, $userId, $expired] = $link;
        $user = User::find($userId);
        if (! $user || $expired) {
            $this->reply($chatId, 'Ссылка устарела, нужно ещё раз нажать «Привязать» в профиле', [[$this->profile()]]);

            return;
        }
        $this->connected($user, $chatId, $username);
    }

    /**
     * Первое слово бота после «Запустить» — о деле, а не о боте: сколько сделок в работе и где ждут ответа менеджера.
     *
     * @return array{0: string, 1: array{text: string, url: string}}
     */
    private function welcome(User $user): array
    {
        // Модератор: новые цепочки «Из писем» (с галкой почты) и вход в CRM — кнопка в CRM, не на сайт.
        if ($user->isModerator()) {
            return [$user->canCrmMail() ? 'Сюда придут заявки с почты, которые надо завести' : 'Заявки с почты придут, когда откроют почту в CRM',
                ['text' => 'Открыть CRM', 'url' => Surface::Crm->url(Surface::Crm->home())]];
        }
        // Управляющий парковкой (без сайта): заявки, продажи, сроки и оплаты — кнопка на парковку.
        if (! $user->usesSite()) {
            return ['Сюда придут заявки и письма, продажи, сроки и оплаты парковки', ['text' => 'Открыть парковку', 'url' => Surface::Park->url('/requests')]];
        }
        // Покупатель: машины, что откроет менеджер, и его сообщения — кнопка в ленту.
        if ($user->isBuyer()) {
            return ['Сюда придут автомобили, которые откроет '.($user->manager?->shortName() ?? 'менеджер').', и сообщения из чата', ['text' => 'Открыть предложения', 'url' => Surface::Site->url('/offers')]];
        }
        if (! $user->hasDeals()) {
            return ['Сюда придут оплаты, выплаты и просроченные счета с кнопкой решения', $this->open()];
        }
        $deals = Deal::where('buyer_id', $user->id)->active()->with('openRequirement')->get();
        if ($deals->isEmpty()) {
            return ['Напишем, когда подтверждение выберут', $this->open()];
        }
        $waiting = $deals->filter(fn (Deal $d) => $d->openRequirement !== null);
        $line = 'В работе '.$deals->count().' '.Plural::of($deals->count(), ['сделка', 'сделки', 'сделок'])
            .match ($waiting->count()) {
                0 => '', 1 => ', в одной ждут ответа', default => ', в '.$waiting->count().' ждут ответа'
            };

        return $waiting->isEmpty()
            ? [$line, ['text' => 'Открыть сделки', 'url' => Surface::Site->url('/deals')]]
            : [$line, ['text' => 'Открыть сделку', 'url' => Surface::Site->url('/deals/'.$waiting->first()->id)]];
    }

    /** Браузер просит войти: спрашиваем в чате, привязанном к аккаунту. */
    private function askLogin(int $chatId, string $token): void
    {
        $attempt = StartLink::attempt($token);
        $user = User::where('telegram_chat_id', $chatId)->first();
        if (! $user) {
            $this->reply($chatId, 'Этот Telegram не привязан к xcar.ru: нужно войти по паролю и привязать его в профиле', [[['text' => 'Войти по паролю', 'url' => Surface::Site->url('/login')]]]);

            return;
        }
        if (! $attempt || $attempt['state'] !== 'wait') {
            $this->reply($chatId, 'Ссылка устарела, нужно ещё раз нажать «Войти через Telegram»', null);

            return;
        }
        $n = StartLink::number($token);
        $this->reply($chatId, '<b>Вход на xcar.ru</b>'."\n".e($attempt['device'])."\n".e($user->name), [[
            ['text' => 'Войти', 'callback_data' => "login:{$n}:ok"],
            ['text' => 'Это не я', 'callback_data' => "login:{$n}:no"],
        ]]);
    }

    private function open(): array
    {
        return ['text' => 'Открыть xcar', 'url' => Surface::Site->url('/')];
    }

    private function profile(): array
    {
        return ['text' => 'Профиль на xcar.ru', 'url' => Surface::Site->url('/account')];
    }

    /**
     * Ответ человека на сообщение бота (19.11.2026, владелец выбрал «кнопки в уведомлении»): на сообщение чата
     * (`ChatNotice`, предмет `chat-message:N`) — текст, фото или PDF уходят в этот чат на сайте от него, как будто написал
     * там (те же права `Chat::canPost` и дверь `PostMessage`), в ответ — 👍 на его сообщении. Цены в боте не вводят (19.11.2026,
     * владелец: «пусть на xcar переходят и там вводят»). Ответ не на наше — не наше дело, дальше по обычному пути.
     */
    private function replied(int $chatId, array $message): bool
    {
        $to = (int) data_get($message, 'reply_to_message.message_id', 0);
        if (! $to) {
            return false;
        }
        $subject = (string) ChatMessage::where('chat_id', $chatId)->where('message_id', $to)->where('direction', ChatMessage::OUT)->value('subject');
        if (preg_match('/^chat-message:(\d+)$/', $subject, $m) === 1) {
            $this->replyToChat($chatId, (int) $m[1], $message);

            return true;
        }
        // Ответ на «Напишите текст, который отправить менеджеру» — новый текст показа (`disclose`, 11.12.2026).
        if (preg_match('/^disclose-text:(\d+)$/', $subject, $m) === 1) {
            $this->discloseText($chatId, (int) $m[1], $message);

            return true;
        }

        return false;
    }

    private function replyToChat(int $chatId, int $messageId, array $message): void
    {
        $user = User::where('telegram_chat_id', $chatId)->first();
        $chat = Message::with('chat')->find($messageId)?->chat;
        if (! $user || ! $chat || ! $chat->canPost($user)) {
            $this->reply($chatId, 'В этот чат ответить нельзя', null);

            return;
        }
        $text = $message['text'] ?? $message['caption'] ?? null;
        $file = match (true) {
            isset($message['photo']) => ['mime_type' => 'image/jpeg', 'file_name' => 'Фото.jpg'] + end($message['photo']),
            isset($message['document']) => $message['document'],
            default => null,
        };
        if ($text === null && $file === null) {
            $this->reply($chatId, 'В чат уходят текст и файлы', null);

            return;
        }
        $files = [];
        if ($file) {
            $got = $this->bot->file((string) $file['file_id'], (string) $file['file_unique_id']);
            if (! $got) {
                $this->reply($chatId, 'Файл не скачался', null);

                return;
            }
            $files[] = new UploadedFile(Storage::disk('private')->path($got[1]),
                (string) ($file['file_name'] ?? basename($got[1])), $file['mime_type'] ?? null, null, true);
        }
        try {
            app(PostMessage::class)($chat, $user, $text, $files);
        } catch (ValidationException $e) {
            $this->reply($chatId, e(collect($e->errors())->flatten()->first() ?? 'Не отправилось'), null);

            return;
        }
        $this->bot->react($chatId, (int) $message['message_id']);
    }

    private function reply(int $chatId, string $text, ?array $keyboard): void
    {
        try {
            $this->bot->send($chatId, $text, $keyboard);
        } catch (Throwable $e) {
            Log::warning('Telegram: не ответил на сообщение', ['chat' => $chatId, 'error' => $e->getMessage()]);
        }
    }
}
