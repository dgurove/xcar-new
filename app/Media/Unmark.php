<?php

namespace App\Media;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Чужой водяной знак площадки (Мигторг) с кадра — скрипт `unmark` (deploy/bin/unmark), реестр знаков —
 * resources/watermarks. Знак снимается обратным смешиванием, без дорисовки: повреждения под ним остаются.
 * Знака нет или скрипт упал — null, кадр идёт как есть: приём фото из-за этого не ломается никогда.
 */
final class Unmark
{
    /**
     * $mark — знак выбрал человек (шторка «Водяной знак»): только он, место и масштаб ищутся шире, порог ниже.
     * $turns — и кадр, повёрнутый на бок (знак Мигторга ставят до поворота снимка; `MigtorgMarks` у лота со знаком).
     *
     * @return array{path: string, mark: string, k: ?float}|null чистый кадр во временном JPEG (удалить — забота вызвавшего)
     */
    public function __invoke(string $path, ?string $mark = null, bool $turns = false): ?array
    {
        $base = tempnam(sys_get_temp_dir(), 'unmark-');
        @unlink($base);
        $out = $base.'.jpg';
        try {
            // nice: сайт и почта на двух ядрах впереди; на кадр ~0,1 с, на 48 МП — секунды.
            $only = [...($mark === null ? [] : ['--mark', $mark]), ...($turns ? ['--turns'] : [])];
            $result = Process::timeout(60)->run(['nice', '-n', '10', config('xcar.unmark', 'unmark'), ...$only, Watermarks::dirs(), $path, $out]);
            $line = trim((string) collect(explode("\n", trim($result->output())))->last());
            $answer = json_decode($line, true);
            if (! $result->successful() || ! is_array($answer)) {
                Log::warning('unmark упал', ['file' => basename($path), 'exit' => $result->exitCode(), 'stderr' => mb_substr($result->errorOutput(), -1500), 'out' => mb_substr($line, 0, 300)]);

                return $this->none($out);
            }
            if (empty($answer['mark']) || ! is_file($out) || filesize($out) === 0) {
                return $this->none($out);
            }

            return ['path' => $out, 'mark' => (string) $answer['mark'], 'k' => isset($answer['k']) ? (float) $answer['k'] : null];
        } catch (Throwable $e) {
            Log::warning('unmark упал', ['file' => basename($path), 'error' => $e->getMessage()]);

            return $this->none($out);
        }
    }

    /**
     * Новый знак по рамке (доли кадра x0, y0, x1, y1) на первом фото и остальным фото с тем же знаком: `unmark --learn`
     * кладёт форму и json в `Watermarks::learnedDir()`, название — в реестр.
     *
     * @param  list<string>  $photos  первое — то, на котором обвели
     * @return array{name: string, used: int} сколько фото пошло в подбор прозрачности
     *
     * @throws RuntimeException с причиной для человека («мало фото…», «знак в рамке не найден»)
     */
    public function learn(string $title, array $rect, array $photos): array
    {
        $name = 'm'.now()->format('ymdHis');
        $result = Process::timeout(180)->run(['nice', '-n', '10', config('xcar.unmark', 'unmark'), '--learn', $name,
            implode(',', array_map(fn ($v) => round((float) $v, 5), $rect)), Watermarks::learnedDir(), ...$photos]);
        $answer = json_decode(trim((string) collect(explode("\n", trim($result->output())))->last()), true);
        if (! is_array($answer) || empty($answer['mark'])) {
            Log::warning('unmark --learn', ['exit' => $result->exitCode(), 'stderr' => mb_substr($result->errorOutput(), -1500)]);
            throw new RuntimeException(is_array($answer) && ! empty($answer['error']) ? $answer['error'] : 'Знак не собрался');
        }
        Watermarks::set($name, ['title' => $title]);

        return ['name' => $name, 'used' => (int) ($answer['used'] ?? 0)];
    }

    private function none(string $out): null
    {
        @unlink($out);

        return null;
    }
}
