<?php

namespace App\Media;

use App\Media\Actions\UnmarkPhoto;
use App\Offers\Offer;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Знак Мигторга по лоту (21.11.2026). Кадр решает детектор `unmark` при приёме (`PhotoIngest::place`): знак — только точно на
 * своём месте, на листе (смета, акт) — ещё и точной силы (28.12.2026: ложные находки на сметах лежали мимо места на 3–4 px).
 * Итог по машине ставит `settle`: лот со знаком — оставшиеся кадры ещё раз и с поворотом на бок (знак ставят до поворота
 * снимка, Renault 3703); знак у части кадров — они остаются чистыми: лот бывает склеен из двух осмотров (Chery AUT-26-1184587 —
 * 19 из 172, Jetour AUT-26-701920 — 2 из 101; прежнее «меньше пятой части — ошибка» возвращало знак на место). Назад идёт
 * только единственное на лот снятие с необычной силой (`SURE`).
 * Снятое руками (свой файл, знак выбран в шторке) не трогается. Зовут `ImportMigtorgLot` и `media:unmark --migtorg`.
 */
final class MigtorgMarks
{
    /** Сила своего знака: у 98 % из 1264 снятых — 0,86–1,26 (28.12.2026). */
    private const SURE = [0.8, 1.3];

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
        $false = $done->count() === 1 ? $done->reject(fn (Media $m) => self::sure($m)) : collect();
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

    private static function sure(Media $media): bool
    {
        $k = $media->getCustomProperty('unmark_k');

        return $k === null || ($k >= self::SURE[0] && $k <= self::SURE[1]);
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
