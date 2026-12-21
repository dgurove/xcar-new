<?php

namespace App\Park;

use App\Billing\Actions\ReviseAfterDates;
use App\Billing\Cadence;
use App\Billing\Charge;
use App\Billing\Invoice;
use App\Billing\Party;
use App\Billing\StorageDays;
use App\Cars\DamageZone;
use App\Cars\OnCar;
use App\Cars\Settlement;
use App\Cars\Vin\VinDecoder;
use App\Live\Publisher;
use App\Live\Topics;
use App\Logistics\Transport;
use App\Mail\Extraction\Code;
use App\Mail\Template;
use App\Mail\Thread;
use App\Offers\Flag;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Search\CarWords;
use App\Search\Term;
use App\Support\Nav;
use App\Support\Phone;
use App\Support\Surface;
use App\Users\User;
use App\Vendors\DocRequirement;
use App\Vendors\Vendor;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

#[Fillable(['ref', 'vin', 'brand_id', 'model_id', 'year', 'plate', 'color', 'category', 'oversize', 'vendor_id', 'state', 'yard_id', 'accepted_at', 'released_at', 'damage_zones', 'damage_note', 'notes',
    'contact_name', 'contact_phone', 'flags', 'docs_required', 'value', 'policy_no', 'city_id',
    'cancelled_at', 'cancel_reason', 'spot', 'mileage', 'fuel',
    'owner_party_id', 'contract_kind', 'contract_no', 'contract_at', 'assigned_price', 'storage_rate', 'storage_rate_note', 'storage_total', 'storage_billed_until', 'pts', 'sts', 'body_no', 'chassis_no',
    'sold_at', 'sold_message_id', 'buyer_free_until', 'pickup_name', 'pickup_phone', 'pickup_code', 'dropoff_code', 'buyer_party_id', 'billing_cadence'])]
class Vehicle extends Model
{
    use OnCar;

    protected $table = 'park_vehicles';

    /** Машина (`Cars\Car`): номер убытка, VIN, госномер, марка, фото и документы — у неё. */
    protected $with = ['car'];

    protected static function booted(): void
    {
        // Управляющий с городом видит только ТС своего города (`City`); город ТС — по парковке и вендору.
        static::addGlobalScope(City::SCOPE, fn (Builder $q) => ($city = City::viewing()) ? City::vehicles($q, $city) : null);
        // Сутки хранения (`Billing\StorageDays`) — заново, когда меняется то, от чего они: даты, состояние, площадка, вендор,
        // ставка, своя сумма, срок покупателя, «выставлено по» вне системы (тип, негабарит и стоимость — у машины, `Car::booted`).
        static::saved(function (self $v) {
            if ($v->wasRecentlyCreated || $v->wasChanged(['accepted_at', 'released_at', 'state', 'vendor_id', 'yard_id', 'storage_rate', 'storage_total', 'buyer_free_until', 'storage_billed_until'])) {
                StorageDays::rebuild($v, outside: $v->wasChanged('storage_billed_until'));
            }
            // Плательщик (страхователь, покупатель), вендор — группа документа: сверка отправленных считается заново.
            StorageDays::touch();
        });
        // Даты приёма и выдачи поменялись — отправленный реестр хранения их месяца исправляется сразу (`ReviseAfterDates`, 30.11.2026),
        // после коммита: сутки уже пересобраны. Без человека (консоль, очередь) — нет: исправит «Исправить» руками.
        static::saved(function (self $v) {
            $by = auth()->user();
            if (! $by instanceof User || ! $v->wasChanged(['accepted_at', 'released_at']) && ! ($v->wasRecentlyCreated && $v->accepted_at)) {
                return;
            }
            $changes = [];
            foreach (['accepted', 'released'] as $k) {
                if ($v->wasRecentlyCreated ? $v->{$k.'_at'} : $v->wasChanged($k.'_at')) {
                    $changes[$k] = [$v->wasRecentlyCreated ? null : ($v->getOriginal($k.'_at')), $v->{$k.'_at'}];
                }
            }
            DB::afterCommit(fn () => rescue(fn () => app(ReviseAfterDates::class)(self::withoutGlobalScopes()->findOrFail($v->id), $changes, $by)));
        });
        // Город — одна дверь `CityGuess` (27.10.2026): парковка и решение человека не перетираются догадкой.
        static::saving(function (self $v) {
            if (! $v->exists || $v->isDirty(['yard_id', 'vendor_id', 'city_source'])) {
                [$v->city_id, $v->city_source] = CityGuess::vehicle($v);
            }
        });
        // ТС вендора на парковке — вендор становится её вендором (раздел «Вендоры» парковки).
        static::saved(fn (self $v) => $v->wasChanged('vendor_id') || $v->wasRecentlyCreated ? Vendor::markOnPark($v->vendor_id) : null);
        // Город ТС поменялся (парковка, перевод) — регион её задач в логистике вслед.
        static::saved(fn (self $v) => $v->car_id && $v->wasChanged('city_id') ? Transport::syncRegion($v) : null);
        // Приняли, выдали, переставили, сменили ставку или продажу — строка «Наличия» и заявок уезжает или меняется у всех,
        // кто их открыл (18.10.2026: поля самой парковки событий не слали — выданная висела «На парковке»). После коммита.
        static::saved(function (self $v) {
            if ($v->wasChanged(['state', 'yard_id', 'spot', 'accepted_at', 'released_at', 'storage_rate', 'storage_total', 'sold_at', 'vendor_id'])) {
                $requests = Request::withoutGlobalScope(City::SCOPE)->where('vehicle_id', $v->id)->pluck('id')->all();
                app(Publisher::class)->rowsSoon(Topics::PARK, ['/requests' => $requests, '/cars' => [$v->id]]);
            }
            // Схема парковки: машина встала, ушла или переехала — у тех, кто смотрит схему этой (и прежней) парковки.
            if ($v->wasChanged(['state', 'yard_id', 'spot'])) {
                $yards = array_unique(array_filter([$v->yard_id, $v->getOriginal('yard_id')]));
                app(Publisher::class)->refreshSoon(Topics::PARK, ['/yards', ...array_map(fn ($id) => "/yards/{$id}/plan", $yards)]);
            }
        });
    }

    protected function casts(): array
    {
        return ['state' => VehicleState::class,
            'accepted_at' => 'datetime', 'released_at' => 'datetime', 'cancelled_at' => 'datetime',
            'contract_at' => 'date', 'storage_billed_until' => 'date', 'storage_rate' => 'float', 'storage_total' => 'float', 'sold_at' => 'date', 'buyer_free_until' => 'date', 'billing_cadence' => Cadence::class];
    }

    /** У парковки `fuel` — уровень топлива при приёме, а не вид топлива машины. */
    protected static function carOwnFields(): array
    {
        return ['fuel'];
    }

    /** Файлы парковки (сняли здесь, пришли письмом её ящика): CRM их прячет, но не удаляет (`Sale::parkOwned`). */
    public function carMediaMark(): array
    {
        return ['park' => true];
    }

    /** Имена парковки: номер убытка — `ref`, страхователь — контакт. */
    public static function carAliases(): array
    {
        return ['ref' => 'claim_ref', 'ref_key' => 'claim_ref_key', 'contact_name' => 'insured_name', 'contact_phone' => 'insured_phone'];
    }

    public static function keyFor(string $ref): string
    {
        return (string) Code::key($ref);
    }

    /**
     * Поиск ТС — одна дверь для «Наличия», «Заявок», «Оплат» парковки, подсказки ТС и шапок: номер убытка куском в любой
     * записи, VIN, госномер (латиницей или кириллицей, без региона, с пробелами), СТС, ПТС, полис, телефон, марка, модель и
     * год по словам (`Search\CarWords`).
     */
    public function scopeSearch(Builder $q, string|Term $term): Builder
    {
        $t = Term::of($term);
        if ($t->blank()) {
            return $q;
        }
        $compact = Term::like(mb_strtoupper((string) preg_replace('/\s+/u', '', $t->raw)));

        return $q->where(fn ($w) => $w
            ->orWhereHas('car', fn ($c) => $c->where(fn ($c) => $c
                ->when($t->key, fn ($c, $key) => $c->orWhere('cars.claim_ref_key', 'like', Term::like($key)))
                ->when($t->vin, fn ($c, $vin) => $c->orWhere('cars.vin', 'like', Term::like($vin)))
                ->when($t->plate, fn ($c, $p) => $c->orWhereRaw(Term::latinSql('cars.plate').' like ?', [Term::like($p)]))
                ->orWhereRaw("upper(replace(coalesce(cars.sts, ''), ' ', '')) like ?", [$compact])
                ->orWhereRaw("upper(replace(coalesce(cars.pts, ''), ' ', '')) like ?", [$compact])
                ->orWhere('cars.policy_no', 'ilike', Term::like($t->raw))
                ->when($t->phone, fn ($c, $p) => $c->orWhereRaw(Term::digitsSql('cars.insured_phone').' like ?', [Term::like($p)]))))
            ->when($t->phone, fn ($w, $p) => $w->orWhereRaw(Term::digitsSql('park_vehicles.pickup_phone').' like ?', [Term::like($p)]))
            ->orWhere(fn ($all) => CarWords::apply($all, $t)));
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /** @return list<Flag> */
    public function flagList(): array
    {
        return Flag::fromList($this->flags);
    }

    /** Что вендор ждёт после приёма: своё у машины, иначе правило вендора. @return list<DocRequirement> */
    public function docsRequired(): array
    {
        $values = $this->docs_required ?: ($this->vendor?->intake_docs ?? []);

        return array_values(array_filter(array_map(fn ($v) => DocRequirement::tryFrom((string) $v), $values)));
    }

    public function ownerParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'owner_party_id');
    }

    /** Покупатель, которому выдаём: физлицо из письма «продано» или из сделки CRM. */
    public function buyerParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'buyer_party_id');
    }

    /** Когда выставлять счёт за хранение: своё у ТС, иначе правило вендора. */
    public function cadence(): Cadence
    {
        return $this->billing_cadence ?? $this->vendor?->billing_cadence ?? Cadence::Monthly;
    }

    /**
     * Редактор письма вендору с актом и фото: после приёма, выдачи или отказа от получения.
     * Без вендора или у своего транспорта писать некому — null.
     */
    public function reportUrl(string $act, string $back): ?string
    {
        $vendor = $this->vendor;
        if (! $vendor || ! $vendor->kind->billable()) {
            return null;
        }
        $template = match ($act) {
            'refusal' => $vendor->refusal_template_id ?? Template::park('refusal')->id,
            'release' => Template::park('release')->id,
            default => $vendor->report_template_id ?? Template::park('intake')->id,
        };

        return '/mail/new?'.http_build_query(['car' => $this->id, 'template' => $template, 'act' => $act === 'intake' ? 'intake' : 'release', 'back' => $back]);
    }

    /**
     * Выдача по QR — на машину есть живой пропуск нашей сделки (18.10.2026: выдаём нашему менеджеру или его покупателю по QR
     * из сделки, `SyncParkRelease`), или у вендора анкеты и QR (`Vendor::usesQr`), а ссылку на анкету покупателя уже
     * завели (ушла страховой на «продано» или сотрудник завёл руками). Проданные до включения ссылки не получали и выдаются
     * как раньше (21.12.2026, владелец: «для новых»). `sold_at` — дата без времени, по ней момент включения не сравнить.
     */
    public function releasesByQr(): bool
    {
        if ($this->dealPass() !== null) {
            return true;
        }

        return (bool) $this->vendor?->usesQr() && ($this->pickup_code !== null || $this->pass() !== null);
    }

    /** Живой (не погашенный и не выданный) пропуск сделки XCAR. Один запрос на экземпляр: экран дела спрашивает его по 4–5 раз. */
    public function dealPass(): ?Pass
    {
        if (! array_key_exists('dealPass', $this->memo)) {
            $this->memo['dealPass'] = $this->passes()->whereNotNull('deal_id')->whereNull('revoked_at')->whereNull('used_at')->first();
        }

        return $this->memo['dealPass'];
    }

    /** Память экземпляра (`dealPass`): сбрасывается `refresh()`, `fresh()` — новый экземпляр. */
    private array $memo = [];

    public function refresh()
    {
        $this->memo = [];

        return parent::refresh();
    }

    /** Ссылка на анкету покупателя: одна на ТС, код заводится при первой нужде; заменить — `RenewPickupLink`. */
    public function pickupUrl(): string
    {
        if (! $this->pickup_code) {
            do {
                $code = Pass::freshCode();
            } while (self::withoutGlobalScope(City::SCOPE)->where('pickup_code', $code)->exists());
            $this->forceFill(['pickup_code' => $code])->saveQuietly();
        }

        return Surface::Site->url('/pickup/'.$this->pickup_code);
    }

    /** Ссылка на анкету, если она уже есть, — без заведения кода (блок «Ссылка на анкету» в деле). */
    public function pickupLink(): ?string
    {
        return $this->pickup_code ? Surface::Site->url('/pickup/'.$this->pickup_code) : null;
    }

    /**
     * Куда ехать человеку со стороны (анкеты, QR-код, 21.12.2026): стоит — её парковка; ждут — парковка заявки на приём,
     * иначе домашняя парковка вендора.
     */
    public function destination(): ?Yard
    {
        return $this->yard ?? $this->openRequest(RequestType::Intake)?->yard ?? $this->vendor?->homeYard;
    }

    /** Ссылка на анкету собственника (сдача на стоянку, 21.12.2026): одна на ТС, код при первой нужде; заменить — `RenewPickupLink`. */
    public function dropoffUrl(): string
    {
        if (! $this->dropoff_code) {
            do {
                $code = Pass::freshCode();
            } while (self::withoutGlobalScope(City::SCOPE)->where('dropoff_code', $code)->exists());
            $this->forceFill(['dropoff_code' => $code])->saveQuietly();
        }

        return Surface::Site->url('/dropoff/'.$this->dropoff_code);
    }

    public function dropoffLink(): ?string
    {
        return $this->dropoff_code ? Surface::Site->url('/dropoff/'.$this->dropoff_code) : null;
    }

    /** Пропуска на получение (сделки и анкеты покупателя); пропуска на сдачу — `intakePasses`. */
    public function passes(): HasMany
    {
        return $this->hasMany(Pass::class)->where('kind', Pass::RELEASE)->latest('id');
    }

    public function intakePasses(): HasMany
    {
        return $this->hasMany(Pass::class)->where('kind', Pass::INTAKE)->latest('id');
    }

    /** Живой пропуск: последний не отозванный (выданный тоже — он и показывает «Выдан»). */
    public function pass(): ?Pass
    {
        return $this->passes()->whereNull('revoked_at')->first();
    }

    /** Пропуск на сдачу: последний не отозванный (принятой ТС — тоже, он показывает «ТС принято»). */
    public function intakePass(): ?Pass
    {
        return $this->intakePasses()->whereNull('revoked_at')->first();
    }

    /** Отказ покупателя, «не продано», «не покупатель»: пропуск гаснет, анкета по той же ссылке снова пустая. */
    public function revokePass(string $reason, string $kind = Pass::RELEASE): void
    {
        ($kind === Pass::INTAKE ? $this->intakePasses() : $this->passes())->whereNull('revoked_at')->whereNull('used_at')
            ->update(['revoked_at' => now(), 'revoke_reason' => mb_substr($reason, 0, 255)]);
    }

    /** Телефон покупателя для `tel:` — нормализованный или как записан. */
    public function pickupPhoneDigits(): ?string
    {
        return $this->pickup_phone ? (Phone::normalize($this->pickup_phone) ?? preg_replace('/\D+/', '', $this->pickup_phone)) : null;
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'vehicle_id')->latest('issued_at')->latest('id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(Charge::class, 'vehicle_id');
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(Inspection::class, 'vehicle_id')->latest('at');
    }

    public function lastInspection(InspectionKind $kind): ?Inspection
    {
        return $this->inspections->first(fn (Inspection $i) => $i->kind === $kind);
    }

    public function docs(): HasMany
    {
        return $this->hasMany(Doc::class, 'vehicle_id')->orderBy('direction', 'desc')->orderBy('id');
    }

    /** Бумаги вендору ещё не отправлены. */
    public function docsPending(): bool
    {
        return $this->docs->contains(fn (Doc $d) => $d->isOut() && ! $d->isDone());
    }

    /** Место на площадке: заглавными, без пробелов по краям; занятое другой ТС на стоянке — ошибка формы. */
    public static function takeSpot(?Yard $yard, ?string $spot, ?int $exceptId = null): ?string
    {
        $spot = $spot ? mb_strtoupper(trim($spot)) : null;
        // Без парковки (заведена по письмам или по факту) — места нет, его укажут вместе с парковкой.
        if (! $yard) {
            return null;
        }
        // Места по рядам расписаны и все заняты — принимать некуда; без рядов вместимость только подсказка.
        if (! $spot && $yard->rows && ! $yard->freeSpots()) {
            throw ValidationException::withMessages(['spot' => 'На «'.$yard->name.'» свободных мест нет']);
        }
        // Место ставят в транзакции (приём, перестановка, обмен, схема): строка парковки под замком, пока она не закончится, — две
        // перестановки на одно место разом идут по очереди, и вторая получает «занято», а не ошибку уникальности места.
        if ($spot && DB::transactionLevel() > 0) {
            Yard::withoutGlobalScopes()->whereKey($yard->id)->lockForUpdate()->value('id');
        }
        if ($spot && self::where('yard_id', $yard->id)->where('spot', $spot)->where('state', VehicleState::Stored)->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists()) {
            throw ValidationException::withMessages(['spot' => 'Место '.$spot.' занято']);
        }

        return $spot;
    }

    /** Открытая заявка типа, если есть. */
    public function openRequest(RequestType $type): ?Request
    {
        return $this->requests->first(fn (Request $r) => $r->type === $type && $r->isOpen());
    }

    /** Сколько дней после письма «реализовано» без договорённой даты забора — уже «не забирают» (`pickupLate`). */
    public const PICKUP_DAYS = 3;

    /** День забора, о котором договорились с покупателем, — `planned_at` открытой заявки на выдачу (`PlanPickup`). */
    public function pickupAt(): ?Carbon
    {
        return $this->openRequest(RequestType::Release)?->planned_at;
    }

    /**
     * Продана, а забирать не едут (02.11.2026, владелец: «реализовано 27 октября, а по ней не звонят, не назначают дату
     * забора — пометить цветом везде»): письмо о продаже старше `PICKUP_DAYS` дней и даты забора нет — «не забирают 6 д»;
     * дата была, но прошла — «не забрали 05.11». Одно правило: тег у названия (`Alerts`), задача «Статуса» (`Tasks`), плашка
     * окошка. SQL того же правила — `Tasks::sql('pickup')`.
     */
    public function pickupLate(): ?string
    {
        if ($this->state !== VehicleState::Stored || ! $this->sold_at || $this->sold_at->gt(now()->subDays(self::PICKUP_DAYS))) {
            return null;
        }
        $at = $this->pickupAt();
        if (! $at) {
            return 'не забирают '.(int) $this->sold_at->copy()->startOfDay()->diffInDays(today()).'д';
        }

        return $at->lt(today()) ? 'не забрали '.$at->format('d.m') : null;
    }

    public function yard(): BelongsTo
    {
        return $this->belongsTo(Yard::class, 'yard_id');
    }

    /** Город ТС (`CityGuess`): по парковке, вендору или решению человека — столбец «Город» выгрузки. */
    public function city(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'city_id');
    }

    /** Скрытие кадра — показ в продаже (CRM), дело на парковке видит все кадры. */
    protected function hides(Media $media): bool
    {
        return false;
    }

    /**
     * Продажа машины, пока она идёт: архивная и снятая — не «в продаже» (владелец 05.10.2026: удаление предложения
     * отменяет продажу, а парковку не трогает). Само предложение машины в любом состоянии — `car->offer`.
     */
    public function offer(): HasOne
    {
        return $this->hasOne(Offer::class, 'car_id', 'car_id')->withoutGlobalScopes()
            ->whereNotIn('offers.state', [OfferState::Archived->value, OfferState::Cancelled->value]);
    }

    public function requests(): HasMany
    {
        return $this->hasMany(Request::class, 'vehicle_id')->latest();
    }

    /** Ветки писем ТС; `threads_count` — тег «Писем нет». */
    public function threads(): HasMany
    {
        return $this->hasMany(Thread::class, 'vehicle_id')->park();
    }

    public function events(): HasMany
    {
        // Записи одной секунды (связали и сняли, приняли и отправили) — по порядку записи.
        return $this->hasMany(VehicleEvent::class, 'vehicle_id')->latest('created_at')->latest('id');
    }

    /**
     * Что не так с VIN, словом для тега: «VIN отсутствует», «Ошибка в VIN» (не 17 знаков, буквы I/O/Q, у VIN
     * с контрольной цифрой — не сходится: северная Америка, WMI 1–5, и Китай на 9-й позиции). Null — VIN в порядке.
     */
    /** Писем к ТС не привязано — тревожный знак: заведена руками или тождество в письмах другое. */
    public function noLetters(): bool
    {
        return ($this->threads_count ?? $this->threads()->count()) === 0;
    }

    public function vinProblem(): ?string
    {
        if (! $this->vin) {
            return 'VIN отсутствует';
        }
        if (! VinDecoder::looksValid($this->vin) || ! VinDecoder::checkDigitOk($this->vin)) {
            return 'Ошибка в VIN';
        }

        return null;
    }

    /** Подпись в подтверждении «В продажу»: машина, госномер, номер — чтобы видеть, что выставляешь. */
    public function saleLabel(): string
    {
        return implode(', ', array_filter([$this->titleWithYear(), $this->plate, $this->ref]));
    }

    /**
     * Машина одной строкой для имён документов и темы письма (06.11.2026, Сергей): «Z691/046/06548/26 Kia Rio 2019
     * VIN …» — номер убытка, марка и модель, год, VIN через пробел (владелец: без запятых и госномера); чего нет — пропускается. `ref: false` — без номера
     * убытка (в теме ветки он уже стоит).
     */
    public function docLine(bool $ref = true): string
    {
        $car = $this->carRecord();
        $title = $car->title();

        return implode(' ', array_filter([$ref ? $this->ref : null, $title !== '' ? $title : null,
            $title !== '' && $car->year ? (string) $car->year : null, $this->vin ? 'VIN '.$this->vin : null]));
    }

    public function titleWithYear(): string
    {
        // Без марки — номер убытка или госномер: «, 2019» само по себе ничего не говорит.
        return $this->carRecord()->titleWithYear() ?: ($this->ref ?: ($this->plate ?: 'ТС'));
    }

    /**
     * Где ТС стояла по дням — из ленты: приём и перестановка дают площадку, погрузка — «в пути» (null).
     * Для хранения на лету: сутки в пути между площадками не считаются, ставка — по площадке того дня.
     *
     * Принята без парковки (по письмам или по факту) — площадка неизвестна (`yard_id` null), но ТС стоит, не в пути (`transit`).
     *
     * @return list<array{day: Carbon, yard_id: ?int, transit: bool}>
     */
    public function yardTimeline(): array
    {
        $types = [EventType::Accepted, EventType::Moved, EventType::Departed];
        // Список «Наличия» и закрытие месяца грузят ленту заранее: запрос на каждую ТС — это сотня запросов на страницу.
        $events = $this->relationLoaded('events')
            ? $this->events->filter(fn ($e) => in_array($e->type, $types, true))->sortBy([['created_at', 'asc'], ['id', 'asc']])
            : $this->events()->reorder()->whereIn('type', $types)->oldest('created_at')->oldest('id')->get();
        $out = [];
        foreach ($events as $e) {
            $p = $e->payload ?? [];
            $day = ! empty($p['day']) ? Carbon::parse($p['day'])->startOfDay() : $e->created_at->copy()->startOfDay();
            // Старые записи без yard_id — площадка нынешняя: до 22.09.2026 в ленте было только имя.
            $yardId = $e->type === EventType::Departed ? null : ($p['yard_id'] ?? $this->yard_id);
            $out[] = ['day' => $day, 'yard_id' => $yardId ? (int) $yardId : null, 'transit' => $e->type === EventType::Departed];
        }
        usort($out, fn ($a, $b) => $a['day'] <=> $b['day']);

        return $out;
    }

    public function daysStored(): ?int
    {
        // День приёма — первые сутки, как в начислении: иначе «Дней» в списке на единицу меньше, чем в счёте.
        // Календарные сутки, а не 24 часа: принята вчера в 14:05 — сегодня уже вторые сутки, как в начислении.
        return $this->accepted_at ? (int) $this->accepted_at->copy()->startOfDay()->diffInDays(($this->released_at ?? now())->copy()->startOfDay()) + 1 : null;
    }

    public function damages(): array
    {
        return array_values(array_filter(array_map(fn ($z) => DamageZone::labelOf($z), $this->damage_zones ?? [])));
    }

    /** Город заново (пришло письмо заявки, сменилась парковка вендора): решение человека и парковка остаются. */
    public function recity(): void
    {
        [$city, $source] = CityGuess::vehicle($this);
        if ($city !== ($this->city_id === null ? null : (int) $this->city_id) || $source !== $this->city_source) {
            $this->forceFill(['city_id' => $city, 'city_source' => $source])->save();
            Nav::forgetStaffCounts();
        }
    }

    public function log(EventType $type, ?User $by = null, array $payload = []): VehicleEvent
    {
        return $this->events()->create(['type' => $type, 'user_id' => $by?->id, 'payload' => $payload]);
    }
}
