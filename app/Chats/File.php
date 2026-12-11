<?php

namespace App\Chats;

use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

#[Fillable(['message_id', 'name', 'mime', 'size', 'path', 'width', 'height'])]
class File extends Model
{
    use FastAttributes;

    public const UPDATED_AT = null;

    protected $table = 'chat_files';

    protected static function booted(): void
    {
        static::deleted(fn (File $file) => Storage::disk('private')->delete($file->path));
        // Размеры фото — при записи, кто бы ни клал (`PostMessage`, `ChatFiles::copy`): пузырь шириной фото и место до загрузки (11.12.2026).
        // Не прочлось — файл всё равно пишется: `saving`, вернувший false, отменил бы запись.
        static::saving(function (File $file): void {
            $file->width === null && $file->isImage() && $file->measure();
        });
    }

    /** Прочитать ширину и высоту фото из файла; не картинка или файла нет — false. */
    public function measure(): bool
    {
        $body = $this->isImage() ? $this->contents() : null;
        $size = $body ? @getimagesizefromstring($body) : false;
        if (! $size || $size[0] < 1 || $size[1] < 1) {
            return false;
        }
        // JPEG с телефона повёрнут меткой EXIF (5–8 — на 90°): браузер его поворачивает, значит, и стороны меняются местами.
        $turn = ($size['mime'] ?? '') === 'image/jpeg' && in_array(self::orientation($body), [5, 6, 7, 8], true);
        [$this->width, $this->height] = $turn ? [$size[1], $size[0]] : [$size[0], $size[1]];

        return true;
    }

    /** Метка поворота EXIF у JPEG (1 — как есть); прочитать нечем или нечего — 1. */
    private static function orientation(string $jpeg): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $jpeg);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        return (int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1);
    }

    /** Размеры фото для вида (`--w`/`--h` у `<img>` в чате); неизвестны — пусто. */
    public function sizeStyle(): ?string
    {
        return $this->width && $this->height ? '--w:'.$this->width.';--h:'.$this->height : null;
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'message_id');
    }

    public function isImage(): bool
    {
        // SVG — файл, а не фото: на странице он исполнил бы свой скрипт (25.11.2026, в чат — любой файл).
        // HEIC, что не пережался в webp (27.11.2026 на проде два таких), браузеры кроме Safari не показывают — файлом со «Скачать» (12.12.2026).
        return str_starts_with($this->mime, 'image/') && ! in_array($this->mime, ['image/svg+xml', 'image/heic', 'image/heif'], true);
    }

    public function contents(): ?string
    {
        $disk = Storage::disk('private');

        return $disk->exists($this->path) ? $disk->get($this->path) : null;
    }
}
