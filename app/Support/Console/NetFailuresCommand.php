<?php

namespace App\Support\Console;

use App\Users\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Обрывы связи с телефонов (07.12.2026, Сергей на МегаФоне: «Нет связи», а запрос до сервера не дошёл): по журналу `net-*.log`
 * (`net.js` копит обрыв и шлёт его следующим удачным запросом, `ClientFailureController` `kind=net`) — кто, где, сколько раз,
 * с воркером или без, после возврата из фона, помог ли тихий повтор (вторая попытка той же страницы не записана — помог).
 */
final class NetFailuresCommand extends Command
{
    protected $signature = 'net:failures {--days=1 : сколько дней назад от сегодня} {--rows : все обрывы строками}';

    protected $description = 'Обрывы связи с телефонов по журналу net';

    public function handle(): int
    {
        $rows = [];
        foreach (range(0, max(1, (int) $this->option('days')) - 1) as $i) {
            $file = storage_path('logs/net-'.now()->subDays($i)->format('Y-m-d').'.log');
            foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
                if (preg_match('/\bfail (\{.*\})/', $line, $m) && is_array($row = json_decode($m[1], true))) {
                    $rows[] = $row;
                }
            }
        }
        if (! $rows) {
            $this->info('Обрывов нет');

            return self::SUCCESS;
        }
        $names = User::whereIn('id', array_filter(array_column($rows, 'user')))->pluck('name', 'id');
        $by = collect($rows)->groupBy(fn ($r) => ($names[$r['user'] ?? 0] ?? 'гость').' | '.strtok((string) ($r['host'] ?? ''), '.').' | '
            .implode('.', array_slice(explode('.', (string) ($r['ip'] ?? '')), 0, 2)).'.*');
        $this->table(['кто | хост | сеть', 'обрывов', 'повтор не помог', 'с воркером', 'после фона', 'приложение', 'ждали, с p50'],
            $by->map(fn ($g, $k) => [$k, $g->where('attempt', 1)->count(), $g->where('attempt', 2)->count(), $g->where('sw', true)->count(),
                $g->filter(fn ($r) => ($r['hidden'] ?? 0) > 0)->count(), $g->where('app', true)->count(),
                round(($g->pluck('waited')->filter()->sort()->values()[intdiv($g->count(), 2)] ?? 0) / 1000, 1)])->sortByDesc(1)->values()->all());
        if ($this->option('rows')) {
            $this->table(['когда', 'кто', 'адрес', 'попытка', 'ждали, с', 'фон, с', 'ошибка', 'воркер', 'ip'], collect($rows)->map(fn ($r) => [
                isset($r['at']) ? Carbon::createFromTimestampMs($r['at'])->setTimezone('Europe/Moscow')->format('d.m H:i:s') : '',
                $names[$r['user'] ?? 0] ?? 'гость', mb_substr((string) $r['url'], 0, 50), $r['attempt'] ?? '', round(($r['waited'] ?? 0) / 1000, 1),
                round(($r['hidden'] ?? 0) / 1000), $r['error'] ?? '', ! empty($r['sw']) ? 'да' : 'нет', $r['ip'] ?? '',
            ])->all());
        }

        return self::SUCCESS;
    }
}
