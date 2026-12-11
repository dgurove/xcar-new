<?php

namespace App\Telegram;

use App\Support\Routes;
use App\Users\Role;
use App\Users\User;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Бот xcar: владельцу и админам — сообщения с кнопками решения, менеджерам — уведомления по сделкам,
 * привязка чата и вход (`/start`, StartLink). Сообщения с кнопками и ответы на нажатия. Без SDK — четыре
 * метода Bot API через Http. С прода к Telegram — несколькими путями с переключением (`routes`, `Support\Routes`,
 * 03.11.2026): туннель Цюриха, туннель прода, напрямую — Россия блокирует Telegram не всегда, но часто. `send` бросает исключение (его зовёт джоба,
 * повтор — дело очереди), ответы на нажатия ошибку гасят: их зовёт опрос.
 * Всё, что уходит через `call`, попадает в журнал переписки (Journal) — мимо него не пишем.
 */
class Bot
{
    /** Журнал переписки — у основного бота; у второго (`Offers\OffersBot`) его нет: `telegram_chats` — один бот. */
    public function __construct(protected ?Journal $journal) {}

    /** Ключ настроек в `xcar.telegram` и приставка кэша: у бота предложений свои (`offers`, `offers-bot`). */
    protected function config(string $key): mixed
    {
        return config('xcar.telegram.'.$key);
    }

    protected function cacheKey(string $key): string
    {
        return 'telegram:'.$key;
    }

    public function configured(): bool
    {
        return $this->token() !== '';
    }

    public function ownerChatId(): ?int
    {
        $id = trim((string) $this->config('owner_chat_id'));

        return $id === '' ? null : (int) $id;
    }

    /**
     * Куда слать сообщения владельца и чьи нажатия под ними принимать: чат из настроек и чаты привязанных админов.
     *
     * @return list<int>
     */
    /**
     * Чат владельца из настроек и привязанные админы. `park` — сообщения парковки: только администраторам парковки
     * (владелец 09.10.2026: «Кате вообще по парковке ничего не надо в телегу слать» — у неё нет этой роли).
     */
    public function ownerChats(bool $park = false): array
    {
        $admins = User::withRole($park ? Role::ParkAdmin : Role::Admin)->whereNotNull('telegram_chat_id')->pluck('telegram_chat_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_filter([$this->ownerChatId(), ...$admins])));
    }

    /** Имя бота для ссылок t.me: из настроек, иначе у самого Telegram (getMe) — один раз, дальше из кэша. */
    public function username(): ?string
    {
        $name = trim((string) $this->config('username'), " @\t");
        if ($name !== '' || ! $this->configured()) {
            return $name ?: null;
        }
        if ($name = Cache::get($this->cacheKey('username'))) {
            return $name;
        }
        // Неудачу помним десять минут: страница не должна ждать Telegram на каждом открытии.
        if (Cache::has($this->cacheKey('username:failed'))) {
            return null;
        }
        try {
            $name = (string) $this->guard(fn () => $this->client(5)->get('getMe')->throw()->json('result.username'));
        } catch (Throwable $e) {
            Log::warning('Telegram: getMe не ответил', ['error' => $e->getMessage()]);
        }
        if (! $name) {
            Cache::put($this->cacheKey('username:failed'), true, 600);

            return null;
        }
        Cache::forever($this->cacheKey('username'), $name);

        return $name;
    }

    /** Ссылка на бота с параметром /start. */
    public function startUrl(string $payload): ?string
    {
        $name = $this->username();

        return $name ? 'https://t.me/'.$name.'?start='.$payload : null;
    }

    /**
     * `silent` — без звука (тихие часы), `replyTo` — ответ на сообщение (id в Telegram). Возвращает строку журнала.
     *
     * @param  array<int, array<int, array{text: string, callback_data?: string, url?: string}>>|null  $keyboard
     */
    public function send(int $chatId, string $text, ?array $keyboard = null, bool $silent = false, ?int $replyTo = null): ?ChatMessage
    {
        $payload = $this->payload($chatId, $text, $keyboard) + ($silent ? ['disable_notification' => 'true'] : []) + $this->replyTo($replyTo);

        return $this->logged($chatId, $this->call('sendMessage', $payload));
    }

    /**
     * Как send, но нужен номер сообщения в Telegram (поправить или удалить его потом), а не строка журнала. `$shown` —
     * текст для журнала вместо настоящего: код входа в «Бот Telegram» CRM лежать не должен.
     */
    public function sendForId(int $chatId, string $text, ?array $keyboard = null, ?string $shown = null): int
    {
        $payload = $this->payload($chatId, $text, $keyboard);

        return (int) $this->call('sendMessage', $payload, [], $shown === null ? null : ['text' => $shown] + $payload)->throw()->json('result.message_id');
    }

    /** Реакция на сообщение человека («👍» — ответ ушёл в чат на сайте); не вышло — не беда. */
    public function react(int $chatId, int $messageId, string $emoji = '👍'): void
    {
        try {
            $this->call('setMessageReaction', ['chat_id' => $chatId, 'message_id' => $messageId, 'reaction' => json_encode([['type' => 'emoji', 'emoji' => $emoji]], JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable) {
        }
    }

    /** Файл из CRM: картинка — фото, остальное — документом. */
    /** Файл; `$keyboard` — кнопки под ним (письмо поставщика: «Показать менеджеру» под счётом, 11.12.2026). */
    public function sendFile(int $chatId, UploadedFile $file, ?string $caption = null, ?int $replyTo = null, ?array $keyboard = null, bool $silent = false): ?ChatMessage
    {
        $photo = str_starts_with((string) $file->getMimeType(), 'image/') && in_array(strtolower($file->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'webp'], true);
        [$method, $field] = $photo ? ['sendPhoto', 'photo'] : ['sendDocument', 'document'];
        $payload = ['chat_id' => $chatId] + ($caption ? ['caption' => $caption, 'parse_mode' => 'HTML'] : []) + $this->replyTo($replyTo)
            + ($keyboard !== null ? ['reply_markup' => json_encode(['inline_keyboard' => $keyboard], JSON_UNESCAPED_UNICODE)] : [])
            + ($silent ? ['disable_notification' => 'true'] : []);

        return $this->logged($chatId, $this->call($method, $payload, [$field => $file]));
    }

    /**
     * Вопрос, на который отвечают текстом: Telegram сам ставит ответ на это сообщение (`force_reply`), а `UpdateHandler::replied`
     * узнаёт его по предмету в журнале («Изменить текст» показа менеджеру, 11.12.2026).
     */
    public function ask(int $chatId, string $text, string $placeholder, ?int $replyTo = null): ?ChatMessage
    {
        $payload = ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['force_reply' => true, 'input_field_placeholder' => mb_substr($placeholder, 0, 64)], JSON_UNESCAPED_UNICODE)] + $this->replyTo($replyTo);

        return $this->logged($chatId, $this->call('sendMessage', $payload));
    }

    /** Только кнопки своего сообщения (у файла подпись не правится `edit`); null — кнопок больше нет. */
    public function editKeyboard(int $chatId, int $messageId, ?array $keyboard): void
    {
        try {
            $this->call('editMessageReplyMarkup', ['chat_id' => $chatId, 'message_id' => $messageId,
                'reply_markup' => json_encode(['inline_keyboard' => $keyboard ?? []], JSON_UNESCAPED_UNICODE)])->throw();
        } catch (Throwable $e) {
            str_contains($e->getMessage(), 'message is not modified') || Log::warning('Telegram: кнопки не переписались', ['chat' => $chatId, 'message' => $messageId, 'error' => $e->getMessage()]);
        }
    }

    public function delete(int $chatId, int $messageId): void
    {
        $this->call('deleteMessage', ['chat_id' => $chatId, 'message_id' => $messageId])->throw();
    }

    /** «Печатает…» в чате человека — пока сотрудник набирает ответ в CRM. */
    public function typing(int $chatId): void
    {
        try {
            $this->call('sendChatAction', ['chat_id' => $chatId, 'action' => 'typing']);
        } catch (Throwable) {
        }
    }

    /**
     * Файл из переписки: у Telegram по file_id, один раз — дальше с приватного диска.
     *
     * @return array{0: string, 1: string}|null содержимое и имя на диске
     */
    public function file(string $fileId, string $uniqueId): ?array
    {
        $disk = Storage::disk('private');
        // По имени, а не перебором папки: в ней все файлы переписки за всё время, и листать её на каждое фото — лишнее.
        $base = $disk->path('telegram/'.basename($uniqueId));
        $found = array_values(array_filter([...(glob($base.'.*') ?: []), $base], 'is_file'));
        if ($found) {
            $cached = 'telegram/'.basename($found[0]);

            return [$disk->get($cached), $cached];
        }
        try {
            $path = (string) $this->guard(fn () => $this->client(10)->get('getFile', ['file_id' => $fileId])->throw()->json('result.file_path'));
            $contents = $this->guard(fn () => $this->http()->timeout(60)->get('https://api.telegram.org/file/bot'.$this->token().'/'.$path)->throw()->body());
        } catch (Throwable $e) {
            Log::warning('Telegram: файл не скачался', ['file' => $fileId, 'error' => $e->getMessage()]);

            return null;
        }
        $local = 'telegram/'.$uniqueId.(pathinfo($path, PATHINFO_EXTENSION) ? '.'.pathinfo($path, PATHINFO_EXTENSION) : '');
        $disk->put($local, $contents);

        return [$contents, $local];
    }

    /**
     * Фото профиля человека (11.10.2026 — в аватар xcar, если своего нет): самый крупный размер первого фото. Нет фото
     * или человек его скрыл — null.
     *
     * @return array{0: string, 1: string}|null содержимое и имя на диске
     */
    public function profilePhoto(int $userId): ?array
    {
        try {
            $sizes = $this->guard(fn () => $this->client(10)->get('getUserProfilePhotos', ['user_id' => $userId, 'limit' => 1])->throw()->json('result.photos.0'));
        } catch (Throwable $e) {
            Log::info('Telegram: фото профиля не взялось', ['user' => $userId, 'error' => $this->scrub($e->getMessage())]);

            return null;
        }
        $big = collect($sizes ?: [])->sortByDesc(fn ($s) => ($s['width'] ?? 0) * ($s['height'] ?? 0))->first();

        return $big ? $this->file($big['file_id'], $big['file_unique_id']) : null;
    }

    /** Человек закрыл нам чат: заблокировал бота или удалил переписку — слать туда больше нечего. */
    public static function chatGone(Throwable $e): bool
    {
        $status = $e instanceof RequestException ? $e->response->status() : 0;

        return $status === 403 || ($status === 400 && str_contains($e->getMessage(), 'chat not found'));
    }

    /** Переписать своё сообщение; false — Telegram не дал (ошибка в логе). */
    public function edit(int $chatId, int $messageId, string $text, ?array $keyboard = null): bool
    {
        try {
            $this->call('editMessageText', $this->payload($chatId, $text, $keyboard) + ['message_id' => $messageId])->throw();
        } catch (Throwable $e) {
            // Второе нажатие той же кнопки в ту же минуту — текст тот же, это не сбой.
            if (str_contains($e->getMessage(), 'message is not modified')) {
                return true;
            }
            Log::warning('Telegram: сообщение не переписалось', ['chat' => $chatId, 'message' => $messageId, 'error' => $e->getMessage()]);

            return false;
        }

        return true;
    }

    /** Описание и короткое описание бота (telegram:profile). */
    public function setProfile(string $description, string $short): void
    {
        $this->call('setMyDescription', ['description' => $description])->throw();
        $this->call('setMyShortDescription', ['short_description' => $short])->throw();
    }

    /** Меню команд у поля ввода — одно на оба бота: главное меню и выход из аккаунта (21.10.2026). */
    public function setCommands(): void
    {
        $this->call('setMyCommands', ['commands' => json_encode([
            ['command' => 'start', 'description' => 'Главное меню'],
            ['command' => 'logout', 'description' => 'Выйти из аккаунта'],
        ], JSON_UNESCAPED_UNICODE)])->throw();
    }

    /** Всплывашка на нажатие; Telegram принимает не больше 200 знаков. */
    public function answer(string $queryId, string $text): void
    {
        try {
            $this->call('answerCallbackQuery', ['callback_query_id' => $queryId, 'text' => mb_strimwidth($text, 0, 200, '…')])->throw();
        } catch (Throwable $e) {
            Log::warning('Telegram: не ответил на нажатие', ['query' => $queryId, 'error' => $e->getMessage()]);
        }
    }

    /** Длинный опрос: Telegram держит запрос до `$timeout` секунд. @return list<array<string, mixed>> */
    public function updates(int $offset, int $timeout): array
    {
        return $this->guard(fn () => $this->client($timeout + 10)->get('getUpdates', ['offset' => $offset, 'timeout' => $timeout, 'allowed_updates' => json_encode(['message', 'edited_message', 'callback_query', 'my_chat_member'])])->throw()->json('result', []));
    }

    /** Перед опросом: при живом вебхуке getUpdates отвечает 409. */
    public function dropWebhook(): void
    {
        $this->call('deleteWebhook', [])->throw();
    }

    protected function payload(int $chatId, string $text, ?array $keyboard): array
    {
        $payload = ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML', 'link_preview_options' => json_encode(['is_disabled' => true])];
        if ($keyboard !== null) {
            $payload['reply_markup'] = json_encode(['inline_keyboard' => $keyboard], JSON_UNESCAPED_UNICODE);
        }

        return $payload;
    }

    /** Строка журнала для только что отправленного — её пишет call(). */
    private function logged(int $chatId, Response $response): ?ChatMessage
    {
        $id = (int) $response->throw()->json('result.message_id');

        return $id ? ChatMessage::where('chat_id', $chatId)->where('message_id', $id)->first() : null;
    }

    private function replyTo(?int $messageId): array
    {
        return $messageId ? ['reply_parameters' => json_encode(['message_id' => $messageId, 'allow_sending_without_reply' => true])] : [];
    }

    /**
     * Путь до Telegram может моргнуть (туннель переподключается за секунды): четыре попытки, после несостоявшегося
     * соединения — сразу (200 мс), иначе через 1,5 с. Ответ 4xx — не сбой сети, его не повторяем; кроме 429 «слишком часто» — тогда ждём, сколько Telegram скажет (`retry_after`, не дольше `maxWait`): в 21:00 приём слота
     * закрывается разом, и «Приём закрыт» владельцу уходят пачкой. Каждый вызов — в журнал переписки (если он есть):
     * принятый — как есть, отказ на отправке — пузырём с причиной.
     *
     * @param  array<string, UploadedFile|array{0: string, 1: string}>  $files  файл или [содержимое, имя]
     */
    protected function call(string $method, array $payload, array $files = [], ?array $journaled = null): Response
    {
        $journaled ??= $payload;
        // Запрос собирается заново на каждом пути (`guard`): путь задаёт обработчик curl. Путей несколько — по две попытки на
        // путь, а не четыре: всего не дольше прежнего.
        $send = function () use ($method, $payload, $files) {
            $request = $this->client($files ? 60 : 20)->retry(count(self::routes()) > 1 ? 2 : 4,
                fn (int $attempt, Throwable $e) => self::tooMany($e) ? min($this->maxWait(), (int) ($e->response->json('parameters.retry_after') ?? 1)) * 1000 : ($e instanceof ConnectionException ? 200 : 1500),
                fn (Throwable $e) => ! ($e instanceof RequestException && $e->response->clientError()) || self::tooMany($e));
            foreach ($files as $field => $file) {
                [$contents, $name] = $file instanceof UploadedFile ? [$file->get(), $file->getClientOriginalName()] : $file;
                $request->attach($field, $contents, $name);
            }

            return ($files ? $request : $request->asForm())->post($method, $payload);
        };
        try {
            $response = $this->guard($send);
        } catch (RequestException $e) {
            if ($e->response->clientError()) {
                $this->journal?->failed($method, $journaled, (string) ($e->response->json('description') ?? $e->getMessage()));
            }
            throw $e;
        }
        if ($response->successful()) {
            $this->journal?->sent($method, $journaled, (array) $response->json('result'));
        }

        return $response;
    }

    /**
     * Запрос по первому живому пути, не соединилось — по следующему (`Support\Routes`). Сбой соединения пишет в текст адрес
     * запроса, а в адресе — токен бота: в лог, в упавшую задачу очереди и в отчёт об ошибке он уйти не должен.
     * Перебрасываем с вычищенным текстом и без исходного исключения внутри.
     */
    protected function guard(callable $request): mixed
    {
        return Routes::over('telegram', self::routes(), function (string $route) use ($request) {
            $this->route = $route;
            try {
                return $request();
            } catch (ConnectionException $e) {
                throw new ConnectionException($this->scrub($e->getMessage()));
            } finally {
                $this->route = null;
            }
        });
    }

    /** Путь текущего запроса (`guard`); вне его — первый живой. */
    private ?string $route = null;

    /** Пути до api.telegram.org (`TELEGRAM_VIA`): «zurich:9443,zurich:9445,direct»; пусто — напрямую. @return list<string> */
    public static function routes(): array
    {
        return Routes::parse(config('xcar.telegram.via'), Routes::DIRECT);
    }

    /** Токен — звёздочками: для логов. */
    public function scrub(string $text): string
    {
        $token = $this->token();

        return $token === '' ? $text : str_replace($token, '***', $text);
    }

    /**
     * Дольше скольких секунд не ждать на 429: основной бот отвечает и на нажатия — 10 с; бот предложений шлёт пачку карточек
     * из своего процесса, и ему важнее дождаться, чем потерять карточку (`Offers\OffersBot`).
     */
    protected function maxWait(): int
    {
        return 10;
    }

    private static function tooMany(Throwable $e): bool
    {
        return $e instanceof RequestException && $e->response->status() === 429;
    }

    protected function client(int $timeout): PendingRequest
    {
        return $this->http()->baseUrl('https://api.telegram.org/bot'.$this->token().'/')->timeout($timeout);
    }

    /**
     * Соединение держим открытым: обработчик curl на путь и процесс — дорожка живёт часами, и новых соединений почти нет;
     * пути не смешиваются. Новое ждём 2 с, а не 10, как по умолчанию: лёгший путь отказывает сразу, а зависшее соединение
     * лучше повторить другим путём (`guard`), чем держать бота «думающим».
     */
    protected function http(): PendingRequest
    {
        $route = $this->route ?? Routes::ordered('telegram', self::routes())[0];

        return Http::setHandler(self::$curl[$route] ??= new CurlHandler)->connectTimeout(2)->withOptions(self::routeOptions($route));
    }

    /** @var array<string, CurlHandler> */
    private static array $curl = [];

    /**
     * Куда на самом деле подключаться за api.telegram.org: туннель (`zurich:9443` — его держит Цюрих, `zurich:9445` — прод;
     * голая TCP-труба до api.telegram.org:443, `zurich/`) или напрямую (`direct`). Имя в запросе и проверка сертификата
     * остаются Telegram — TLS идёт от нас до него, Цюрих видит одни байты.
     */
    protected static function routeOptions(string $route): array
    {
        return $route === Routes::DIRECT ? [] : ['curl' => [CURLOPT_CONNECT_TO => ['api.telegram.org:443:'.$route]]];
    }

    protected function token(): string
    {
        return trim((string) $this->config('token'));
    }
}
