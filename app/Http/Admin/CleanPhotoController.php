<?php

namespace App\Http\Admin;

use App\Media\Thumb;
use App\Media\Watermark;
use App\Media\WebpJpeg;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Кадр без водяного знака (кому — `Media\CleanFor`: сотрудник, менеджер после своей оценки) (24.11.2026, владелец: «знаки — для менеджеров, пока не дадут оценку; зачем они в
 * админке»). Знак впечён в сам файл (`StampPhoto`), чистая копия — на закрытом диске (`Watermark::cleanPath`): `MediaUrl` таким
 * ведёт сюда вместо `/media/…`. Размеры — как конверсии (`w320|640|960`, считаются раз и лежат в `cache`), без размера — копия
 * целиком, `jpg` — она же JPEG-ом для «Скачать» в просмотре. Знака нет или копии нет — файл как есть.
 */
final class CleanPhotoController
{
    public function show(Media $media, ?string $size = null)
    {
        abort_unless(\App\Media\CleanFor::allows(auth()->user(), $media), 404);
        // Снятие знака (`UnstampPhoto`) кладёт чистую копию на место оригинала и стирает её — галерея, открытая до того, ещё
        // просит этот адрес (18.12.2026, 500 «clean/176469.webp does not exist»: копия была при проверке и пропала к отправке).
        // Поэтому файл открывается сразу (открытый файл живёт и после удаления), пропала копия — отдаётся оригинал.
        $clean = $media->getCustomProperty('watermarked', false) ? Watermark::cleanPath($media) : null;
        $file = $clean && is_file($clean) ? $clean : $media->getPath();
        $v = $media->updated_at?->timestamp ?? 0;
        if ($size === 'jpg') {
            $jpeg = WebpJpeg::of($file, "clean-{$media->id}-{$v}") ?? WebpJpeg::of($media->getPath(), "clean-{$media->id}-{$v}");
            abort_unless($jpeg, 404);

            return $this->send($jpeg, 'image/jpeg', 'private, max-age=86400', [
                'Content-Disposition' => "inline; filename*=UTF-8''".rawurlencode(WebpJpeg::name($media->file_name)),
            ]);
        }
        if ($size !== null) {
            $file = Thumb::of($file, false, "clean-{$media->id}-{$size}-{$v}", (int) $size) ?? $file;
        }
        $type = $file === $clean ? null : 'private, no-cache';
        if (! is_file($file)) {
            $file = $media->getPath();
            $type = 'private, no-cache';
        }

        return $this->send($file, null, $type ?? 'private, max-age=31536000, immutable');
    }

    /** Отдать открытым файлом: удаление после открытия отправку не роняет. */
    private function send(string $file, ?string $mime, string $cache, array $headers = []): StreamedResponse
    {
        $handle = is_file($file) ? @fopen($file, 'rb') : false;
        abort_unless($handle, 404);
        $size = fstat($handle)['size'] ?? null;
        $mime ??= mime_content_type($handle) ?: 'application/octet-stream';
        rewind($handle);

        return response()->stream(function () use ($handle) {
            fpassthru($handle);
            fclose($handle);
        }, 200, $headers + array_filter([
            'Content-Type' => $mime,
            'Content-Length' => $size,
            'Cache-Control' => $cache,
        ], fn ($v) => $v !== null));
    }
}
