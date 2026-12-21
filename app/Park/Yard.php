<?php

namespace App\Park;

use App\Cars\Settlement;
use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'address', 'settlement_id', 'capacity', 'is_active', 'notes', 'rows', 'lat', 'lng'])]
class Yard extends Model
{
    use FastAttributes;

    protected $table = 'park_yards';

    /** Управляющий с городом видит только парковки своего города (`City`); перевод в другой город берёт их без области. */
    protected static function booted(): void
    {
        static::addGlobalScope(City::SCOPE, fn (Builder $q) => ($city = City::viewing()) ? $q->where($q->getModel()->qualifyColumn('settlement_id'), $city) : null);
    }

    protected function casts(): array
    {
        return ['is_active' => 'bool', 'capacity' => 'int', 'rows' => 'array', 'lat' => 'float', 'lng' => 'float'];
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class);
    }

    /**
     * Парковка для людей не из парковки — городом, название в скобках: «Москва (1 мая)» (21.12.2026, владелец: «лучше не саму
     * парковку указывать, а сам город — Москва или Питер, так понятнее; люди не понимают, что значит „1 мая“»). Города нет —
     * название. Экраны park.xcar пишут название, как было.
     */
    public function label(): string
    {
        return ($city = $this->settlement?->name) ? $city.' ('.$this->name.')' : $this->name;
    }

    /**
     * Адрес для людей — как в картах (21.12.2026, владелец выбрал): улица и дом, потом город, без кода региона — «ул. Броневая,
     * 6Я, Санкт-Петербург»; без адреса — название парковки.
     */
    public function fullAddress(): string
    {
        return trim(($this->address ?? '').', '.($this->settlement?->name ?? ''), ', ') ?: $this->name;
    }

    /** Адрес в документах (реестр к акту, акт передачи): как было — город, потом улица. */
    public function docAddress(): string
    {
        return trim(($this->settlement?->title() ?? '').', '.($this->address ?? ''), ', ') ?: $this->name;
    }

    /** Ссылка на карту — покупателю, который едет забирать ТС. */
    public function mapUrl(): string
    {
        return 'https://yandex.ru/maps/?text='.rawurlencode($this->fullAddress());
    }

    /**
     * «Маршрут в картах» (21.12.2026): приложение выбирает человек. Есть точка (`lat`, `lng`) — маршрут к ней, иначе поиск
     * по адресу: ссылки обычные, телефон сам открывает приложение, если оно стоит, иначе сайт карт.
     *
     * @return array<string, string>
     */
    public function routes(): array
    {
        $q = rawurlencode($this->fullAddress());
        $point = $this->lat !== null && $this->lng !== null ? ((float) $this->lat).','.((float) $this->lng) : null;

        return [
            'Яндекс Карты' => $point ? 'https://yandex.ru/maps/?rtext=~'.$point.'&rtt=auto' : 'https://yandex.ru/maps/?text='.$q,
            '2ГИС' => $point ? 'https://2gis.ru/routeSearch/rsType/car/to/'.((float) $this->lng).','.((float) $this->lat) : 'https://2gis.ru/search/'.$q,
            'Google Карты' => 'https://www.google.com/maps/dir/?api=1&destination='.($point ?? $q),
            'Apple Карты' => 'https://maps.apple.com/?daddr='.($point ?? $q),
        ];
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class, 'yard_id');
    }

    public function storedVehicles(): HasMany
    {
        return $this->vehicles()->where('state', VehicleState::Stored);
    }

    /** Ряды схемы в полном виде (`Plan::rows`): координаты, размер мест, убранные номера. @return list<array> */
    public function plan(): array
    {
        return Plan::rows($this->rows);
    }

    /** Ревизия схемы: редактор сохраняет поверх той, что открыл, иначе — «Схему поменяли». */
    public function planRev(): string
    {
        return substr(md5(json_encode($this->plan())), 0, 12);
    }

    /** Все места по рядам: «A-1»…«A-20», убранные — мимо. Без рядов — пусто, место пишется свободным текстом. @return list<string> */
    public function spots(): array
    {
        return array_merge([], ...array_map(fn (array $row) => array_values(Plan::codes($row)), $this->plan()));
    }

    /** @return array<string, int> место → id ТС, которая на нём стоит */
    public function occupied(): array
    {
        return $this->storedVehicles()->whereNotNull('spot')->pluck('id', 'spot')->all();
    }

    /** @return list<string> */
    public function freeSpots(): array
    {
        return array_values(array_diff($this->spots(), array_keys($this->occupied())));
    }
}
