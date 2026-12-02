<?php

namespace App\Billing\Acquiring;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Банки СБП для шторки «Оплата по СБП» на телефоне (02.12.2026, владелец: «как сделали бы нормальные люди» — как Ozon, WB,
 * ЮKassa): справочник НСПК `c2bmembers.json` — название, схема приложения (`bank100000000111`), логотип. Нажатие по банку
 * открывает его приложение ссылкой попытки со схемой банка вместо `https` (`link`). Сайт НСПК — на корне Минцифры
 * (`resources/certs`). Список — в кэше на сутки, при сбое — прежний; логотипы — к себе (`storage/app/sbp-banks`), отдаёт их
 * `/pay/banks/{schema}.png`: страница оплаты не тянет картинки чужого сайта.
 */
final class SbpBanks
{
    private const URL = 'https://qr.nspk.ru/proxyapp/c2bmembers.json';

    /** Первыми — самые частые, своим коротким названием (в справочнике «АЛЬФА-БАНК», «Банк ВТБ»). */
    private const TOP = [
        'bank100000000111' => 'Сбербанк',
        'bank100000000004' => 'Т-Банк',
        'bank100000000008' => 'Альфа-Банк',
        'bank110000000005' => 'ВТБ',
        'bank100000000273' => 'Озон Банк',
        'bank100000000001' => 'Газпромбанк',
        'bank100000000150' => 'Яндекс Банк',
        'bank100000000007' => 'Райффайзен Банк',
        'bank100000000013' => 'Совкомбанк',
    ];

    /** @return list<array{schema: string, name: string}> частые первыми, остальные по алфавиту */
    public static function all(): array
    {
        $list = Cache::get('sbp:banks');
        if ($list === null || Cache::get('sbp:banks:fresh') === null) {
            $fresh = self::fetch();
            if ($fresh) {
                Cache::forever('sbp:banks', $list = $fresh);
                Cache::put('sbp:banks:fresh', 1, now()->addDay());
            } else {
                // НСПК не ответил — прежний список, следующая попытка через час.
                Cache::put('sbp:banks:fresh', 1, now()->addHour());
            }
        }
        $list ??= array_map(fn ($s, $n) => ['schema' => $s, 'name' => $n], array_keys(self::TOP), self::TOP);

        return $list;
    }

    /** Ссылка попытки (qr.nspk.ru) — в приложение банка: `bank…://qr.nspk.ru/…`. */
    public static function link(string $url, string $schema): ?string
    {
        if (! preg_match('/^bank\d{12}$/', $schema) || ! preg_match('#^https://(qr\.nspk\.ru/.+)$#', $url, $m)) {
            return null;
        }

        return $schema.'://'.$m[1];
    }

    /** Логотип банка: файл у нас, нет — с НСПК один раз. */
    public static function logo(string $schema): ?string
    {
        if (! preg_match('/^bank\d{12}$/', $schema)) {
            return null;
        }
        $path = 'sbp-banks/'.$schema.'.png';
        $disk = Storage::disk('local');
        // У НСПК логотипа нет (ВТБ) — помним сутки, чтобы не спрашивать на каждой странице; на странице — буква.
        if ($disk->exists($path.'.none') && $disk->lastModified($path.'.none') > now()->subDay()->getTimestamp()) {
            return null;
        }
        if (! $disk->exists($path)) {
            try {
                $r = Http::withOptions(['verify' => resource_path('certs/russian-trusted-ca.pem')])->timeout(10)
                    ->get('https://qr.nspk.ru/proxyapp/logo/'.$schema.'.png');
                if (! $r->ok() || ! str_starts_with((string) $r->header('Content-Type'), 'image/')) {
                    $disk->put($path.'.none', '');

                    return null;
                }
                $disk->put($path, $r->body());
            } catch (Throwable $e) {
                Log::warning('sbp: логотип '.$schema.' — '.$e->getMessage());

                return null;
            }
        }

        return $disk->path($path);
    }

    /** @return list<array{schema: string, name: string}>|null */
    private static function fetch(): ?array
    {
        try {
            $r = Http::withOptions(['verify' => resource_path('certs/russian-trusted-ca.pem')])->timeout(10)->get(self::URL);
            $rows = $r->ok() ? (array) $r->json('dictionary') : [];
        } catch (Throwable $e) {
            Log::warning('sbp: справочник банков — '.$e->getMessage());

            return null;
        }
        $banks = [];
        foreach ($rows as $row) {
            $schema = (string) ($row['schema'] ?? '');
            $name = trim((string) ($row['bankName'] ?? ''));
            if (preg_match('/^bank\d{12}$/', $schema) && $name !== '') {
                $banks[$schema] = ['schema' => $schema, 'name' => self::TOP[$schema] ?? $name];
            }
        }
        if (! $banks) {
            return null;
        }
        $top = array_values(array_filter(array_map(fn ($s) => $banks[$s] ?? null, array_keys(self::TOP))));
        $rest = array_values(array_diff_key($banks, self::TOP));
        usort($rest, fn ($a, $b) => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])));

        return [...$top, ...$rest];
    }
}
