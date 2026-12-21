<?php

namespace App\Media\Console;

use App\Mail\Attachment;
use App\Mail\Parts;
use App\Support\FileBytes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Разово (21.12.2026): файлы, что пришли от отправителя с мусором перед содержимым и неверным именем (`Support\FileBytes`).
 * Документы машин — байты, имя, тип и миниатюры на месте, без нового id (ссылки в истории и чатах живы). Вложения писем —
 * испорченная копия в кэше стирается: при следующем открытии вложение придёт из ящика и починится само (`Parts::repaired`).
 * Без `--apply` — только список.
 */
class RepairBytes extends Command
{
    protected $signature = 'files:repair-bytes {--apply}';

    protected $description = 'Починить файлы с мусором перед содержимым: документы машин и кэш вложений писем';

    public function handle(FileManipulator $files): int
    {
        $apply = (bool) $this->option('apply');
        $fixed = 0;
        Media::query()->where('mime_type', 'application/octet-stream')->orWhere('custom_properties->source', 'mail')
            ->lazyById()->each(function (Media $media) use ($apply, $files, &$fixed) {
                $path = $media->getPath();
                if (! is_file($path) || ! FileBytes::suspicious((string) file_get_contents($path, false, null, 0, 64))) {
                    return;
                }
                $fix = FileBytes::repair((string) file_get_contents($path), $media->file_name, $media->mime_type);
                $this->line("документ {$media->id} {$media->file_name} → {$fix['name']} ({$fix['mime']})");
                $fixed++;
                if (! $apply) {
                    return;
                }
                try {
                    $target = dirname($path).'/'.$fix['name'];
                    file_put_contents($target, $fix['bytes']);
                    if ($target !== $path) {
                        @unlink($path);
                    }
                    $media->forceFill(['file_name' => $fix['name'], 'mime_type' => $fix['mime'], 'size' => strlen($fix['bytes'])])->save();
                    $files->createDerivedFiles($media->refresh());
                } catch (Throwable $e) {
                    $this->warn("документ {$media->id}: {$e->getMessage()}");
                }
            });

        $cache = Storage::disk(Parts::CACHE_DISK);
        $dropped = 0;
        Attachment::query()->where('mime', 'application/octet-stream')->lazyById()->each(function (Attachment $a) use ($apply, $cache, &$dropped) {
            $cached = "mail/{$a->id}";
            if (! $cache->exists($cached) || ! FileBytes::suspicious((string) file_get_contents($cache->path($cached), false, null, 0, 64))) {
                return;
            }
            $this->line("вложение {$a->id} {$a->filename}: копия в кэше испорчена");
            $dropped++;
            if ($apply) {
                $cache->delete($cached);
            }
        });

        $this->info(($apply ? 'Починено' : 'Найдено').": документов {$fixed}, вложений в кэше {$dropped}");

        return self::SUCCESS;
    }
}
