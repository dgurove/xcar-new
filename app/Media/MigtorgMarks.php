<?php

namespace App\Media;

use App\Media\Actions\UnmarkPhoto;
use App\Offers\Offer;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Знак Мигторга — решение по лоту, а не по кадру (21.11.2026): «оригинал» лота либо весь со знаком (75 из 78 кадров), либо
 * без него, а поиск знака изредка срабатывает на листе осмотра или смете (1 из 45, 2 из 101). Приём снимает знак по кадру
 * (`PhotoIngest::place`), итог по машине ставит `settle`: лот со знаком — оставшиеся кадры ещё раз и с поворотом на бок
 * (знак ставят до поворота снимка, Renault 3703); мало — ложные снятия на бумаге (`paper`) возвращаются, а фото остаётся чистым:
 * лот бывает склеен из двух осмотров, и знак — только на старых кадрах (28.12.2026: Chery AUT-26-1184587 — 13 из 172, Jetour
 * AUT-26-701920 — 2 из 101; прежнее «меньше пятой части — ошибка» возвращало знак на место).
 * Снятое руками (свой файл, знак выбран в шторке) не трогается. Зовут `ImportMigtorgLot` и `media:unmark --migtorg`.
 */
final class MigtorgMarks
{
    public function __construct(private UnmarkPhoto $unmark) {}

    /** Лот со знаком: снято хотя бы у двух кадров и не меньше пятой части. */
    public static function marked(int $unmarked, int $total): bool
    {
        return $unmarked >= max(2, (int) ceil($total * 0.2));
    }

    /**
     * @return array{marked: bool, total: int, unmarked: int, false: int, added: int, undone: int} без $apply — только счёт; `false` — ложных
     */
    public function settle(Offer $offer, bool $apply = true): array
    {
        $photos = $offer->photos()->filter(fn (Media $m) => $m->getCustomProperty('migtorg'))->values();
        $auto = $photos->reject(fn (Media $m) => $m->getCustomProperty('unmarked') === UnmarkPhoto::MANUAL || $m->getCustomProperty('unmark_chosen'));
        $done = $auto->filter(fn (Media $m) => $m->getCustomProperty('unmarked'));
        $marked = self::marked($done->count(), $photos->count());
        [$paper, $shots] = $marked ? [collect(), $done] : $done->partition(fn (Media $m) => self::paper(UnmarkPhoto::markedSource($m)));
        // Два фото со знаком — знак у лота есть, и на листе он настоящий.
        $false = $shots->count() >= 2 ? collect() : $paper;
        $result = ['marked' => $marked, 'total' => $photos->count(), 'unmarked' => $done->count(), 'false' => $false->count(), 'added' => 0, 'undone' => 0];
        if (! $apply || ! $done->count()) {
            return $result;
        }
        if ($result['marked']) {
            foreach ($auto->reject(fn (Media $m) => $m->getCustomProperty('unmarked')) as $media) {
                $result['added'] += (int) (bool) $this->safely(fn () => ($this->unmark)($media, null, true), $media);
            }
        } else {
            foreach ($false as $media) {
                $result['undone'] += (int) $this->safely(fn () => $this->unmark->undo($media), $media);
            }
        }

        return $result;
    }

    /** Лист, а не фото: почти белого (светлее 215, без цвета) не меньше 45 %. Сметы и акты — от 50 %, фото, и со снегом, — до 33 %. */
    public static function paper(?string $path): bool
    {
        $image = $path ? @imagecreatefromstring((string) @file_get_contents($path)) : false;
        if (! $image) {
            return false;
        }
        $n = 96;
        $small = imagecreatetruecolor($n, $n);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $n, $n, imagesx($image), imagesy($image));
        $white = 0;
        for ($x = 0; $x < $n; $x++) {
            for ($y = 0; $y < $n; $y++) {
                $c = imagecolorat($small, $x, $y);
                $rgb = [$c >> 16 & 255, $c >> 8 & 255, $c & 255];
                $white += (int) (min($rgb) > 200 && max($rgb) > 215 && max($rgb) - min($rgb) < 25);
            }
        }

        return $white / ($n * $n) >= 0.45;
    }

    /** Кадр, что не дался, — в лог: остальные кадры и приём лота из-за него не встают. */
    private function safely(callable $do, Media $media): mixed
    {
        try {
            return $do();
        } catch (Throwable $e) {
            Log::warning("Знак Мигторга: кадр {$media->id} — {$e->getMessage()}");

            return false;
        }
    }
}
