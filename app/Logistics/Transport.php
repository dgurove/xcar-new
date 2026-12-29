<?php

namespace App\Logistics;

use App\Billing\Invoice;
use App\Cars\Car;
use App\Cars\Category;
use App\Cars\Region;
use App\Cars\Settlement;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Park\City;
use App\Park\Pass;
use App\Park\Vehicle;
use App\Park\Yard;
use App\Search\CarWords;
use App\Search\Term;
use App\Support\Ago;
use App\Support\FastAttributes;
use App\Support\Phone;
use App\Support\Plural;
use App\Support\ShowMemo;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Вывоз машины — задача Logistics XCAR (17.10.2026, владелец: «логистика — полноценный этап сделки»). Совкомбанк обязывает
 * нас вывозить каждую машину по его заявке, поэтому задача встаёт вместе с предложением из письма (`OpenPickup`); у
 * остальных вендоров — «Вывезти» в CRM, у гаража — сама. Кто вывозит, решает админ (`AssignExecutor`): логист (Татьяна,
 * регионы — она назначает своего исполнителя, вводит расстояние и цену), менеджер сделки или наши люди. Исполнитель
 * созванивается с владельцем («Созвонились»: дата, место, детали), без печати ждёт документы СДЭКом (трек вводит
 * модератор), «Забрал» — фото, ключи, куда везёт, «Привёз». CRM и xcar.ru читают ту же задачу: где машина
 * (`offers.car_place`), можно ли выставлять счёт Совкомбанка, шаг получения сделки.
 *
 * Перевод ТС между парковками (`TransportKind::Move`) — та же строка без созвона и документов. Машина — одна запись
 * (`Cars\Car`): кадры с вывоза лежат у неё (`stage = pickup`, скрыты с витрины, пока админ не откроет).
 *
 * Заявка логиста (`origin = order`, 18.10.2026, владелец: «ей нужно удобно создавать заявки на вывоз от других, не только
 * от xcar»): вывоз от её заказчика (`client`), машина — запись `Car` без продажи и хранения; видят только она и её
 * исполнитель (`scopeVisibleTo`), XCAR ей за неё не должен — деньги свои: цена заказчику и исполнителю, отметки оплаты.
 */
#[Fillable(['car_id', 'origin', 'kind', 'channel', 'executor_id', 'logist_id', 'from_address', 'pickup_at',
    'pickup_place', 'call_note', 'call_attempts', 'docs_by_cdek', 'docs_track', 'docs_sent_at', 'docs_sent_by', 'docs_received_at', 'to_address',
    'destination', 'reach', 'to_yard_id', 'depot_id', 'from_depot_id', 'previous_id', 'route_id', 'seq', 'current', 'pickup_note', 'cost', 'distance_km', 'state', 'invoice_id', 'garage_cost_id', 'created_by', 'assigned_at',
    'agreed_at', 'picked_at', 'delivered_at', 'cancelled_at', 'cancel_reason', 'late_noticed_at', 'region_id', 'nudged_at',
    'client_id', 'client_price', 'client_paid_at', 'executor_cost', 'executor_paid_at', 'from_contact', 'from_phone', 'to_contact',
    'to_phone', 'comment', 'trip_code', 'undecided', 'supplier_wrote_at', 'supplier_wrote_message_id'])]
class Transport extends Model
{
    use FastAttributes;

    /** Шаг сменился — напоминание по нему снова возможно (`logistics:tick`). */
    private const STEP = ['state', 'executor_id', 'logist_id', 'agreed_at'];

    protected static function booted(): void
    {
        // Маршрут (`Logistics\Route`): новая задача — первый отрезок своего маршрута, если её не вставили в чужой.
        static::created(function (self $t) {
            if (! $t->route_id) {
                $t->forceFill(['route_id' => $t->id, 'seq' => 1, 'current' => true])->saveQuietly();
            }
        });
        static::saving(function (self $t) {
            if (! $t->exists || $t->isDirty(['car_id', 'origin', 'from_address'])) {
                $t->region_id = $t->regionFor();
            }
            // «Не определено» (21.10.2026) — только пока никого не назначили: любой выбор метку снимает.
            if ($t->undecided && ($t->channel || $t->state !== TransportState::New)) {
                $t->undecided = false;
            }
            if ($t->exists && $t->isDirty(self::STEP) && ! $t->isDirty('nudged_at')) {
                $t->nudged_at = null;
            }
            // Страница исполнителя по ссылке (`/trip/{code}`, 18.10.2026): своя у каждого исполнителя задачи — сменили
            // исполнителя, прежняя ссылка гаснет; отменили задачу — тоже.
            // Отрезок, до которого не дошла очередь (`Planned`), ссылки не имеет: исполнитель видит его только в свой ход.
            if (in_array($t->state, [TransportState::Cancelled, TransportState::Planned], true)) {
                $t->trip_code = null;
            } elseif ($t->isDirty('executor_id') || ($t->executor_id && ! $t->trip_code)) {
                $t->trip_code = $t->executor_id ? Pass::freshCode() : null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'kind' => TransportKind::class,
            'channel' => Channel::class,
            'state' => TransportState::class,
            'destination' => Point::class,
            'reach' => Reach::class,
            'current' => 'bool',
            'undecided' => 'bool',
            'seq' => 'int',
            'cost' => 'decimal:2',
            'client_price' => 'decimal:2',
            'executor_cost' => 'decimal:2',
            'client_paid_at' => 'datetime',
            'executor_paid_at' => 'datetime',
            'distance_km' => 'int',
            'docs_by_cdek' => 'bool',
            'call_attempts' => 'array',
            'pickup_at' => 'datetime',
            'docs_sent_at' => 'datetime',
            'docs_received_at' => 'datetime',
            'assigned_at' => 'datetime',
            'agreed_at' => 'datetime',
            'picked_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'nudged_at' => 'datetime',
            // Письма поставщику о вывозе (`PickupLetters`): когда сообщили дату, какую, когда ушёл акт.
            'supplier_told_at' => 'datetime',
            'supplier_told_for' => 'datetime',
            'supplier_act_at' => 'datetime',
            'supplier_told_message_id' => 'int',
            'supplier_act_message_id' => 'int',
            // Поставщик написал по вывозу (`PickupMail`): когда и каким письмом.
            'supplier_wrote_at' => 'datetime',
            'supplier_wrote_message_id' => 'int',
        ];
    }

    /** Письмо поставщика о вывозе, что ждёт разбора (`PickupMail`). */
    public function supplierLetter(): BelongsTo
    {
        return $this->belongsTo(\App\Mail\Message::class, 'supplier_wrote_message_id');
    }

    /** Шаги, на которых письмо поставщика о вывозе — наше дело: машину ещё не забрали. */
    public const WROTE_STATES = [TransportState::New, TransportState::Logist, TransportState::Assigned, TransportState::Agreed];

    /** Поставщик написал о вывозе, а мы не разобрали (дело «Поставщик написал»). */
    public function supplierWrote(): bool
    {
        return $this->supplier_wrote_at !== null && in_array($this->state, self::WROTE_STATES, true);
    }

    /** То же условием SQL. */
    public function scopeSupplierWrote(Builder $q): Builder
    {
        return $q->whereNotNull('transports.supplier_wrote_at')->whereIn('transports.state', array_map(fn ($s) => $s->value, self::WROTE_STATES));
    }

    /** Машина задачи. */
    public function car(): BelongsTo
    {
        return $this->belongsTo(Car::class);
    }

    /** Задачу завела продажа (вывоз CRM), а не парковка (перевод между парковками) и не логист (своя заявка). */
    public function forSale(): bool
    {
        return $this->origin === 'sale';
    }

    /** Заявка логиста от его заказчика — не XCAR. */
    public function isOrder(): bool
    {
        return $this->origin === 'order';
    }

    /** Заказчик заявки логиста. */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function isPickup(): bool
    {
        return $this->kind !== TransportKind::Move;
    }

    /** Продажа, что заказала вывоз: её шаг получения, «забирать рано», расход гаража. У перевода парковки — нет. */
    public function saleOffer(): ?Offer
    {
        return $this->forSale() ? $this->offer : null;
    }

    /** ТС парковки, что заказала перевод: её парковка в точке B и оплаты парковки. У вывоза продажи — нет. */
    public function parkVehicle(): ?Vehicle
    {
        return $this->forSale() ? null : $this->vehicle;
    }

    /** Через что задачу видно людям: та дорожка, что её заказала, иначе другая (название, ссылка). У заявки логиста — нет. */
    public function lane(): Offer|Vehicle|null
    {
        return match ($this->origin) {
            'order' => null,
            'park' => $this->vehicle ?? $this->offer,
            default => $this->offer ?? $this->vehicle,
        };
    }

    /** Продажа машины в CRM. */
    public function offer(): HasOne
    {
        return $this->hasOne(Offer::class, 'car_id', 'car_id')->withoutGlobalScopes();
    }

    /** ТС парковки — любого города: логистике город управляющего (`Park\City`) не указ. */
    public function vehicle(): HasOne
    {
        return $this->hasOne(Vehicle::class, 'car_id', 'car_id')->withoutGlobalScope(City::SCOPE);
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executor_id');
    }

    /** Логист, через которого идёт задача (ветка «Логист»): назначает своего исполнителя и цену. */
    public function logist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'logist_id');
    }

    public function docsSender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'docs_sent_by');
    }

    /** Стоянка логиста, куда везёт этот отрезок (`Point::Depot`). */
    public function depot(): BelongsTo
    {
        return $this->belongsTo(Depot::class);
    }

    /** Стоянка, откуда забирают на этом отрезке (второй и дальше). */
    public function fromDepot(): BelongsTo
    {
        return $this->belongsTo(Depot::class, 'from_depot_id');
    }

    /** Прошлый отрезок цепочки (привёз на стоянку — завёл этот). */
    public function previousLeg(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_id');
    }

    /** Следующий отрезок маршрута. */
    public function nextLeg(): HasOne
    {
        return $this->hasOne(self::class, 'previous_id');
    }

    /** Отрезки маршрута (`Logistics\Route`) — связью, чтобы список подгружал их одним запросом. */
    public function routeLegs(): HasMany
    {
        return $this->hasMany(self::class, 'route_id', 'route_id')->orderBy('seq');
    }

    /**
     * Все отрезки маршрута этой машины от первого до последнего (стоянки логиста между ними). Один отрезок — он сам.
     *
     * @return Collection<int, self>
     */
    public function chain(): Collection
    {
        return $this->relationLoaded('routeLegs') ? $this->routeLegs : Route::legs($this);
    }

    public function toYard(): BelongsTo
    {
        return $this->belongsTo(Yard::class, 'to_yard_id')->withoutGlobalScope(City::SCOPE);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** Регион машины — чип «Регион» списка и подпись окна «Кто вывозит» (`regionFor` ставит при сохранении). */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * Регион по машине: у продажи — регион её города, иначе названный в адресе осмотра или вывоза; у ТС парковки — регион
     * её города. Правило по региону не решает, кто вывозит (решает админ), — только сужает список.
     */
    public function regionFor(): ?int
    {
        $lane = $this->lane();
        if ($lane instanceof Offer) {
            return Region::of($lane->settlement_id, $lane->inspection_address ?? $this->from_address);
        }
        $city = $lane?->city_id ? Settlement::whereKey($lane->city_id)->value('region_id') : null;

        return $city ?? Region::inText($this->from_address)?->id;
    }

    /**
     * Город или адрес дорожки поменялся — регион задач машины вслед: продажа (`Offer::saved`, город, адрес осмотра), ТС
     * парковки (`Vehicle::saved`, город). Дорожки задача читает заново из базы: сохранённое уже там.
     */
    public static function syncRegion(Offer|Vehicle $lane): void
    {
        self::open()->where('car_id', $lane->car_id)->get()
            ->each(fn (self $t) => ($region = $t->regionFor()) !== $t->region_id ? $t->forceFill(['region_id' => $region])->saveQuietly() : null);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Тип ТС машины — иконкой перед названием, как в таблицах CRM. */
    public function category(): ?Category
    {
        return $this->car?->category;
    }

    public function title(): string
    {
        return $this->lane()?->titleWithYear() ?? ($this->car?->titleWithYear() ?: 'ТС');
    }

    /** Владелец — страхователь машины (одна запись `Cars\Car`: правят в CRM, письмо дописывает — здесь то же). */
    public function ownerName(): ?string
    {
        return $this->from_contact ?? $this->car?->insured_name;
    }

    public function ownerPhone(): ?string
    {
        return $this->from_phone ?? $this->car?->insured_phone;
    }

    /** Второй телефон владельца (19.10.2026) — у вывоза от владельца машины; у заявки логиста контакт на месте свой. */
    public function ownerPhone2(): ?string
    {
        $phone = $this->from_phone ? null : Phone::normalize($this->car?->insured_phone2);

        return $phone && $phone !== Phone::normalize($this->ownerPhone()) ? $phone : null;
    }

    /** Откуда забирать: у вывоза — адрес осмотра предложения (его правят в CRM), у перевода — свой адрес. */
    public function fromAddress(): ?string
    {
        return $this->from_address ?? $this->saleOffer()?->inspection_address;
    }

    /** Город машины — по предложению («Серпухов, 50» — с номером региона), у ТС парковки — её город. */
    public function city(): ?string
    {
        $lane = $this->lane();

        return $lane instanceof Offer ? $lane->settlement?->title() : ($lane?->city_id ? City::name($lane->city_id) : null);
    }

    /** Вендор задачи — логотип с номером убытка в таблице: у продажи — её, у перевода парковки — вендор ТС. */
    public function vendorId(): ?int
    {
        return $this->forSale() ? $this->offer?->vendor_id : $this->vehicle?->vendor_id;
    }

    /**
     * Кто сейчас ведёт вывоз — фразой: «вывозит Иван С.»; исполнителя ещё нет — «у логиста Татьяна Л.» (логист
     * распределяет, а не везёт — его именем исполнителя не называем); никого — null.
     */
    public function carrier(): ?string
    {
        return match (true) {
            $this->channel === Channel::Auction => 'забрал аукцион',
            (bool) $this->executor => 'вывозит '.$this->executor->shortName(),
            (bool) $this->logist => 'у логиста '.$this->logist->shortName(),
            default => null,
        };
    }

    /** История задачи (`TransportEvent`), по порядку. */
    public function events(): HasMany
    {
        return $this->hasMany(TransportEvent::class)->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->state->isOpen();
    }

    /**
     * Машину уже забрали у владельца (20.10.2026): этот отрезок «Забрал» или он не первый в маршруте — до него её уже везли
     * на стоянку. Кто вывозит и откуда — менять поздно.
     */
    public function taken(): bool
    {
        return $this->state->picked() || ($this->seq ?? 1) > 1;
    }

    /** Документы едут СДЭКом и ещё не дошли до исполнителя. */
    public function awaitsDocs(): bool
    {
        return $this->docs_by_cdek && $this->docs_received_at === null;
    }

    /** День вывоза прошёл целиком, а «Забрал» нет — красным у админа и исполнителя (в сам день — нет: забирают когда угодно). */
    public function isLate(): bool
    {
        return $this->state === TransportState::Agreed && $this->pickup_at !== null && $this->pickup_at->copy()->endOfDay()->isPast();
    }

    /**
     * День вывоза — без времени (прежние записи бывают со временем, его не пишем): «17.11», как все даты (`Ago::day`; до 17.11.2026
     * «17 ноя» рядом с «17.11» той же строки). format — свой вид для текстов водителю («17 ноября»).
     */
    public function pickupDay(?string $format = null): ?string
    {
        return $this->pickup_at ? ($format ? $this->pickup_at->translatedFormat($format) : Ago::day($this->pickup_at)) : null;
    }

    /** Сколько раз не дозвонились. */
    public function missedCalls(): int
    {
        return count($this->call_attempts ?? []);
    }

    /**
     * Куда везёт словом: «В гараж Бородину», «К нам», «Краснопутиловская», адрес. named=false — без имени менеджера («В гараж»,
     * «Менеджеру»): окно машины CRM, где он уже назван в шапке (12.11.2026).
     */
    public function destinationLabel(bool $named = true): ?string
    {
        return match ($this->destination) {
            Point::Keeper => self::keeperLabel($this->saleOffer(), $named) ?? Point::Keeper->label(),
            Point::Yard => ($this->toYard ? 'Парковка '.$this->toYard->name : null) ?? $this->to_address,
            Point::Other => $this->to_address,
            Point::Ours => trim(Point::Ours->label().($this->to_address ? ', '.$this->to_address : '')),
            Point::Depot => $this->depot?->label() ?? Point::Depot->label(),
            null => $this->to_address,
        };
    }

    /** Город, куда везут (парковка или стоянка): подсказка «Город продажи» (`x-offer.sale-city`, 14.11.2026). */
    public function toSettlementId(): ?int
    {
        return match ($this->destination) {
            Point::Yard => $this->toYard?->settlement_id,
            Point::Depot => $this->depot?->settlement_id,
            default => null,
        };
    }

    /**
     * Куда везти — одной фразой для карточки, строки, страницы исполнителя и текста «Отправить» (18.10.2026: три места
     * считали по-своему): выбранная точка; у старой задачи сделки без точки — её менеджер; иначе null — «пока неизвестно»
     * (выбрали в окне назначения: тогда `reach` уже стоит, и менеджера за точку не выдаём).
     */
    public function routeLabel(bool $named = true): ?string
    {
        return $this->destinationLabel($named) ?? ($this->reach === null && $this->forSale() ? self::keeperLabel($this->saleOffer(), $named) : null);
    }

    /** Точка «к менеджеру»: гаражная — «В гараж Бородин Ф.», машина его покупателю — «Менеджеру Бородин Ф.»; named=false — без имени. */
    public static function keeperLabel(?Offer $offer, bool $named = true): ?string
    {
        $keeper = $offer ? Choices::managerOf($offer) : null;
        if (! $keeper) {
            return null;
        }
        $garage = $offer->relationLoaded('garageCar') ? $offer->garageCar !== null : $offer->garageCar()->exists();

        return ($garage ? 'В гараж' : 'Менеджеру').($named ? ' '.$keeper->shortName() : '');
    }

    /**
     * Что дальше — словом для строки и бейджа: решать админу, ждём логиста, позвонить владельцу, ждём документы,
     * дата вывоза, везут, привёз.
     */
    public function next(): string
    {
        return match (true) {
            $this->channel === Channel::Auction => 'забрал аукцион',
            // Слова — как сказал бы человек, без склейки и внутренних названий (17.11.2026, владелец: «очень непонятные статусы»).
            $this->state === TransportState::New && $this->undecided => 'не решили, кто вывозит',
            $this->state === TransportState::New => 'выбрать исполнителя',
            $this->state === TransportState::Logist && $this->from_depot_id => 'на стоянке '.($this->fromDepot?->name ?? 'логиста'),
            $this->state === TransportState::Logist => 'логист ищет исполнителя',
            $this->state === TransportState::Assigned && $this->isSelfPickup() => 'забирает сам',
            $this->state === TransportState::Assigned && $this->isPickup() => 'позвонить владельцу',
            $this->state === TransportState::Assigned => 'забрать',
            $this->state === TransportState::Agreed && $this->awaitsDocs() && $this->docs_sent_at === null => 'ждёт отправки документов',
            $this->state === TransportState::Agreed && $this->awaitsDocs() => 'документы в пути',
            $this->state === TransportState::Agreed && $this->pickup_at => 'вывоз '.$this->pickupDay(),
            $this->state === TransportState::Agreed => 'забрать',
            $this->state === TransportState::Planned => 'после прошлого отрезка',
            $this->state === TransportState::Moving => 'в пути',
            $this->state === TransportState::Delivered => 'привезли',
            default => mb_strtolower($this->state->label()),
        };
    }

    /**
     * Ход задачи лесенкой — одной для логистики и карточки «Вывоз» в CRM: кто вывозит, созвон, документы (если СДЭКом),
     * вывоз, привёз. Шаг: заголовок, состояние (`done` | `current` | `later`), когда, подсказка.
     *
     * @return list<array{key: string, title: string, status: string, at: ?Carbon, hint: ?string}>
     */
    public function steps(): array
    {
        $s = $this->state;
        // Покупатель аукциона забрал сам (`AuctionPickup`) — один шаг, ни исполнителя, ни созвона.
        if ($this->channel === Channel::Auction) {
            return [['key' => 'picked', 'title' => 'Забрал аукцион', 'status' => 'done', 'at' => $this->picked_at, 'hint' => null]];
        }
        $cancelled = $s === TransportState::Cancelled;
        $status = fn (bool $done, bool $current) => $done ? 'done' : ($current && ! $cancelled ? 'current' : 'later');
        $steps = [];
        $assigned = $this->executor_id !== null;
        // «Уже вывезли» задним числом без исполнителя (`Backdate`) — шаг позади, кто вёз, не знаем.
        $unknown = ! $assigned && $s->picked() && $this->channel !== Channel::Logist;
        // Логист и исполнитель — разные люди и разные шаги (18.10.2026): логист распределяет, исполнитель едет.
        if ($this->channel === Channel::Logist && $this->logist) {
            // Цена логисту — не всем (исполнитель её не видит): её строка в карточке, у ведущих и самого логиста.
            $steps[] = ['key' => 'logist', 'title' => 'Логист '.$this->logist->shortName(), 'status' => 'done', 'at' => null, 'hint' => null];
        }
        $steps[] = ['key' => 'executor', 'title' => match (true) {
            $assigned => 'Исполнитель '.($this->executor?->shortName() ?? ''),
            $unknown => 'Исполнитель не указан',
            $s === TransportState::New => 'Кто вывозит',
            default => 'Исполнитель',
        }, 'status' => $status($assigned || $s->picked(), ! $assigned && ! $s->picked()), 'at' => $this->assigned_at,
            'hint' => match (true) {
                ! $assigned && $s === TransportState::New => $this->undecided ? 'не определено' : 'выбрать исполнителя',
                ! $assigned && $s === TransportState::Logist => 'назначает логист',
                default => null,
            }];
        // Менеджер забирает сам — созвона и документов у логистики нет: «Автомобиль забрал» он жмёт в своей сделке.
        if ($this->isPickup() && ! $this->isSelfPickup()) {
            $agreed = $this->agreed_at !== null;
            // Забрали — созвон и документы уже позади, даже если их не отмечали (задачи до 17.10.2026, админ за исполнителя).
            $steps[] = ['key' => 'call', 'title' => $agreed || $s->picked() ? 'Созвонились' : 'Созвон с владельцем', 'status' => $status($agreed || $s->picked(), $assigned && ! $agreed),
                'at' => $this->agreed_at,
                'hint' => $agreed ? implode(', ', array_filter([$this->pickup_at ? 'вывоз '.$this->pickupDay() : null, $this->pickup_place]))
                    : ($this->missedCalls() ? 'не дозвонились '.$this->missedCalls().' '.Plural::of($this->missedCalls(), ['раз', 'раза', 'раз']) : null)];
            if ($this->docs_by_cdek) {
                $got = $this->docs_received_at !== null;
                $steps[] = ['key' => 'docs', 'title' => $got ? 'Документы получены' : ($this->docs_sent_at ? 'Документы в пути' : 'Документы СДЭКом'),
                    'status' => $status($got || $s->picked(), $assigned && ! $got), 'at' => $this->docs_received_at ?? $this->docs_sent_at,
                    'hint' => $this->docs_track ? 'трек '.$this->docs_track : ($assigned && ! $got ? 'ждём отправки' : null)];
            }
        }
        $keys = $this->car?->keys_count;
        // Забирать рано (Альфа — после оплаты, Каркаде — до согласия поставщика): у шага «Забрать» словом, а не голой кнопкой.
        $hold = $s->picked() ? null : $this->saleOffer()?->deal?->pickupHold();
        // Менеджер везёт к себе сам: его «Автомобиль забрал» и есть «привёз» (`SelfPickup`) — один шаг, без «Привёз».
        if ($this->isSelfPickup()) {
            $steps[0]['title'] = $assigned ? 'Забирает '.($this->executor?->shortName() ?? 'менеджер') : $steps[0]['title'];
            $steps[] = ['key' => 'picked', 'title' => $s->picked() ? 'Забрал' : 'Забрать', 'status' => $status($s->picked(), $s === TransportState::Assigned),
                'at' => $this->delivered_at ?? $this->picked_at, 'hint' => $hold];

            return self::oneCurrent($steps);
        }
        $steps[] = ['key' => 'picked', 'title' => $s->picked() ? 'Вывезена' : 'Забрать', 'status' => $status($s->picked(), in_array($s, [TransportState::Agreed], true) || ($s === TransportState::Assigned && ! $this->isPickup())),
            'at' => $this->picked_at,
            'hint' => $s->picked() ? implode(', ', array_filter([$keys === null ? null : $keys.' '.Plural::of($keys, ['ключ', 'ключа', 'ключей']), $this->destinationLabel()])) : $hold];
        $steps[] = ['key' => 'delivered', 'title' => 'Привёз', 'status' => $status($s === TransportState::Delivered, $s === TransportState::Moving), 'at' => $this->delivered_at,
            'hint' => $s === TransportState::Delivered || $s === TransportState::Moving ? $this->destinationLabel() : null];

        return self::oneCurrent($steps);
    }

    /**
     * Текущий шаг — один (18.10.2026: созвон и документы горели оба): первый незавершённый; остальные незавершённые —
     * впереди. Шаги, что идут параллельно (документы, пока ждём созвона), видны своей подсказкой.
     */
    private static function oneCurrent(array $steps): array
    {
        $seen = false;
        foreach ($steps as &$step) {
            if ($step['status'] === 'current') {
                $step['status'] = $seen ? 'later' : 'current';
                $seen = true;
            }
        }

        return $steps;
    }

    /** Кадры с вывоза — у машины (`stage = pickup`, свойство `transport`); `at` — «Забрал» или «Привёз». */
    public function photos(?string $at = null): Collection
    {
        if (! $this->car) {
            return collect();
        }

        return $this->car->getMedia('photos')
            ->filter(fn (Media $m) => (int) $m->getCustomProperty('transport') === $this->id && ($at === null || $m->getCustomProperty('at') === $at))
            ->values();
    }

    /**
     * Почему этот человек пока не может нажать «Забрал»: не созвонились, документы не дошли, у продажи рано (Альфа до
     * оплаты, Каркаде до согласия поставщика — `Deal::pickupHold`). Админ отмечает за исполнителя и мимо этого. null — можно.
     */
    public function pickupBlocker(User $by): ?string
    {
        if ($by->leadsLogistics() || ! in_array($this->state, [TransportState::Assigned, TransportState::Agreed], true)) {
            return null;
        }
        if ($this->isPickup() && $this->state === TransportState::Assigned) {
            return 'Сначала нужно созвониться с владельцем';
        }
        if ($this->awaitsDocs()) {
            return $this->docs_sent_at ? 'Нужно отметить, что документы получены' : 'Ждём, когда отправим документы';
        }
        $hold = $this->saleOffer()?->deal?->pickupHold();

        return match ($hold) {
            null => null,
            Deal::HOLD_PAY => 'Забирать после оплаты',
            default => 'Ждём согласия поставщика',
        };
    }

    /** Страница задачи для исполнителя без входа: адрес, контакт, «Созвонились», «Забрал», «Привёз». */
    public function tripUrl(): ?string
    {
        return $this->trip_code ? Surface::Logistics->url('/trip/'.$this->trip_code) : null;
    }

    /** Ведёт ли человек эту задачу как исполнитель. */
    public function isExecutedBy(User $user): bool
    {
        return $this->executor_id === $user->id;
    }

    /** Логист этой задачи — ведёт её, пока не назначит (и после: следит за своими исполнителями). */
    public function hasLogist(User $user): bool
    {
        return $this->logist_id === $user->id;
    }

    /** Действует ли человек по задаче: исполнитель, её логист или тот, кто ведёт логистику (админ, модератор). */
    public function isHandledBy(User $user): bool
    {
        // Заявку логиста от своего заказчика ведущие не ведут: её видят только он и исполнитель.
        return ($user->leadsLogistics() && ! $this->isOrder()) || $this->isExecutedBy($user) || $this->hasLogist($user);
    }

    /**
     * Кто что видит: ведущие логистику (админ, модераторы — 18.10.2026) — всё, кроме заявок логиста от его заказчиков
     * (владелец 18.10.2026: «только она»); логист — свои (через него, заявки тоже) и задачи своих исполнителей; остальные —
     * назначенные им.
     */
    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        // Ведущим — и вывоз, что забирает менеджер сделки (19.10.2026, владелец: «в логистике хотят видеть все вывозы»):
        // его можно снять или сменить. Логисту и исполнителю — по-прежнему только логистика.
        if ($user->leadsLogistics()) {
            return $q->where(fn ($w) => $w->where('transports.origin', '!=', 'order')->orWhere('logist_id', $user->id));
        }

        // Исполнитель не видит свой отрезок, пока до него не дошла очередь (20.10.2026, владелец: «только когда его ход»).
        return $q->inLogistics()->where(fn ($w) => $w->where(fn ($e) => $e->where('executor_id', $user->id)->where('transports.state', '!=', TransportState::Planned->value))
            ->when($user->isLogist(), fn ($w) => $w->orWhere('logist_id', $user->id)
                ->orWhereIn('executor_id', User::where('logist_id', $user->id)->select('id'))));
    }

    /**
     * Задачи логистики — без тех, что забирает менеджер сделки сам (17.10.2026, владелец: «если менеджер сам забирает, в
     * логистике не надо отображать»; с 19.10.2026 ведущие их видят — `scopeVisibleTo`, а сроки и напоминания по-прежнему
     * только логистике): он отмечает «Автомобиль забрал» в своей сделке (`SelfPickup`), а попросит — задача
     * уходит «Без исполнителя» (`RequestPickup`).
     */
    public function scopeInLogistics(Builder $q): Builder
    {
        // Держатель — исполнитель вывоза (21.10.2026): свою машину он везёт задачей логистики (`isSelfPickup`).
        return $q->where(fn ($w) => $w->whereNull('channel')->orWhere('channel', '!=', Channel::Manager->value)
            ->orWhereIn('executor_id', User::withRole(Role::Contractor)->select('id')));
    }

    /**
     * «Сам» вне логистики: менеджер сделки или держатель гаража везёт свою машину и отмечает «Автомобиль забрал» у себя
     * (`SelfPickup`). Держатель с ролью «Исполнитель вывоза» (21.10.2026, владелец: покупатель с гаражом сам вывозит, «в
     * логистике он ещё как исполнитель должен быть») — тот же канал, но задача логистики: созвон, «Забрал» с фото по ссылке
     * `/trip`, поручение ему, видна в таблице. Привезёт к себе — «Забрал» и есть «привёз» (`PickUp`, `Point::Keeper`).
     */
    public function isSelfPickup(): bool
    {
        return $this->channel === Channel::Manager && ! $this->executor?->isContractor();
    }

    /**
     * Строки таблицы «Вывоз» — строка на машину (20.10.2026): ведущим и логисту — текущий отрезок каждого маршрута;
     * исполнителю — свои начатые отрезки, по одному на маршрут (последний).
     */
    public function scopeListed(Builder $q, User $user): Builder
    {
        $q->visibleTo($user);
        if ($user->leadsLogistics() || $user->isLogist()) {
            return $q->where('transports.current', true);
        }

        return $q->whereNotExists(fn ($e) => $e->from('transports as later')->whereColumn('later.route_id', 'transports.route_id')
            ->whereColumn('later.seq', '>', 'transports.seq')->where('later.executor_id', $user->id)->where('later.state', '!=', TransportState::Planned->value));
    }

    /** Впереди в маршруте есть отрезок без исполнителя (`Planned`): логисту ещё назначать. */
    public const AHEAD_UNASSIGNED_SQL = "exists (select 1 from transports ahead where ahead.route_id = transports.route_id and ahead.seq > transports.seq
        and ahead.state = 'planned' and ahead.executor_id is null)";

    /** Сделку (`d`, вендор `v`) пора вывозить: поставщик согласовал и забирать можно (`Deal::awaitsSupplier`, `Deal::pickupHold`). */
    public const DEAL_DUE_SQL = "((d.agreed_at is not null or v.deal_format = 'commission' or d.via is not null)
        and (not coalesce(v.pay_before_pickup, false) or d.prepaid_at is not null
            or not exists (select 1 from workflows w where w.vendor_id = v.id and w.track = 'sale' and w.is_active)))";

    /** Вывозить рано: сделка идёт, а поставщик ещё не согласовал или не подтвердил оплату. Кто обязывает вывозить каждую — никогда не рано. */
    public const EARLY_SQL = "(transports.kind = 'pickup' and transports.state in ('new', 'logist', 'assigned', 'agreed')
        and exists (select 1 from offers po join vendors v on v.id = po.vendor_id join deals d on d.offer_id = po.id and d.closed_at is null and not d.parallel
            where po.car_id = transports.car_id and po.state not in ('archived', 'cancelled') and not coalesce(v.pickup_on_arrival, false)
                and not ".self::DEAL_DUE_SQL.'))';

    public function scopeEarly(Builder $q, bool $early = true): Builder
    {
        return $q->whereRaw(($early ? '' : 'not ').self::EARLY_SQL);
    }

    /**
     * Вкладка списка логистики: без исполнителя, у логиста (и маршрут, где впереди отрезок без исполнителя), в работе, в
     * пути, готово; иначе — все. `$split` (ведущим) — ранние вывозы своей вкладкой `early` «Ждут поставщика», а не среди тех, что пора
     * везти (24.12.2026, Lada Vesta: из 173 «Без исполнителя» забирать можно было 26); поставщик согласовал — машина сама в рабочей.
     */
    public function scopeStep(Builder $q, string $step, bool $split = false): Builder
    {
        if ($split && in_array($step, ['new', 'logist', 'work'], true)) {
            $q->early(false);
        }

        return match ($step) {
            'mail' => $q->supplierWrote(),
            'new' => $q->where('state', TransportState::New),
            'logist' => $q->where(fn ($w) => $w->where('state', TransportState::Logist)
                ->orWhere(fn ($a) => $a->where('channel', Channel::Logist->value)->whereIn('state', TransportState::OPEN)->whereRaw(self::AHEAD_UNASSIGNED_SQL))),
            'work' => $q->whereIn('state', [TransportState::Assigned, TransportState::Agreed]),
            'early' => $q->early(),
            'moving' => $q->where('state', TransportState::Moving),
            'done' => $q->where('state', TransportState::Delivered),
            default => $q,
        };
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('state', TransportState::OPEN);
    }

    /** Чей ход у человека: ведущим — без исполнителя (раннее не в счёт), логисту — ждущие его, исполнителю — созвон, вывоз, доставка. */
    public function scopeTurnOf(Builder $q, User $user): Builder
    {
        if ($user->leadsLogistics()) {
            return $q->where('state', TransportState::New)->early(false);
        }

        return $q->where(fn ($w) => $w
            ->when($user->isLogist(), fn ($w) => $w->orWhere(fn ($l) => $l->where('state', TransportState::Logist)->where('logist_id', $user->id)))
            ->orWhere(fn ($e) => $e->where('executor_id', $user->id)->where(fn ($s) => $s
                ->whereIn('state', [TransportState::Assigned, TransportState::Moving])
                ->orWhere(fn ($a) => $a->where('state', TransportState::Agreed)
                    ->where(fn ($d) => $d->where('docs_by_cdek', false)->orWhereNotNull('docs_sent_at'))))));
    }

    /** Документы ждут отправки СДЭКом: исполнитель без печати назначен, трека нет. */
    public function scopeAwaitingDocs(Builder $q): Builder
    {
        return $q->open()->inLogistics()->where('docs_by_cdek', true)->whereNotNull('executor_id')->whereNull('docs_sent_at');
    }

    /**
     * Поиск по машине: марка, модель, VIN, госномер, номер предложения; по адресам, владельцу и треку. `crm` — ведущим
     * логистику ещё номер убытка и телефон (как поиск CRM); внешним исполнителям номера убытка нет.
     */
    public function scopeSearch(Builder $q, string|Term $term, bool $crm = false): Builder
    {
        $t = Term::of($term);
        if ($t->blank()) {
            return $q;
        }
        $like = Term::like($t->raw);

        return $q->where(fn ($w) => $w->whereHas('offer', fn ($o) => $crm ? $o->searchCrm($t) : $o->search($t))
            ->orWhereHas('vehicle', fn ($v) => $v->search($t))
            ->orWhere('from_address', 'ilike', $like)->orWhere('to_address', 'ilike', $like)->orWhere('docs_track', 'ilike', $like)
            ->orWhereHas('car', fn ($c) => $c->where('insured_name', 'ilike', $like)
                ->when($t->phone, fn ($c, $phone) => $c->orWhere('insured_phone', 'like', '%'.$phone.'%')))
            // Заявки логиста: машина без дорожек — по ней самой, заказчику и контактам на месте.
            ->orWhere(fn ($o) => CarWords::apply($o->where('transports.origin', 'order'), $t))
            ->when($t->plate, fn ($w, $p) => $w->orWhereHas('car', fn ($c) => $c->whereRaw(Term::latinSql('cars.plate').' like ?', [Term::like($p)])))
            ->orWhere('from_contact', 'ilike', $like)->orWhere('to_contact', 'ilike', $like)
            ->when($t->phone, fn ($w, $phone) => $w->orWhere('from_phone', 'like', '%'.$phone.'%')->orWhere('to_phone', 'like', '%'.$phone.'%'))
            ->orWhereHas('client', fn ($c) => $c->where('name', 'ilike', $like)));
    }

    /** Дата строки в SQL — порядок «Когда» (то же, что `shownAt`). */
    public const SHOWN_SQL = "(case transports.state when 'delivered' then transports.delivered_at when 'moving' then transports.picked_at
        when 'cancelled' then transports.cancelled_at when 'agreed' then coalesce(transports.pickup_at, transports.agreed_at)
        else coalesce(transports.assigned_at, transports.created_at) end)";

    /** Дата строки словом: сегодня — время, иначе «9 окт, 14:05» (без времени, когда его нет — вывоз назначен днём). */
    public function shownLabel(): string
    {
        $at = $this->shownAt();
        // День вывоза — без времени: забирают в любое время договорённого дня.
        $day = $this->state === TransportState::Agreed && $this->pickup_at;

        // Дата без времени — днём, а не «00:00» сегодня (`Ago::stamp` сегодня пишет только время).
        return match (true) {
            ! $at => '',
            $day || $at->format('H:i') === '00:00' => Ago::day($at),
            default => Ago::stamp($at, time: true),
        };
    }

    /** Дата строки: когда вывоз, иначе когда назначили, забрали, привезли. */
    public function shownAt(): ?Carbon
    {
        return match ($this->state) {
            TransportState::Delivered => $this->delivered_at,
            TransportState::Moving => $this->picked_at,
            TransportState::Cancelled => $this->cancelled_at,
            TransportState::Agreed => $this->pickup_at ?? $this->agreed_at,
            default => $this->assigned_at ?? $this->created_at,
        };
    }

    /**
     * Открытая задача дорожки — одна: вторую не заводим, пока эта не доставлена или не отменена. Вывоз продажи и перевод
     * парковки у одной машины — разные задачи: отмена сделки перевод парковки не трогает.
     */
    public static function openFor(Offer|Vehicle|Car $car): ?self
    {
        $id = $car instanceof Car ? $car->id : $car->car_id;
        $origin = match (true) { $car instanceof Car => null, $car instanceof Offer => 'sale', default => 'park' };

        // На показ — раз на запрос (29.12.2026): окно сделки спрашивало одну и ту же задачу шесть раз.
        return ShowMemo::get("open-trip:{$id}:{$origin}", fn () => self::open()->where('car_id', $id)
            ->when($origin !== null, fn ($q) => $q->where('origin', $origin))->latest('id')->first());
    }
}
