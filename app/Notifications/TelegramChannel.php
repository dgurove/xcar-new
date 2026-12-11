<?php

namespace App\Notifications;

use App\Telegram\Actions\UnlinkChat;
use App\Support\Surface;
use App\Telegram\Bot;
use App\Users\User;
use App\Users\Wording;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Уведомление в привязанный Telegram: заголовок, строка текста и кнопка-ссылка. Ночью в тихие часы — без звука.
 * Ошибка не выходит наружу: лента и пуш уже доставлены, а упавшая задача подняла бы тревогу check.sh.
 * Заблокировал бота — привязка снимается.
 */
final class TelegramChannel
{
    public function __construct(private Bot $bot) {}

    /**
     * Кнопка на сайт — входом через Telegram (`login_url` → `/telegram/go`, `TelegramEntry`): браузер Telegram открывает
     * её сразу вошедшим. CRM, парковка и логистика — простой ссылкой: домен у бота один.
     */
    public static function button(string $text, string $url): array
    {
        $site = Surface::Site->url('/');
        if (! config('xcar.telegram.login') || ! str_starts_with($url, rtrim($site, '/').'/')) {
            return ['text' => $text, 'url' => $url];
        }
        $path = substr($url, strlen(rtrim($site, '/'))) ?: '/';

        return ['text' => $text, 'login_url' => ['url' => Surface::Site->url('/telegram/go?to='.rawurlencode($path)), 'request_write_access' => false]];
    }

    /**
     * Сообщение этому человеку в последнем виде: сотруднику #номер — номером убытка (`Text::forStaff`), машина из заголовка —
     * строкой, без VIN (`Text::tidy`). Им же — образцы текстов (`telegram:sample`).
     *
     * @return array{title: string, lines: list<mixed>, button: string}
     */
    public static function shape(array $message, Notice $notice, User $user): array
    {
        $staff = \App\Telegram\Text::staff($user);
        $lines = array_values(array_filter($message['lines'] ?? [], fn ($l) => $l !== null && $l !== ''));
        $staff && $lines = \App\Telegram\Text::forStaff($lines);

        return \App\Telegram\Text::tidy(['lines' => $lines] + $message, $notice->car(), $staff, $notice->ownWords());
    }

    public function send(User $user, Notice $notice): Sent
    {
        $message = $notice->telegramFor($user);
        if (! $user->telegram_chat_id || ! $message || ! $this->bot->configured()) {
            return Sent::skipped('Telegram не привязан');
        }
        $message = self::shape($message, $notice, $user);
        $lines = $message['lines'];
        // Шаг сделки супер-покупателю — без слова «менеджер» (`Users\Wording`); готовый HTML строки — как есть.
        $say = fn ($l) => $l instanceof \Illuminate\Support\HtmlString || ! $notice->speaksRoute() ? $l : Wording::for($user, (string) $l);
        $text = implode("\n", ['<b>'.e($say($message['title'])).'</b>', ...array_map(fn ($l) => e($say($l)), $lines)]);
        try {
            // Свои кнопки ответа (`keyboard`, контрпредложение: «Согласен» / «Отказаться») — над кнопкой на сайт.
            $keyboard = self::keyboard($notice, $user, $message);
            // Файлы письма поставщика (11.12.2026, владелец: «под файлом кнопка „Показать менеджеру“»): первый — документом с
            // подписью и кнопками, остальные — ответом на него. Подпись Telegram — до 1024 знаков, длиннее — текстом, файлы под ним.
            $docs = method_exists($notice, 'telegramDocuments') ? $notice->telegramDocuments($user) : [];
            $sent = $docs && mb_strlen(strip_tags($text)) <= 1000 ? $this->sendDocument($user, array_shift($docs), $text, null, $keyboard) : null;
            $sent ??= $this->bot->send((int) $user->telegram_chat_id, $text, $keyboard, $user->quietHours());
            foreach ($sent ? $docs : [] as $doc) {
                $this->sendDocument($user, $doc, null, (int) $sent->message_id);
            }
            // О чём сообщение — чтобы удалить его у всех, когда предмет ушёл (завели цепочку «Из писем»).
            if ($sent && ($subject = $notice->telegramSubject())) {
                $sent->update(['subject' => $subject]);
            }
        } catch (Throwable $e) {
            if (Bot::chatGone($e)) {
                app(UnlinkChat::class)->byChat((int) $user->telegram_chat_id);

                return Sent::failed('чат удалён, Telegram отвязан');
            }
            Log::warning('Telegram: уведомление не ушло', ['user' => $user->id, 'title' => $notice->title(), 'error' => $e->getMessage()]);
            // Сеть до отправки, 429, 5xx — повтор заданием через 1, 5, 15 минут (`RetryDelivery`); ответ, потерянный после
            // отправки (таймаут чтения), не повторяем: сообщение могло уйти, второе было бы дублем.
            if ($notice->id && self::transient($e)) {
                throw RetryDelivery::after($notice, $user->id, 'telegram', mb_substr($e->getMessage(), 0, 120));
            }

            return Sent::failed($e->getMessage());
        }

        // Файлы сообщения чата — вслед за текстом, ответом на него (`ChatNotice::telegramFiles`, 16.11.2026). Не ушёл файл — в лог,
        // текст уже доставлен.
        if ($sent && method_exists($notice, 'telegramFiles')) {
            foreach ($notice->telegramFiles() as $file) {
                $this->sendFile($user, $file, (int) $sent->message_id, $notice->telegramSubject());
            }
        }
        // Удалили, пока шла отправка (25.11.2026): отзыв мог пройти раньше, чем это сообщение легло в журнал, — стереть сразу.
        if ($sent && method_exists($notice, 'retracted') && $notice->retracted() && ($subject = $notice->telegramSubject())) {
            try {
                app(\App\Telegram\Retract::class)->subject($subject, 'сообщение чата');
            } catch (Throwable) {
                // Сбой Telegram — второй проход отзыва (`RetractChatMessage` sweep) сотрёт позже.
            }
        }

        return $sent ? Sent::ok(retries: RetryDelivery::retries()) : Sent::failed('Telegram не ответил');
    }

    /**
     * Кнопки сообщения: свои кнопки ответа уведомления, под ними ссылка на сайт и «Открыть сделку» рядом, если ни одна кнопка
     * не ведёт в неё (`Notice::dealUrlFor`).
     */
    public static function keyboard(Notice $notice, User $user, array $message): array
    {
        $keyboard = $message['keyboard'] ?? [];
        $links = [self::button($message['button'], NoticeLink::tracked($notice->telegramUrl(), $notice, 'telegram'))];
        if (($deal = $notice->dealUrlFor($user)) && ! self::leadsTo([$notice->telegramUrl(), ...self::urls($keyboard)], $deal)) {
            $links[] = self::button('Открыть сделку', NoticeLink::tracked($deal, $notice, 'telegram'));
        }

        return [...$keyboard, $links];
    }

    /**
     * Ведёт ли одна из ссылок туда же, что `$deal`: тот же хост и путь; в CRM страница машины `/offers/N` — та же сделка.
     *
     * @param  list<string>  $urls
     */
    public static function leadsTo(array $urls, string $deal): bool
    {
        $place = fn (string $u) => [parse_url($u, PHP_URL_HOST), rtrim((string) parse_url($u, PHP_URL_PATH), '/')];
        [$host, $path] = $place($deal);
        foreach ($urls as $url) {
            [$h, $p] = $place($url);
            if ($h === $host && ($p === $path || ($host === parse_url(Surface::Crm->url('/'), PHP_URL_HOST) && preg_match('#^/offers/\d+$#', $p)))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> адреса кнопок-ссылок клавиатуры */
    private static function urls(array $keyboard): array
    {
        $urls = [];
        foreach ($keyboard as $row) {
            foreach ((array) $row as $b) {
                ($u = $b['url'] ?? null) && $urls[] = $u;
            }
        }

        return $urls;
    }

    /** Сбой, после которого сообщение точно не ушло: DNS, соединение, 429, ошибка сервера Telegram. */
    public static function transient(Throwable $e): bool
    {
        if ($e instanceof \Illuminate\Http\Client\RequestException) {
            $status = $e->response->status();

            return $status === 429 || $status >= 500;
        }
        if ($e instanceof \Illuminate\Http\Client\ConnectionException) {
            return preg_match('/resolv|Could not resolve|Failed to connect|Connection timed out|Connection refused|путей нет|SSL connect/i', $e->getMessage()) === 1;
        }

        return false;
    }

    /**
     * Файл письма (`Notice::telegramDocuments`: путь, имя, тип) — с подписью и кнопками или ответом на сообщение. Не ушёл — null,
     * в лог: уведомление тогда уходит текстом. Telegram удалил чат — наружу, его ловит `send`.
     *
     * @param  array{path: string, name: string, mime: ?string}  $doc
     */
    private function sendDocument(User $user, array $doc, ?string $caption, ?int $replyTo, ?array $keyboard = null): ?\App\Telegram\ChatMessage
    {
        if (! is_file($doc['path'])) {
            return null;
        }
        try {
            $upload = new \Illuminate\Http\UploadedFile($doc['path'], $doc['name'], $doc['mime'], null, true);

            return $this->bot->sendFile((int) $user->telegram_chat_id, $upload, $caption, $replyTo, $keyboard, $user->quietHours());
        } catch (Throwable $e) {
            if (Bot::chatGone($e)) {
                throw $e;
            }
            Log::warning('Telegram: файл письма не ушёл', ['user' => $user->id, 'file' => $doc['name'], 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function sendFile(User $user, \App\Chats\File $file, int $replyTo, ?string $subject = null): void
    {
        try {
            $disk = \Illuminate\Support\Facades\Storage::disk('private');
            if (! $disk->exists($file->path)) {
                return;
            }
            $upload = new \Illuminate\Http\UploadedFile($disk->path($file->path), $file->name ?: basename($file->path), $file->mime, null, true);
            $sent = $this->bot->sendFile((int) $user->telegram_chat_id, $upload, null, $replyTo ?: null);
            // Тот же предмет, что у текста: удалили сообщение чата — уходят и файлы (`RetractChatMessage`).
            $sent && $subject && $sent->update(['subject' => $subject]);
        } catch (Throwable $e) {
            Log::warning('Telegram: файл чата не ушёл', ['user' => $user->id, 'file' => $file->id, 'error' => $e->getMessage()]);
        }
    }
}
