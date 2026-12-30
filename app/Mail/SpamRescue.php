<?php

namespace App\Mail;

use App\Vendors\Vendor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Письма из «Спама» — во «Входящие» (18.12.2026: пять писем Т-Страхования от 16.12, среди них новый лот по Haval
 * 2610212516 «ответить до 17.12», mail.ru положил в «Спам», а его мы не забираем — нашлись через двое суток, когда их перенесли
 * руками, и машина с подтверждением так и не загорелась вовремя). Каждый ход синхронизации ящика: новое в «Спаме» после прошлого
 * хода, отправитель — поставщик стороны ящика (`Vendor::forSender`) → письмо переносится во «Входящие» (mail.ru заодно учится, что
 * это не спам), его забирает обычный ход тут же. С 30.12.2026 — все письма, а не только знакомых (владелец: «даже если система не знает
 * эту страховую»): незнакомая страховая лежала бы в «Спаме» молча. Больше `HOUR` за час — волна: поставщики, а об остальных владельцу.
 * Первый ход — только последние две недели.
 */
final class SpamRescue
{
    public const FIRST_DAYS = 14;

    /** Столько писем за час переносим не глядя; больше — волна спама. */
    public const HOUR = 10;

    /**
     * Перенести письма; снимок «Входящих» после переноса — свежий, чтобы этот же ход их забрал.
     *
     * @param  array<string, array>  $snapshots  путь → STATUS (`Sync::folders`)
     */
    public function __invoke(Account $account, array &$snapshots, Imap $imap): int
    {
        $spam = $account->folders()->where('kind', FolderKind::Spam->value)->first();
        $inbox = $account->folders()->where('kind', FolderKind::Inbox->value)->first();
        $snapshot = $spam ? ($snapshots[$spam->path] ?? null) : null;
        if (! $spam || ! $inbox || ! $snapshot
            || ! $spam->looksChanged($snapshot['uid_validity'], $snapshot['uid_next'], $snapshot['messages'], $snapshot['unseen'])) {
            return 0;
        }
        $last = $spam->uid_validity !== null && $snapshot['uid_validity'] !== $spam->uid_validity ? 0 : (int) $spam->last_uid;
        $uids = $imap->uids($spam->path, $last + 1, $spam->synced_at ? null : now()->subDays(self::FIRST_DAYS));
        $headers = [];
        foreach ($uids as $uid) {
            $headers[$uid] = $imap->header($spam->path, $uid);
        }
        $moved = array_keys($headers);
        $hour = 'mail:spam-hour:'.$account->id;
        if (count($headers) + (int) Cache::get($hour) > self::HOUR) {
            // Пачка — волна спама: сами только поставщики, об остальных — строкой владельцу, пока не посмотрит.
            $moved = self::suppliers($headers, $account->scope);
            if ($left = count($headers) - count($moved)) {
                Cache::forever(self::waveKey($account->id), ['count' => $left + (self::wave($account->id)['count'] ?? 0), 'at' => self::wave($account->id)['at'] ?? now()->getTimestamp()]);
            }
        }
        if ($moved) {
            Cache::add($hour, 0, 3600);
            Cache::increment($hour, count($moved));
        }
        foreach ($moved as $uid) {
            $imap->move($spam->path, $uid, $inbox->path);
            Log::warning('Почта: письмо из «Спама» во «Входящие»', [
                'account' => $account->email, 'from' => self::sender($headers[$uid]), 'subject' => self::subject($headers[$uid]),
            ]);
        }
        $fresh = $moved ? ($imap->status($spam->path) ?? $snapshot) : $snapshot;
        $spam->forceFill([
            'last_uid' => max($last, ...($uids ?: [0])),
            'uid_validity' => $fresh['uid_validity'],
            'uid_next' => $fresh['uid_next'],
            'messages_count' => $fresh['messages'] ?? $spam->messages_count,
            'unseen_count' => $fresh['unseen'] ?? $spam->unseen_count,
            'synced_at' => now(),
        ])->save();
        if ($moved && ($status = $imap->status($inbox->path))) {
            $snapshots[$inbox->path] = $status;
        }

        return count($moved);
    }

    /** Письма, что остались в «Спаме» пачкой: сколько и с какого времени; посмотрели — `seen`. @return ?array{count: int, at: int} */
    public static function wave(int $accountId): ?array
    {
        return Cache::get(self::waveKey($accountId));
    }

    public static function seen(int $accountId): void
    {
        Cache::forget(self::waveKey($accountId));
    }

    private static function waveKey(int $accountId): string
    {
        return 'mail:spam-wave:'.$accountId;
    }

    /**
     * Какие письма — от поставщиков стороны ящика.
     *
     * @param  array<int, string>  $headers  UID → сырой блок заголовков
     * @return list<int>
     */
    public static function suppliers(array $headers, Scope $scope): array
    {
        $out = [];
        foreach ($headers as $uid => $header) {
            $from = self::sender($header);
            if ($from && Vendor::forSender($from, $scope)) {
                $out[] = (int) $uid;
            }
        }

        return $out;
    }

    /** Адрес из «From:» (с переносами строк заголовка), строчными; нет — null. */
    public static function sender(string $header): ?string
    {
        if (! preg_match('/^From:(.*(?:\r?\n[ \t].*)*)/mi', $header, $m)) {
            return null;
        }

        return preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $m[1], $e) ? mb_strtolower($e[0]) : null;
    }

    private static function subject(string $header): string
    {
        if (! preg_match('/^Subject:(.*(?:\r?\n[ \t].*)*)/mi', $header, $m)) {
            return '';
        }

        return mb_substr(trim((string) iconv_mime_decode(preg_replace('/\r?\n[ \t]/', ' ', $m[1]), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8')), 0, 120);
    }
}
