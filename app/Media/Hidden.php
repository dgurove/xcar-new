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
     * Кадр из письма страховой (ветка, ответ по сделке, облако по ссылке): как `incoming`, а у черновика, который уже видят
     * менеджеры (отдан на оценку, в галерее), — тоже скрыт (03.11.2026: кадром бывает скан из письма, а из писем менеджеру
     * сам не идёт ничего). Руками, с Мигторга и из архива — по `incoming`.
     */
    public static function fromLetter(Model $lane): array
    {
        $offer = $lane instanceof Vehicle ? $lane->offer : $lane;
        $seen = $offer instanceof Offer && $offer->state === OfferState::Draft && ($offer->isGallery() || $offer->estimates()->open()->exists());

        return $seen ? ['hidden' => true] : self::incoming($lane);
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
        $media->timestamps = false;
        try {
            $media->save();
        } finally {
            $media->timestamps = true;
        }
    }
}
