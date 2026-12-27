<?php

namespace App\Media;

use App\Media\Actions\UnmarkPhoto;
use App\Offers\Migtorg;
use App\Offers\Offer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Приём фотографии — единственный путь кадра в медиатеку, у любой модели и любой двери (письмо, архив, телефон,
 * Мигторг, закупка, парковка). Дорожка машины (предложение, ТС, лот) кладёт кадр самой машине (`Cars\Car`). Шаги по порядку (06.10.2026: обрезка листа жила только в почте, и кадры Мигторга
 * ложились с белыми полями):
 * 1. оригинал Мигторга вместо кадра с их сайта со знаком;
 * 2. HEIC → JPEG;
 * 3. лист со снимками → снимки (`PageScan`): по кадру на каждый, тот же лист второй раз не ляжет (`page_sha`);
 * 4. чужой знак площадки снимается (`Unmark`, только у предложения);
 * 5. сжатие до 1600 px в webp (2 МБ → ~200 КБ) — оригинал не хранится;
 * 6. наш знак ставит `StampOnAdd` при добавлении.
 *
 * Кадр поставщика (свойство `partner` — кто загрузил, partner.xcar.ru, 07.11.2026) — без шагов 1, 3 и 4: ничего «умного»
 * с его файлом не происходит — лежит как загрузил, только ужат.
 */
final class PhotoIngest
{
    public function __construct(private PageScan $pages) {}

    public const MAX_DIMENSION = 1600;

    public const QUALITY = 80;

    /** 48 МП с телефонов Samsung проходят; GD держит ~4 байта на пиксель, лимит памяти 512M. */
    public const MAX_SOURCE_PIXELS = 64_000_000;

    public function fromUpload(Model $model, string $collection, UploadedFile $file, array $properties = [], int $max = self::MAX_DIMENSION): Media
    {
        return $this->add($model, $collection, $file->getRealPath(), $file->getClientOriginalName(), $properties, $max);
    }

    /** Загрузка с телефона: кадр ужат до отправки, отпечаток исходника приходит полем sha. */
    public function fromPhone(Model $model, string $collection, Request $request, int $max = self::MAX_DIMENSION, array $properties = []): Media
    {
        $sha = $request->input('sha');
        $properties += is_string($sha) && preg_match('/^[a-f0-9]{64}$/', $sha) ? ['sha' => $sha] : [];

        return $this->fromUpload($model, $collection, $request->file('file'), $properties, $max);
    }

    public function fromString(Model $model, string $collection, string $contents, string $name, array $properties = [], int $max = self::MAX_DIMENSION): Media
    {
        $temp = tempnam(sys_get_temp_dir(), 'kadr-');
        file_put_contents($temp, $contents);

        return $this->add($model, $collection, $temp, $name, $properties, $max);
    }

    /**
     * Уже лежащий у машины файл с этим отпечатком (свой, отправленный в письме — `sent_sha`, лист, с которого резали) в той
     * же стадии: тот же снимок в «Фото при выдаче», что лежит в «при приёме», — новый кадр выдачи, а не тот же.
     */
    private static function twin(Model $model, string $collection, string $sha, ?string $stage): ?Media
    {
        return method_exists($model, 'media') ? $model->media()->where('collection_name', $collection)
            ->where(fn ($q) => $q->where('custom_properties->sha', $sha)->orWhere('custom_properties->sent_sha', $sha)->orWhere('custom_properties->page_sha', $sha))
            ->get()->first(fn (Media $m) => $m->getCustomProperty('stage') === $stage) : null;
    }

    /** Кадр (или все снимки с листа) в коллекцию; возвращает первый. */
    public function add(Model $model, string $collection, string $path, string $name, array $properties = [], int $max = self::MAX_DIMENSION): Media
    {
        // Каждому кадру — свои 30 с (24.11.2026, Иван Орлов, сделка 351: несколько фото договора с айфона разом — «Не получилось»):
        // HEIC → JPEG и сжатие — 4–5 с на кадр, а Octane даёт запросу 30 с на всё (`octane.max_execution_time`); на 6–7 кадрах
        // поток убивался посреди загрузки, 500 без отчёта. Счётчик заново с каждым кадром; без предела (очередь, консоль) — не трогаем.
        if ((int) ini_get('max_execution_time') > 0) {
            set_time_limit(max(30, (int) config('octane.max_execution_time', 30)));
        }
        $bands = [];
        try {
            // Кадр, скачанный с сайта Мигторга со знаком (`{файл}_watermark.webp`), лот которого в индексе, — их
            // оригинал без знака и крупнее.
            $plain = isset($properties['partner']);
            if (! $plain && $collection === 'photos' && $model instanceof Offer && ! isset($properties['migtorg']) && ($uuid = Migtorg::mediaOf($name)) && ($original = $this->migtorgOriginal($uuid))) {
                @unlink($path);
                [$path, $properties['migtorg']] = [$original, $uuid];
            }
            $path = $this->fromHeic($path);
            $this->checkSize($path);
            // Отпечаток исходника — тот же файл (из письма, с телефона, из архива) второй раз не ложится: возвращается лежащий.
            // Проверка здесь, а не у каждой двери (26.10.2026, приборка: ручная загрузка её не делала).
            $properties += ['sha' => hash_file('sha256', $path)];
            if ($twin = self::twin($model, $collection, $properties['sha'], $properties['stage'] ?? null)) {
                return $twin;
            }
            $bands = $collection === 'photos' && ! $plain ? $this->pages($path) : [];
            if (! $bands) {
                return $this->place($model, $collection, $path, $name, $properties, $max);
            }
            // Лист со снимками: каждый снимок — свой кадр; отпечаток у вырезки свой, у всех — отпечаток листа.
            $base = pathinfo($name, PATHINFO_FILENAME);
            $first = null;
            foreach ($bands as $n => $band) {
                $media = $this->place($model, $collection, $band, $base.(count($bands) > 1 ? '-'.($n + 1) : '').'.jpg',
                    ['sha' => hash_file('sha256', $band), 'page_sha' => $properties['sha']] + $properties, $max);
                $first ??= $media;
            }

            return $first;
        } finally {
            @unlink($path);
            foreach ($bands as $band) {
                @unlink($band);
            }
        }
    }

    /**
     * Снимки с листа во временные JPEG; не лист — пустой список (`PageScan` ничего не выбрасывает молча). Тем же шагом
     * пользуется замена файла кадра (`UnmarkPhoto::replace`) и дочистка `media:crop-pages`.
     *
     * @return list<string>
     */
    public function pages(string $path): array
    {
        $out = [];
        foreach ($this->pages->crop((string) file_get_contents($path)) as $contents) {
            $file = tempnam(sys_get_temp_dir(), 'kadr-');
            file_put_contents($file, $contents);
            $out[] = $file;
        }

        return $out;
    }

    /** Один кадр: снятие чужого знака, сжатие, в медиатеку. Исходник не трогает — его убирает `add`. */
    private function place(Model $model, string $collection, string $path, string $name, array $properties, int $max): Media
    {
        $webp = null;
        $clean = null;
        $marked = null;
        try {
            // Чужой знак площадки снимается до сжатия: webp размывает край знака, и формула снятия перестаёт сходиться.
            // Оригинал Мигторга (`migtorg`) — тоже: обычно он без их знака, но у части лотов «оригинал» отдают со знаком
            // (21.11.2026, Lada Vesta № 3952: все 29 кадров с «MIG TORG», снятие их пропускало). Знака нет — `Unmark` молчит.
            if ($collection === 'photos' && $model instanceof Offer && ! isset($properties['partner']) && ($clean = app(Unmark::class)($path))) {
                $properties += ['unmarked' => $clean['mark']] + (isset($clean['k']) ? ['unmark_k' => $clean['k']] : []);
            }
            $webp = $this->shrink($clean['path'] ?? $path, $max);
            // Кадр со знаком остаётся на закрытом диске: «Вернуть со знаком» в просмотрщике и выборка для уточнения знака.
            $marked = $clean ? $this->shrink($path, $max) : null;

            // Дорожка машины (`Cars\OnCar`) кладёт кадр машине со своей меткой (`park` у парковки, `CarFileAdder`).
            $media = $model->addMedia($webp)
                ->usingFileName($this->fileName($name))
                ->usingName(pathinfo($name, PATHINFO_FILENAME))
                ->withCustomProperties($properties)
                ->toMediaCollection($collection);
            if ($marked) {
                $backup = UnmarkPhoto::markedPath($media);
                @mkdir(dirname($backup), 0775, true);
                rename($marked, $backup);
            }

            return $media;
        } finally {
            if ($clean) {
                @unlink($clean['path']);
            }
            if ($marked && is_file($marked)) {
                @unlink($marked);
            }
            if ($webp && is_file($webp)) {
                @unlink($webp);
            }
        }
    }

    /** Оригинал кадра Мигторга во временный файл; не отдали — null, кадр со знаком снимется сетью, как прежде. */
    private function migtorgOriginal(string $uuid): ?string
    {
        $temp = tempnam(sys_get_temp_dir(), 'kadr-');
        try {
            app(Migtorg::class)->download($uuid, $temp);

            return $temp;
        } catch (Throwable) {
            @unlink($temp);

            return null;
        }
    }

    /**
     * HEIC с айфона (папки Carcade полны ими, вложения писем, фото в чат): GD его не читает, перегоняем
     * в JPEG скриптом heic2jpg из образа (deploy/bin). Узнаём по сигнатуре ftyp…, не по имени — из архивов
     * и с телефона имя бывает любым.
     */
    public function isHeic(string $path): bool
    {
        $head = (string) @file_get_contents($path, false, null, 4, 8);

        return (bool) preg_match('/^ftyp(heic|heix|hevc|hevx|heim|heis|mif1|msf1)/', $head);
    }

    /** JPEG рядом во временной папке; исходник не трогается. */
    public function toJpeg(string $path): string
    {
        $base = tempnam(sys_get_temp_dir(), 'heic-');
        $jpg = $base.'.jpg';
        $result = Process::timeout(120)->run(['heic2jpg', $path, $jpg]);
        @unlink($base);
        if (! $result->successful() || ! is_file($jpg) || filesize($jpg) === 0) {
            @unlink($jpg);
            throw new RuntimeException('HEIC не перекодировался: '.trim($result->errorOutput() ?: $result->output()) ?: 'нет heic2jpg');
        }

        return $jpg;
    }

    private function fromHeic(string $path): string
    {
        if (! $this->isHeic($path)) {
            return $path;
        }
        $jpg = $this->toJpeg($path);
        @unlink($path);

        return $jpg;
    }

    private function checkSize(string $path): void
    {
        $size = @getimagesize($path);
        if ($size === false) {
            throw new RuntimeException('Файл не читается как изображение');
        }
        if ($size[0] * $size[1] > self::MAX_SOURCE_PIXELS) {
            throw new RuntimeException("Кадр слишком большой: {$size[0]}×{$size[1]}");
        }
    }

    /** Тот же приём без медиатеки: путь к ужатому webp во временном файле; удалить — забота вызвавшего. */
    public function shrink(string $path, int $max = self::MAX_DIMENSION): string
    {
        $webp = $path.'.webp';
        $source = $this->isHeic($path) ? $this->toJpeg($path) : $path;
        try {
            Image::load($source)->fit(Fit::Max, $max, $max)->format('webp')->quality(self::QUALITY)->save($webp);
        } catch (Throwable $e) {
            throw new RuntimeException('Кадр не пережался: '.$e->getMessage(), previous: $e);
        } finally {
            if ($source !== $path) {
                @unlink($source);
            }
        }
        if (! is_file($webp) || filesize($webp) === 0) {
            throw new RuntimeException('Кадр не пережался');
        }

        return $webp;
    }

    private function fileName(string $original): string
    {
        $base = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', pathinfo($original, PATHINFO_FILENAME)) ?? '', '-.');

        // Случайный хвост (13.10.2026): /media/ отдаётся без входа, номера кадров идут подряд, а имена с камеры
        // (IMG_1234) угадываются — по ним вытягивали бы кадры закрытых предложений.
        return ($base === '' ? 'kadr' : $base).'-'.Str::lower(Str::random(16)).'.webp';
    }
}
