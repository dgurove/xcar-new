<?php

namespace App\Media;

use App\Live\RefreshCar;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Park\Vehicle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Кадр скрыт из показа: глазом (`hidden`), а без отметки — кадр VIN-таблички и документов с приёма на парковке: они для
 * дела, не для покупателя. Глаз открывает и их.
 */
final class Hidden
{
    /**
     * Свойства нового кадра — одно правило для всех дверей (руками, письмо, архив, лот Мигторга; владелец 26.10.2026):
     * пока предложение не опубликовано, кадр виден сразу; у опубликованного — скрыт, пока не посмотрят (глаз). У ТС глаз —
     * показ в продаже: скрыт, только если её продажа уже на витрине.
     */
    public static function incoming(Model $lane): array
    {
        $offer = $lane instanceof Vehicle ? $lane->offer : $lane;

        return $offer instanceof Offer && $offer->state !== OfferState::Draft ? ['hidden' => true] : [];
    }

    /**
     * Кадр, который принесла система (лот Мигторга, письмо), к предложению, чьи фото человек уже разобрал: машину показывали
     * (`published_at`) или кадры открывали и скрывали глазом (24.12.2026, Tank 300 AUT-26-950262: приём кончился, машина снова
     * стала черновиком, Мигторг доложил пять кадров — легли открытыми, и после публикации их увидели менеджеры; Андрей: «Не
     * должны показываться закрытые»). Такой ложится скрытым, пока его не откроют. Приём на парковке — по-прежнему `incoming`.
     */
    public static function late(Model $lane): array
    {
        return $lane instanceof Offer && self::sorted($lane) ? ['hidden' => true] : self::incoming($lane);
    }

    private static function sorted(Offer $offer): bool
    {
        if ($offer->published_at !== null) {
            return true;
        }
        $photos = fn () => $offer->media()->where('collection_name', 'photos');

        // `eye` пишет глаз; у разобранных раньше — явное «открыт» (`hidden: false` ставил только человек).
        return $photos()->where('custom_properties->hidden', true)->exists()
            && $photos()->where(fn ($q) => $q->where('custom_properties->eye', true)->orWhere('custom_properties->hidden', false))->exists();
    }

    /**
     * Кадр из письма страховой (ветка, ответ по сделке, облако по ссылке): как `incoming`, а у черновика, который уже видят
     * менеджеры (отдан на оценку, в галерее), — тоже скрыт (03.11.2026: кадром бывает скан из письма, а из писем менеджеру
     * сам не идёт ничего) и у уже разобранного (`late`). Руками и из архива — по `incoming`, с Мигторга — по `late`.
     */
    public static function fromLetter(Model $lane): array
    {
        $offer = $lane instanceof Vehicle ? $lane->offer : $lane;
        $seen = $offer instanceof Offer && $offer->state === OfferState::Draft && ($offer->isGallery() || $offer->estimates()->open()->exists());

        return $seen ? ['hidden' => true] : self::late($lane);
    }

    public static function is(Media $media): bool
    {
        return (bool) $media->getCustomProperty('hidden', false);
    }

    /**
     * «Показать все» / «Скрыть все»: одним значением, без лишней записи у тех, что уже такие. Одной транзакцией: на HDD
     * прода каждая запись — свой COMMIT 160–290 мс, и 30 кадров шли 5–9 с, а кнопка всё это время молчала (08.10.2026,
     * начальник: «Скрыть все» часто не работает).
     */
    public static function set(iterable $media, bool $hidden): void
    {
        // Экраны машины — одним событием после всех кадров (`RefreshCar::batch`).
        RefreshCar::batch(fn () => DB::transaction(function () use ($media, $hidden) {
            foreach ($media as $m) {
                if (self::is($m) !== $hidden) {
                    self::write($m->setCustomProperty('hidden', $hidden));
                }
            }
        }));
    }

    /**
     * Глаз пачкой и состоянием, а не переключателем (17.12.2026, сотрудники: «нажал открыть — закрылась»; на проде каждое нажатие —
     * свой коммит 160–290 мс и своё живое событие): клиент копит нажатия ~300 мс и шлёт, каким должен стать каждый кадр
     * (`photos[id] = 0|1`). Повтор запроса ничего не ломает, ответы не по порядку не откатывают; одна транзакция и одно событие.
     *
     * @param  iterable<Media>  $media  кадры машины (чужие id из запроса сюда не попадают)
     * @param  array<int|string, mixed>  $want  id → скрыт ли
     */
    public static function apply(iterable $media, array $want): void
    {
        RefreshCar::batch(fn () => DB::transaction(function () use ($media, $want) {
            foreach ($media as $m) {
                if (array_key_exists($m->id, $want) && self::is($m) !== ($hidden = (bool) $want[$m->id])) {
                    self::write($m->setCustomProperty('hidden', $hidden));
                }
            }
        }));
    }

    /** Состояния из запроса глаза пачкой: `photos[id] = 0|1`; не пачка — null. @return array<int, bool>|null */
    public static function wanted(\Illuminate\Http\Request $request): ?array
    {
        $photos = $request->input('photos');
        if (! is_array($photos)) {
            return null;
        }
        $out = [];
        foreach ($photos as $id => $hidden) {
            ctype_digit((string) $id) && $out[(int) $id] = (bool) (int) $hidden;
        }

        return $out;
    }

    /**
     * Ответ на глаз: пустой — кадры на экране клиент уже перевернул сам. Сменился главный кадр (главным без выбора считается
     * первый видимый) — его id в `X-Main-Photo` (0 — главного нет): звезду и обложку клиент переставит сам (`photos_controller`
     * `placeMain`). До 17.12.2026 тут присылался весь блок фото, и браузер морфил ~440 узлов на каждое нажатие — 120 мс на телефоне.
     */
    public static function reply(?int $was, ?int $now)
    {
        $response = response()->noContent();

        return $was === $now ? $response : $response->header('X-Main-Photo', (string) ($now ?? 0));
    }

    /** Глаз: переключить и сохранить. */
    public static function toggle(Media $media): void
    {
        self::write($media->setCustomProperty('hidden', ! self::is($media)));
    }

    /**
     * Без `updated_at`: по нему версия адреса кадра (`MediaUrl::for`, `?v=`), и каждый глаз заставлял плитку и просмотр качать
     * тот же кадр заново (17.12.2026, «нажал — пролагал»). Сам файл глаз не меняет; событие `saved` — как обычно (`RefreshCar`).
     */
    private static function write(Media $media): void
    {
        // Глаз нажал человек: фото машины разобраны (`sorted`).
        $media->setCustomProperty('eye', true)->timestamps = false;
        try {
            $media->save();
        } finally {
            $media->timestamps = true;
        }
    }
}
