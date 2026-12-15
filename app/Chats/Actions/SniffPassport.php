<?php

namespace App\Chats\Actions;

use App\Billing\Passport\PassportText;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Паспорт ли это — быстрый ответ, пока менеджер жмёт кнопки окна «Вы уверены?» в чате сделки (15.12.2026, владелец по Владиславу
 * Митрофанову: прислал паспорт в чат, нажал «Уверен, это другое» и «Это другое» — «а это же паспорт!»; `x-chat.doc-ask`). Фото
 * читает тот же `ocr` быстрым режимом (имя на «sniff-»: до 1000 px, без перебора поворотов и проходов поперёк — 2–3 с на фото после
 * загрузки моделей), ответ — `PassportText::looksLike` (не уверены — нет). Первое «да» останавливает чтение. Ничего не хранит.
 * Одна проверка на сервер разом (2 ядра на проде): занято — «нет», сообщение уйдёт как раньше.
 */
final class SniffPassport
{
    public const MAX_FILES = 4;

    /** Секунд на всё чтение: окно ждёт ответа не дольше 10 с после «Это другое», а проверка стартует раньше — при выборе фото. */
    public const SECONDS = 14;

    /** @param  list<UploadedFile>  $files */
    public function __invoke(array $files): bool
    {
        $files = array_slice(array_values(array_filter($files, fn ($f) => $f instanceof UploadedFile && $f->isValid())), 0, self::MAX_FILES);
        if (! $files) {
            return false;
        }
        $lock = Cache::lock('chat-sniff-passport', self::SECONDS + 6);
        if (! $lock->get()) {
            return false;
        }
        $dir = sys_get_temp_dir().'/sniff-'.bin2hex(random_bytes(6));
        @mkdir($dir, 0700, true);
        try {
            $paths = [];
            foreach ($files as $i => $file) {
                $mime = (string) $file->getMimeType();
                if ($mime === 'application/pdf') {
                    // Паспорт PDF-кой — по первой странице.
                    Process::timeout(10)->run(['pdftoppm', '-jpeg', '-r', '110', '-f', '1', '-l', '1', '-singlefile', $file->getRealPath(), "{$dir}/sniff-{$i}"]);
                    is_file("{$dir}/sniff-{$i}.jpg") && $paths[] = "{$dir}/sniff-{$i}.jpg";
                } elseif (str_starts_with($mime, 'image/') && $mime !== 'image/gif') {
                    $path = "{$dir}/sniff-{$i}.".($file->guessExtension() ?: 'jpg');
                    copy($file->getRealPath(), $path) && $paths[] = $path;
                }
            }

            return $paths && $this->read($paths);
        } catch (Throwable $e) {
            Log::warning('Чат: проверка паспорта не прошла', ['error' => $e->getMessage()]);

            return false;
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            @rmdir($dir);
            $lock->release();
        }
    }

    /** @param  list<string>  $paths */
    private function read(array $paths): bool
    {
        $found = false;
        $buffer = '';
        $take = function (string $type, string $output) use (&$buffer, &$found) {
            if ($type !== 'out') {
                return;
            }
            $buffer .= $output;
            while (($n = strpos($buffer, "\n")) !== false) {
                $row = json_decode(substr($buffer, 0, $n), true);
                $buffer = substr($buffer, $n + 1);
                if (is_array($row) && PassportText::looksLike((string) ($row['text'] ?? ''))) {
                    $found = true;
                }
            }
        };
        // nice 5: сайт впереди, почтовый OCR (nice 10) — позади: менеджер ждёт ответа.
        $process = Process::timeout(self::SECONDS)->start(['nice', '-n', '5', config('xcar.ocr', 'ocr'), ...$paths], $take);
        try {
            while (! $found && $process->running()) {
                $process->ensureNotTimedOut();
                usleep(100_000);
            }
            $found || $process->wait();
        } catch (Throwable $e) {
            Log::info('Чат: проверка паспорта не успела', ['files' => count($paths), 'error' => $e->getMessage()]);
        } finally {
            $process->running() && $process->stop(0);
        }

        return $found;
    }
}
