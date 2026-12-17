<?php

namespace App\Live;

use App\Cars\Car;
use App\Cars\Events\CarChanged;
use App\Logistics\Listeners\RefreshLogistics;
use App\Logistics\Transport;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\Showing;
use App\Park\City;
use App\Park\Request as ParkRequest;
use App\Park\Vehicle;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Машина поменялась — перечитываются все экраны, где она видна: продажа в CRM (список, редактор, галерея, «Сделки»,
 * «Гараж»), на сайте (плитка на экране, страница, гараж и сделка менеджера), хранение на парковке («Заявки», «Наличие»,
 * дело ТС), перевозка в логистике. Одна машина у всех дорожек (`Cars\Car`, 14.10.2026), поэтому правка на парковке —
 * это правка и в CRM, и наоборот. Списки (CRM, «Работа», «Заявки», «Наличие») — строкой этой машины (`Publisher::rows`),
 * страница машины — целиком. Пачкой (OCR, импорт кадров, команда) экраны не дёргаются на каждую машину —
 * `Publisher::refreshSoon`.
 */
final class RefreshCar
{
    public function __construct(private Publisher $publish) {}

    public function __invoke(CarChanged $e): void
    {
        // Только отметки кадров (глаз, порядок, поворот): экраны перечитываются, раскладка вкладок и счётчики — нет (`Publisher::calm`).
        $e->fields === self::MARKS ? Publisher::calm(fn () => $this->publish($e)) : $this->publish($e);
    }

    /** Отметки кадров: ни состав файлов, ни вкладку машины они не меняют. */
    public const MARKS = ['photos', 'marks'];

    private function publish(CarChanged $e): void
    {
        $offer = Offer::withoutGlobalScopes()->with(['deal', 'garageCar'])->where('car_id', $e->carId)->first();
        $vehicle = Vehicle::withoutGlobalScope(City::SCOPE)->where('car_id', $e->carId)->first(['id', 'car_id']);
        if ($offer) {
            $this->offer($offer);
        }
        if ($vehicle) {
            $this->publish->refreshSoon(Topics::PARK, ["/cars/{$vehicle->id}"]);
            // Списки — строкой ТС, а не морфом всего «Наличия»; в «Заявках» ключ строки — заявка, закрытые тоже: ушедшая
            // с экрана уходит.
            $requests = ParkRequest::withoutGlobalScope(City::SCOPE)->where('vehicle_id', $vehicle->id)->pluck('id')->all();
            $this->publish->rowsSoon(Topics::PARK, ['/requests' => $requests, '/cars' => [$vehicle->id]]);
        }
        Transport::open()->where('car_id', $e->carId)->get()->each(fn (Transport $t) => $this->publish->refreshSoon(RefreshLogistics::topics($t), ['/transports', "/transports/{$t->id}"]));
    }

    private function offer(Offer $offer): void
    {
        $n = $offer->number;
        $this->publish->refreshSoon(Topics::STAFF, ["/offers/{$n}"]);
        // Списки CRM — строкой машины (`Rows`): в «Сделках» ключ — сделка, у машины их бывает несколько.
        $this->publish->rowsSoon(Topics::STAFF, ['/offers' => [$n]]);
        // На сайте — где её видят: в продаже, в галерее, в сделке (белый список); плитка — только та, что на экране.
        if (in_array($offer->state, [OfferState::Open, OfferState::Sold], true) || $offer->isGallery()) {
            $seers = [Topics::CATALOG, ...Showing::seersOf($offer)->map(fn ($id) => Topics::user($id))->all()];
            $this->publish->card($n, $seers, only: true);
            $this->publish->refreshSoon($seers, ["/offers/{$n}"]);
        }
        // С машиной работает менеджер: его сделка и гараж (вывоз — в логистике, ниже).
        if ($buyer = $offer->deal?->buyer_id) {
            $this->publish->refreshSoon(Topics::user($buyer), ['/deals', "/deals/{$offer->deal->id}"]);
        }
        if ($manager = $offer->garageCar?->manager_id) {
            $this->publish->refreshSoon(Topics::user($manager), ['/garage', "/garage/cars/{$n}"]);
        }
    }

    /**
     * Файлы машины: добавили (`added` — когда файл уже лёг на диск, а не когда завели строку), удалили, скрыли из
     * продажи, переставили, сменили стадию. Сжатые копии (`generated_conversions`) — не правка: их дописывает очередь
     * после каждого кадра.
     */
    public static function media(Media $media, bool $added = false, bool $gone = false): void
    {
        if ($media->model_type !== Car::class || ! $media->model_id) {
            return;
        }
        if (! $added && ! $gone && ($media->wasRecentlyCreated || ! $media->wasChanged(['custom_properties', 'order_column', 'model_id', 'collection_name']))) {
            return;
        }
        $id = (int) $media->model_id;
        // Глаз, порядок, стадия кадра — отметки (`MARKS`); пришёл, ушёл, переехал к другой машине или в документы — состав.
        $marks = ! $added && ! $gone && ! $media->wasChanged(['model_id', 'collection_name']);
        if (self::$batch !== null) {
            self::$batch[$id] = (self::$batch[$id] ?? true) && $marks;

            return;
        }
        DB::afterCommit(fn () => CarChanged::dispatch($id, $marks ? self::MARKS : ['photos']));
    }

    /** Машины, чьи кадры правит идущая пачка (`batch`), и только ли отметки; вне пачки — null. @var array<int, bool>|null */
    private static ?array $batch = null;

    /**
     * Пачка правок кадров — одно «машина изменилась» на машину после неё, а не на каждый кадр (07.12.2026: «Скрыть все» на
     * сотне кадров слало сотню событий, по ~25 запросов каждое, — 1300–5200 запросов и до 9 с у Андрея). Упало — ничего не шлём.
     */
    public static function batch(callable $work): mixed
    {
        if (self::$batch !== null) {
            return $work();
        }
        self::$batch = [];
        try {
            $result = $work();
            $cars = self::$batch;
        } finally {
            self::$batch = null;
        }
        foreach ($cars as $id => $marks) {
            DB::afterCommit(fn () => CarChanged::dispatch($id, $marks ? self::MARKS : ['photos']));
        }

        return $result;
    }
}
