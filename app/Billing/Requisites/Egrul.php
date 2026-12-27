<?php

namespace App\Billing\Requisites;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Сверка с ЕГРЮЛ/ЕГРИП по ИНН (30.11.2026, распознавание карточки организации): поиск на egrul.nalog.ru — бесплатно, без ключа,
 * с прода отвечает. Два шага: запрос → токен → строка результата (`c` — короткое название, `n` — полное, `o` — ОГРН(ИП), `p` —
 * КПП, `g` — «ДОЛЖНОСТЬ: ФИО», `k` — `ul` | `fl`). Ответ — на сутки в кэш; не ответил — null, распознанное живёт без реестра.
 */
final class Egrul
{
    private const URL = 'https://egrul.nalog.ru';

    /** `$seconds` — сколько ждать реестр всего: в запросе человека меньше, чем в очереди. @return array{name: string, full: string, ogrn: ?string, kpp: ?string, director: ?string, ip: bool}|null */
    public static function find(string $inn, int $seconds = 50): ?array
    {
        if (! Checksum::inn($inn) || app()->runningUnitTests()) {
            return null;
        }
        $hit = Cache::get($key = 'egrul:'.$inn);
        if ($hit !== null) {
            return $hit ?: null;
        }
        $row = self::row($inn, $seconds);
        if ($row === false) {
            return null;
        }
        $found = $row ? self::shape($row) : [];
        Cache::put($key, $found, now()->addDay());

        return $found ?: null;
    }

    /** Строка ответа, [] — нет такого ИНН, false — реестр не ответил (не кэшируем). @return array<string, mixed>|false */
    private static function row(string $inn, int $seconds): array|false
    {
        $end = microtime(true) + $seconds;
        $wait = fn () => max(1, min(10, (int) ceil($end - microtime(true))));
        try {
            $t = Http::asForm()->timeout($wait())->post(self::URL.'/', ['query' => $inn])->throw()->json('t');
            if (! $t) {
                return false;
            }
            for ($try = 0; $try < 4 && microtime(true) < $end; $try++) {
                usleep(400_000);
                $res = Http::timeout($wait())->get(self::URL.'/search-result/'.$t);
                if ($res->successful() && is_array($rows = $res->json('rows'))) {
                    return collect($rows)->firstWhere('i', $inn) ?? [];
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return false;
    }

    /** @param array<string, mixed> $r */
    private static function shape(array $r): array
    {
        $ip = ($r['k'] ?? '') === 'fl';
        $director = null;
        if (preg_match('/:\s*(.+)$/u', (string) ($r['g'] ?? ''), $m)) {
            $director = self::title(trim($m[1]));
        }
        $full = trim((string) ($r['n'] ?? ''));

        return [
            'name' => $ip ? self::title(preg_replace('/^индивидуальный\s+предприниматель\s+/ui', '', $full)) : CardText::quotes((string) ($r['c'] ?? $full)),
            'full' => $full,
            'ogrn' => isset($r['o']) && Checksum::ogrn((string) $r['o']) ? (string) $r['o'] : null,
            'kpp' => isset($r['p']) && Checksum::kpp((string) $r['p']) ? (string) $r['p'] : null,
            'director' => $director,
            'ip' => $ip,
        ];
    }

    /** «ЛИПАТОВ НИКОЛАЙ АЛЕКСАНДРОВИЧ» → «Липатов Николай Александрович»; уже с заглавной — как есть. */
    private static function title(string $fio): string
    {
        return $fio === mb_strtoupper($fio) ? mb_convert_case(mb_strtolower($fio), MB_CASE_TITLE) : $fio;
    }
}
