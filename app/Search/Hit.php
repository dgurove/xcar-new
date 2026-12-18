<?php

namespace App\Search;

use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Строка выдачи поиска в шапке: название, код (номер убытка с логотипом вендора — только CRM и парковка), фраза «где и
 * что» кусками и куда ведёт. `action` — кнопка формой вместо перехода («Завести» номера из таблицы Кати). `external` —
 * другой хост (дело ТС на парковке из CRM): ссылка без Turbo.
 */
final class Hit
{
    /**
     * @param  list<string>  $line
     * @param  array{url: string, label: string}|null  $action
     */
    public function __construct(
        public string $title,
        public ?string $href = null,
        public array $line = [],
        public ?string $ref = null,
        public ?int $vendorId = null,
        public ?array $action = null,
        public bool $external = false,
        public int $rank = 1,
        // Картинка строки (18.12.2026, владелец: поиск «полностью нормально переделать»; по макету — снимок машины слева):
        // главный кадр (`Cars::top` берёт кадры всей выдачи одним запросом) или силуэт типа ТС смыслом `Icon`.
        public ?Media $photo = null,
        public ?string $icon = null,
        /** Машина строки — откуда взять кадр (предложение или ТС парковки); в разметку не идёт. */
        public ?Model $car = null,
        /** Номер убытка, VIN или номер предложения совпал целиком — кандидат в «Лучшее совпадение» (`Results::top`). */
        public bool $exact = false,
    ) {}
}
