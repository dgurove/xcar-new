<?php

namespace App\Offers\Share;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;
use ZipArchive;

/**
 * PDF для отправки в мессенджер: страница на фотографию, по размеру кадра,
 * базовый JPEG 1280 px. Готовый файл кэшируется на диске по набору фото и знаку.
 * Объект — оффер или машина закупки (`Subject`).
 */
final class SharePdf
{
    public const MAX = 1280;

    public const QUALITY = 72;

    public const DISK = 'cache';

    /** Сколько кадров в PDF по умолчанию — и в «Поделиться» на сайте, и в боте предложений (21.10.2026, владелец: «первые 10»). */
    public const PREPARED = 10;

    public function __construct(private PdfWriter $writer) {}

    /**
     * Готовый PDF по умолчанию: первые 10 видимых кадров без знака — так «Поделиться» отмечает сам, и так шлёт бот
     * предложений. Собирают его заранее (`Jobs\PrepareSharePdf` при публикации и смене кадров), кэш тот же, что у `build`.
     */
    public function prepared(Subject $subject): string
    {
        return $this->build($subject, $subject->model->visiblePhotos()->take(self::PREPARED)->pluck('id')->all(), false);
    }

    /** Ключ готового PDF по умолчанию — им бот помнит `file_id` в Telegram (`OffersBot::document`). */
    public function preparedKey(Subject $subject): ?string
    {
        $media = $subject->model->visiblePhotos()->take(self::PREPARED);

        return $media->isEmpty() ? null : $this->key($subject, $media->values(), false);
    }

    /** @param  list<int>  $mediaIds */
    public function build(Subject $subject, array $mediaIds, bool $watermark): string
    {
        $media = $subject->photos()->filter(fn (Media $m) => in_array($m->id, $mediaIds, true))->values();
        if ($media->isEmpty()) {
            throw new RuntimeException('Не выбрано ни одной фотографии');
        }
        $key = $this->key($subject, $media, $watermark);
        // Готовый PDF — кэш: пересобирается из фото, storage:gc стирает старые.
        $path = $subject->cacheDir()."/{$key}.pdf";
        $disk = Storage::disk(self::DISK);
        if ($disk->exists($path)) {
            return $disk->path($path);
        }

        // Задача заранее и человек могут собирать один файл разом: второй ждёт первого и берёт готовый.
        return Cache::lock('share-pdf:'.$key, 120)->block(90, function () use ($subject, $media, $watermark, $path, $disk) {
            return $disk->exists($path) ? $disk->path($path) : $this->write($subject, $media, $watermark, $path);
        });
    }

    /**
     * Кадры заранее, пачкой (02.11.2026: PDF из сотен фото не собрать за время запроса — каждый кадр ужимается из
     * оригинала): шторка зовёт по 10 и показывает ход, PDF потом лишь складывает готовые JPEG. stamped — ещё и со знаком
     * (для ZIP и «фото»).
     *
     * @param  list<int>  $mediaIds
     */
    public function warm(Subject $subject, array $mediaIds, bool $stamped): void
    {
        foreach ($subject->photos()->filter(fn (Media $m) => in_array($m->id, $mediaIds, true)) as $m) {
            try {
                $this->jpeg($subject, $m, false);
                $stamped && $this->jpeg($subject, $m, true);
            } catch (Throwable $e) {
                Log::warning('Кадр для «Поделиться» не готов', ['media' => $m->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Больше 10 кадров — архивом (02.11.2026): системный лист Chrome не берёт больше 10 файлов, Safari на iPhone падает на
     * сотнях. Внутри — папки групп («Фото от страховой», «Фото при приёме»), кадры с номером по порядку; без сжатия — JPEG
     * и так сжат. Кэш — как у PDF.
     *
     * @param  list<int>  $mediaIds
     */
    public function zip(Subject $subject, array $mediaIds, bool $watermark): string
    {
        $groups = collect($subject->photoGroups())->map(fn ($g) => [...$g, 'photos' => $g['photos']->filter(fn (Media $m) => in_array($m->id, $mediaIds, true))->values()])
            ->filter(fn ($g) => $g['photos']->isNotEmpty())->values();
        $media = $groups->flatMap(fn ($g) => $g['photos']);
        if ($media->isEmpty()) {
            throw new RuntimeException('Не выбрано ни одной фотографии');
        }
        $key = 'zip-'.$this->key($subject, $media, $watermark);
        $path = $subject->cacheDir()."/{$key}.zip";
        $disk = Storage::disk(self::DISK);
        if ($disk->exists($path)) {
            return $disk->path($path);
        }

        return Cache::lock('share-zip:'.$key, 120)->block(90, function () use ($subject, $groups, $watermark, $path, $disk) {
            if ($disk->exists($path)) {
                return $disk->path($path);
            }
            $disk->makeDirectory(dirname($path));
            $tmp = $disk->path($path).'.'.getmypid().'.tmp';
            $zip = new ZipArchive;
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Архив не сформировался');
            }
            $n = 0;
            foreach ($groups as $g) {
                foreach ($g['photos'] as $m) {
                    try {
                        $name = ($g['folder'] ? $g['folder'].'/' : '').$subject->photoName(++$n);
                        $zip->addFile($this->jpeg($subject, $m, $watermark), $name);
                        $zip->setCompressionName($name, ZipArchive::CM_STORE);
                    } catch (Throwable $e) {
                        Log::warning('Фотография не попала в архив', ['media' => $m->id, 'error' => $e->getMessage()]);
                    }
                }
            }
            $zip->close();
            rename($tmp, $disk->path($path));

            return $disk->path($path);
        });
    }

    /** Строка знака — в ключе: у машины закупки она своя в CRM (ДЛ) и на xcar (номер в закупке). */
    private function key(Subject $subject, Collection $media, bool $watermark): string
    {
        return substr(sha1($subject->cacheDir().':'.$media->pluck('id')->implode(',').':'.($watermark ? $this->stamp($subject) : 0).':'.$media->max('updated_at')), 0, 16);
    }

    private function write(Subject $subject, Collection $media, bool $watermark, string $path): string
    {
        $disk = Storage::disk(self::DISK);

        $photos = [];
        foreach ($media as $m) {
            try {
                // Кадр для PDF — без знака: полосу рисует сам PDF, резкую на любом увеличении.
                $file = $this->jpeg($subject, $m, false);
                [$width, $height] = getimagesize($file);
                $photos[] = ['path' => $file, 'width' => $width, 'height' => $height];
            } catch (Throwable $e) {
                Log::warning('Фотография не попала в PDF', ['media' => $m->id, 'error' => $e->getMessage()]);
            }
        }
        // Целиком или никак: недописанный файл не отдаётся ни сайту, ни боту.
        $disk->makeDirectory(dirname($path));
        $tmp = $disk->path($path).'.'.getmypid().'.tmp';
        file_put_contents($tmp, $this->writer->write($photos, $watermark ? $this->stamp($subject) : null));
        rename($tmp, $disk->path($path));
        $this->prune($subject->cacheDir(), $path);

        return $disk->path($path);
    }

    /**
     * Кадр для отправки фотографиями: базовый JPEG 1280 px, знак — та же полоса снизу, что в PDF, но впечённая в
     * картинку. Кэш рядом с PDF в `photos/`: его же берёт PDF, `prune` подпапку не видит, чистит `storage:gc`.
     */
    public function jpeg(Subject $subject, Media $m, bool $watermark): string
    {
        $mark = $watermark ? substr(sha1($this->stamp($subject)), 0, 8) : '0';
        $path = $subject->cacheDir().'/photos/'.$m->id.'-'.$mark.'-'.$m->updated_at?->timestamp.'.jpg';
        $disk = Storage::disk(self::DISK);
        if ($disk->exists($path)) {
            return $disk->path($path);
        }
        $disk->makeDirectory(dirname($path));
        $tmp = $disk->path($path).'.'.getmypid().'.tmp.jpg';
        try {
            if ($watermark) {
                $this->stampJpeg($this->jpeg($subject, $m, false), $tmp, $this->stamp($subject));
            } else {
                Image::useImageDriver('gd')->loadFile($m->getPath())->fit(Fit::Max, self::MAX, self::MAX)->quality(self::QUALITY)->save($tmp);
            }
            rename($tmp, $disk->path($path));
        } finally {
            @unlink($tmp);
        }

        return $disk->path($path);
    }

    public function stamp(Subject $subject): string
    {
        return implode('   ', array_filter([$subject->label, $subject->date?->format('d.m.Y'), 'xcar.ru']));
    }

    /** Полоса как у `PdfWriter`: 3,8 % высоты (10–20 pt при 150 dpi), тёмная с прозрачностью 0,42, белый текст по центру. */
    private function stampJpeg(string $from, string $to, string $text): void
    {
        $image = @imagecreatefromjpeg($from);
        if ($image === false) {
            throw new RuntimeException('Кадр не читается');
        }
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = 150 / 72;
        $bar = (int) round(min(20 * $scale, max(10 * $scale, $h * 0.038)));
        imagealphablending($image, true);
        imagefilledrectangle($image, 0, $h - $bar, $w, $h, imagecolorallocatealpha($image, 31, 31, 31, (int) round(127 * (1 - 0.42))));
        $font = resource_path('fonts/pdf/Onest-Regular.ttf');
        $size = $bar * 0.55 * 0.75; // кегль в пунктах: GD считает при 96 dpi
        $box = imagettfbbox($size, 0, $font, $text);
        $textW = $box[2] - $box[0];
        $capH = -$box[7];
        $left = (int) max(round($bar * 0.6), ($w - $textW) / 2);
        $baseline = (int) round($h - ($bar - $capH) / 2);
        imagettftext($image, $size, 0, $left, $baseline, imagecolorallocate($image, 255, 255, 255), $font, $text);
        imageinterlace($image, false);
        imagejpeg($image, $to, self::QUALITY);
    }

    private function prune(string $dir, string $keep): void
    {
        $disk = Storage::disk(self::DISK);
        $files = collect($disk->files($dir))->filter(fn ($f) => $f !== $keep)->sortByDesc(fn ($f) => $disk->lastModified($f))->values();
        foreach ($files->slice(5) as $f) {
            $disk->delete($f);
        }
    }
}
