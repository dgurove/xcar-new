<?php

namespace App\Vendors;

use App\Billing\ActForm;
use App\Billing\Cadence;
use App\Billing\Jobs\RebuildStorageDays;
use App\Billing\Party;
use App\Billing\Seller;
use App\Cars\Category;
use App\Mail\Account;
use App\Mail\Scope;
use App\Media\MediaUrl;
use App\Offers\Offer;
use App\Offers\SigningLetter;
use App\Offers\Tag;
use App\Park\City;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Park\Yard;
use App\Search\Term;
use App\Support\FastAttributes;
use App\Support\StaffCache;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Preset;
use App\Workflow\Track;
use App\Workflow\Workflow;
use Closure;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Вендор — страховая, лизинг или банк, откуда приходят машины. Две стороны: CRM (продажа предложений — условия
 * сделки, маршруты, ящик, «Реализация», адреса и разбор писем с предложениями `senders`/`parser`, НДС цен
 * предложений) и парковка (реквизиты, договор, хранение, прайс, контакты по убыткам и хранению, адреса и разбор
 * заявок на приёмку `park_senders`; разбор их общий, `ParkExtractor`). Общие — имя, тип и «работаем».
 * Одна дверь `forSender` находит вендора письма по адресам своей стороны.
 */
#[Fillable([
    'name', 'kind', 'is_active', 'on_park', 'notes',
    'agreement_number', 'agreement_date', 'agreement_until', 'act_form', 'tow_agreement_number', 'tow_agreement_date',
    'deal_format', 'to_gallery', 'drafts_from_migtorg', 'letters_to_telegram', 'pickup_on_arrival', 'pickup_letters', 'claim_ref_optional', 'payment_days', 'offers_include_vat', 'supplier_vat', 'supplier_vat_heavy', 'answer_hours', 'silence_means_buy', 'binding_days',
    'sale_days', 'sale_park_open', 'refusal_not_actual', 'waits_letter',
    'storage_payer', 'billing_edo', 'buyer_pays_late', 'release_without_payment', 'qr_since', 'auto_sale', 'floor_by_value', 'buyer_rate_multiplier', 'billing_cadence',
    'senders', 'parser', 'park_senders', 'mail_account_id', 'party_id', 'report_template_id', 'refusal_template_id', 'home_yard_id', 'park_seller',
    'intake_docs', 'intake_note', 'audience_rules', 'intake_report_docs', 'floor_rules', 'signing_office',
])]
class Vendor extends Model implements HasMedia
{
    use FastAttributes;
    use InteractsWithMedia;

    /** Правка вендора (адреса отправителей, разбор) — `forSender` спрашивает базу заново. */
    protected static function booted(): void
    {
        static::saved(fn () => self::forgetSenders());
        // Кто платит хранение, с какого дня покупатель, множитель — сутки его ТС заново (`StorageDays`).
        static::saved(function (self $v) {
            if ($v->wasChanged(['storage_payer', 'buyer_pays_late', 'buyer_rate_multiplier'])) {
                RebuildStorageDays::dispatch($v->id)->afterCommit();
            }
        });
        // Прежняя галка «Цены предложений с НДС» — за ставкой (20.11.2026).
        static::saving(function (self $v) {
            // Адрес филиала для подписания — без ссылок на карты (16.12.2026, `SigningLetter::bare`).
            $office = $v->signing_office;
            if ($v->isDirty('signing_office') && is_array($office) && ! empty($office['address'])) {
                $office['address'] = SigningLetter::bare((string) $office['address']) ?: null;
                $v->signing_office = $office;
            }
            if ($v->isDirty('supplier_vat')) {
                $v->offers_include_vat = (int) $v->supplier_vat > 0;
            }
        });
        // Сменили парковку по умолчанию — город ТС вендора без своей парковки следует за ней (`Park\City`).
        static::saved(function (self $v) {
            if ($v->wasChanged('home_yard_id')) {
                Vehicle::withoutGlobalScope(City::SCOPE)->whereNull('yard_id')->where('vendor_id', $v->id)
                    ->whereNotIn('state', [VehicleState::Released, VehicleState::Cancelled])->get()->each->recity();
            }
        });
        static::deleted(fn () => self::forgetSenders());
    }

    protected function casts(): array
    {
        return [
            'kind' => Kind::class,
            'is_active' => 'bool',
            'on_park' => 'bool',
            'agreement_date' => 'date',
            'agreement_until' => 'date',
            'tow_agreement_date' => 'date',
            'act_form' => ActForm::class,
            'deal_format' => DealFormat::class,
            'offers_include_vat' => 'bool',
            'supplier_vat' => 'int',
            'supplier_vat_heavy' => 'int',
            'to_gallery' => 'bool',
            'drafts_from_migtorg' => 'bool',
            'letters_to_telegram' => 'bool',
            'pickup_on_arrival' => 'bool',
            'pickup_letters' => 'bool',
            'claim_ref_optional' => 'bool',
            'silence_means_buy' => 'bool',
            'release_without_payment' => 'bool',
            'qr_since' => 'datetime',
            'sale_days' => 'int',
            'sale_park_open' => 'bool',
            'refusal_not_actual' => 'bool',
            'waits_letter' => 'bool',
            'auto_sale' => 'bool',
            'floor_by_value' => 'bool',
            'buyer_pays_late' => 'bool',
            'billing_edo' => 'bool',
            'buyer_rate_multiplier' => 'float',
            'billing_cadence' => Cadence::class,
            'park_seller' => Seller::class,
            'senders' => 'array',
            'audience_rules' => 'array',
            'floor_rules' => 'array',
            'signing_office' => 'array',
            'parser' => Parser::class,
            'park_senders' => 'array',
            'intake_docs' => 'array',
            'intake_report_docs' => 'array',
        ];
    }

    /** Лупа вендоров: имя, юридическое имя и ИНН его контрагента. */
    public function scopeSearch(Builder $q, string|Term $term): Builder
    {
        $t = Term::of($term);

        return $t->blank() ? $q : $q->where(fn ($s) => $s->where('vendors.name', 'ilike', Term::like($t->raw))
            ->orWhereHas('party', fn ($p) => $p->where('name', 'ilike', Term::like($t->raw))->orWhere('inn', 'like', Term::like($t->raw))));
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('contract')->useDisk('private');
        $this->addMediaCollection('logo')->useDisk('media')->singleFile();
    }

    /**
     * Все вендоры с логотипами одним запросом на запрос страницы: логотип стоит перед каждым упоминанием вендора
     * (строки, чипы, счета его контрагента), и без этого каждая строка списка ходила бы в медиатеку сама.
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function badges(): \Illuminate\Support\Collection
    {
        return once(fn () => self::with(['media' => fn ($q) => $q->where('collection_name', 'logo')])->get(['id', 'name', 'kind', 'party_id'])->keyBy('id'));
    }

    /**
     * Вендор предложения: у вендора парковки, который в CRM — другой (`crm_vendor_id`: «АльфаСтрахование СПб» →
     * «АльфаСтрахование»), — тот. Ставит `Offer::saving` — из письма, с парковки (`PutOnSale`) или руками.
     */
    public static function forCrm(?int $id): ?int
    {
        return $id ? (once(fn () => self::whereNotNull('crm_vendor_id')->pluck('crm_vendor_id', 'id')->all())[$id] ?? $id) : null;
    }

    /** НДС цен предложений этого вендора по умолчанию — одна дверь для письма, ручного черновика и смены вендора. */
    public static function offersVat(?int $id): bool
    {
        return (int) self::supplierVat($id) > 0;
    }

    /** НДС поставщика по умолчанию у его предложений — ставка (20.11.2026); грузовым — своя, если задана; null — не знаем. */
    public static function supplierVat(?int $id, bool $heavy = false): ?int
    {
        $v = $id ? self::whereKey($id)->first(['supplier_vat', 'supplier_vat_heavy']) : null;
        $rate = $heavy && $v?->supplier_vat_heavy !== null ? $v->supplier_vat_heavy : $v?->supplier_vat;

        return $rate === null ? null : (int) $rate;
    }

    /** Вендор, чей это контрагент счёта, — для логотипа перед именем контрагента. */
    public static function ofParty(?int $partyId): ?self
    {
        return $partyId ? self::badges()->firstWhere('party_id', $partyId) : null;
    }

    /**
     * Продаёт по договору комиссии (Совкомбанк): машину забирают без оплаты, ПРАЙМ платит ему после продажи (10.10.2026).
     * Одна проверка на сделку, принятие и шторку.
     */
    public function isCommission(): bool
    {
        return $this->deal_format === DealFormat::Commission;
    }

    public function logoUrl(): ?string
    {
        $vendor = self::badges()->get($this->id) ?? $this;

        return MediaUrl::first($vendor, 'logo');
    }

    /** Вендоры парковки: были ТС или свой прайс, или заведён на парковке. Вендоры одной продажи — только в CRM. */
    /** Вендоры парковки; управляющему с городом — только своего города (`Park\City`): списки, выбор в деле, реквизиты. */
    public function scopeOnPark($query)
    {
        return $query->where('on_park', true)->when(City::viewing(), fn ($q, $city) => $q->ofParkCity($city));
    }

    /**
     * Вендор по имени — без регистра и пробелов по краям: «Альфа» и «альфа » — один вендор. Одна дверь заведения из CRM
     * и с парковки (`findOrCreateByName`) и проверки имени при правке (`rules`).
     */
    public static function named(string $name): ?self
    {
        return self::whereRaw('lower(trim(name)) = ?', [mb_strtolower(trim($name))])->orderBy('id')->first();
    }

    /** Найти по имени или завести; заведён сейчас — `wasRecentlyCreated`. Пустые атрибуты — умолчания базы (тип «страховая»). */
    public static function findOrCreateByName(string $name, array $attributes = []): self
    {
        return self::named($name) ?? self::create(['name' => trim($name)] + array_filter($attributes, fn ($v) => $v !== null));
    }

    /** Общие поля обеих сторон — имя, тип, «работаем»: одни правила в шторках CRM и парковки. */
    public static function rules(?self $vendor = null): array
    {
        return [
            'name' => ['required', 'string', 'max:80', function (string $attribute, mixed $value, Closure $fail) use ($vendor) {
                $other = is_string($value) ? self::named($value) : null;
                if ($other && ! $other->is($vendor)) {
                    $fail('Такой вендор уже есть');
                }
            }],
            'kind' => ['required', Rule::enum(Kind::class)],
            'is_active' => ['boolean'],
        ];
    }

    /** С вендором начала работать парковка (пришла ТС, завели прайс) — он появляется в её «Вендорах». */
    public static function markOnPark(?int $id): void
    {
        if ($id) {
            self::whereKey($id)->where('on_park', false)->update(['on_park' => true]);
        }
    }

    public function workflows(): HasMany
    {
        return $this->hasMany(Workflow::class);
    }

    /** Метки, которые его предложения получают сами (11.10.2026, `Offers\VendorTags`); та же связь, что у метки. */
    public function defaultTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'tag_vendor')->orderBy('sort');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class)->orderBy('is_default', 'desc')->orderBy('name');
    }

    public function tariffs(): HasMany
    {
        return $this->hasMany(Tariff::class);
    }

    /**
     * Ставка хранения по категориям ТС словами («250…450 ₽/д по стоимости») — сводка для условий вендора:
     * тот же отбор, что у начисления (договорной прайс поверх базового). Договорные цены бывают заданы по
     * парковкам (у Альфы СПб — только Краснопутиловская), поэтому смотрим и каждую такую парковку: цена одна —
     * пишем её, разные — «по парковкам» (подробности в пилюле «Тарифы»). Нет ставки нигде — null.
     *
     * @return array<string, ?string> категория => ставка
     */
    public function storageRates(): array
    {
        $yards = Tariff::where('vendor_id', $this->id)->whereNotNull('yard_id')->distinct()->pluck('yard_id');

        return collect(Category::cases())->mapWithKeys(function (Category $c) use ($yards) {
            $labels = collect([null, ...$yards])
                ->map(fn (?int $yard) => Tariff::ladderLabel(Tariff::ladderWhole($this->id, $yard, $c, TariffService::Storage)))
                ->filter()->unique()->values();

            return [$c->label() => match ($labels->count()) {
                0 => null, 1 => $labels->first(), default => 'по парковкам'
            }];
        })->all();
    }

    /**
     * Наименование услуги хранения в отчёт-акте и его выгрузке: у страховой — повреждённое ТС (форма Питера, 09.10.2026).
     * Через «е», как в форме страховой (08.12.2026: АльфаСтрахование при сверке отметила «ПОВРЕЖДЁННОГО» во всех строках).
     */
    public function storageServiceTitle(): string
    {
        return $this->kind === Kind::Insurer ? 'Хранение поврежденного ТС' : 'Хранение ТС';
    }

    /** Вендоры города парковки (`Park\City`): его письма относятся к городу или его ТС стоят в нём. */
    public function scopeOfParkCity($q, int $city)
    {
        return $q->where(fn ($w) => $w->whereIn('vendors.id', City::vendorIds($city))
            ->orWhereIn('vendors.id', Vehicle::query()->whereNotNull('vendor_id')->where('city_id', $city)->select('vendor_id')));
    }

    /** Парковка по умолчанию: на неё встают ТС вендора, чью парковку не назвал контакт, и по ней город его писем. */
    public function homeYard(): BelongsTo
    {
        return $this->belongsTo(Yard::class, 'home_yard_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function mailAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'mail_account_id');
    }

    public function workflow(Track $track): ?Workflow
    {
        return $this->workflows->firstWhere('track', $track);
    }

    /**
     * Маршрут продажи для сделки: свой; нет его или он пустой — копия маршрута Т-Банка (`Preset::TBank`), своя у поставщика,
     * правится в его настройках (22.11.2026, владелец по BMW X5 2611184295 Росгосстраха: «без этапа — делай маршрут по
     * умолчанию как у Тинька»; у Росгосстраха, Абсолюта, СОГАЗа, Интери, ВСК маршрута не было, и принятая сделка вставала без
     * этапа). Выключенный, но заполненный маршрут — выбор человека, его не трогаем.
     */
    public function saleWorkflow(): ?Workflow
    {
        $own = $this->workflow(Track::Sale);
        if ($own && $own->stages()->exists()) {
            return $own;
        }
        $workflow = $this->workflowOrNew(Track::Sale);
        app(ApplyPreset::class)($workflow, Preset::TBank);
        $this->unsetRelation('workflows');

        return $workflow->fresh();
    }

    /** Маршрут ветки, заведённый при первом обращении. */
    public function workflowOrNew(Track $track): Workflow
    {
        $workflow = $this->workflows()->firstOrCreate(['track' => $track]);
        $this->unsetRelation('workflows');

        return $workflow;
    }

    /**
     * Кому писать: сначала по роли, потом основной, потом любой с почтой — только среди контактов той же стороны,
     * что и роли (без ролей — парковка): письмо о хранении не уйдёт в реализацию, предложение — в убытки.
     */
    public function defaultContact(?ContactRole ...$roles): ?Contact
    {
        $roles = array_values(array_filter($roles));
        $contacts = $this->sideContacts(($roles[0] ?? null)?->isSale() ?? false);
        foreach ($roles as $role) {
            if ($c = $contacts->first(fn (Contact $c) => $c->role === $role && $c->email)) {
                return $c;
            }
        }

        return $contacts->first(fn (Contact $c) => $c->is_default && $c->email) ?? $contacts->first(fn (Contact $c) => $c->email);
    }

    public function email(?ContactRole ...$roles): ?string
    {
        return $this->defaultContact(...$roles)?->email;
    }

    /**
     * Кому письмо по продаже: контакт «Реализация» не из копии, сначала отмеченный основным; нет — null, письмо идёт
     * ответом тому, кто писал (`MailController::compose`).
     */
    public function saleTo(): ?string
    {
        $to = $this->sideContacts(true)->filter(fn (Contact $c) => $c->email && ! $c->always_cc);

        return ($to->firstWhere('is_default', true) ?? $to->first())?->email;
    }

    /**
     * Кому письмо по продаже, когда отвечать некому (писем по сделке нет): `saleTo`, а нет его — общий ящик из копии
     * «Реализации». У Т-Страхования адресат — каждый раз свой сотрудник, письмо идёт ему ответом, а без его письма —
     * в total@, что стоит в копии всех их писем (16.10.2026).
     */
    public function saleAddressee(): ?string
    {
        return $this->saleTo() ?? $this->sideContacts(true)->first(fn (Contact $c) => $c->email)?->email;
    }

    /** @return list<string> адреса, которые вендор всегда держит в копии, — среди контактов своей стороны */
    public function ccEmails(bool $sale = false): array
    {
        return $this->sideContacts($sale)->where('always_cc', true)->pluck('email')->filter()->values()->all();
    }

    /** Контакты стороны: «Реализация» — CRM, остальные роли — парковка. */
    public function sideContacts(bool $sale): Collection
    {
        return $this->contacts->filter(fn (Contact $c) => $c->role?->isSale() === $sale)->values();
    }

    /** Договор истёк — на карточке это тревожный чип. */
    public function agreementExpired(): bool
    {
        return $this->agreement_until !== null && $this->agreement_until->isPast();
    }

    /**
     * Анкеты и QR стоянки (21.12.2026): на заявку на приём и на «продано» страховой сами уходят ссылки, собственник и
     * покупатель получают пропуск с QR. `qr_since` — с какого момента: письма и продажи раньше него живут по-старому.
     */
    public function usesQr(): bool
    {
        return $this->qr_since !== null;
    }

    /** Адрес или домен отправителя → вендор по спискам стороны ящика. Точный адрес важнее домена: tbank.ru — целый банк. */
    public static function forSender(?string $email, Scope $scope): ?self
    {
        $column = self::sendersColumn($scope);
        $email = mb_strtolower(trim((string) $email));
        if ($email === '' || ! str_contains($email, '@')) {
            return null;
        }
        // Разбор письма спрашивает вендора на каждое письмо: ответ помнится в процессе минуту, правка вендора — сброс.
        if (time() - self::$sendersAt >= 60) {
            self::$senders = [];
            self::$sendersAt = time();
        }
        $key = $column.':'.$email;
        if (array_key_exists($key, self::$senders)) {
            // Модель — одна на веб-запрос (список почты спрашивает вендора на каждую строку: был запрос на строку); в очереди
            // и консоли — заново, там процесс живёт долго и вендора могли поправить.
            $id = self::$senders[$key];
            if (! $id) {
                return null;
            }

            return app()->runningInConsole() ? self::find($id) : StaffCache::perRequest('vendor:'.$id, fn () => self::find($id));
        }
        $domain = (string) preg_replace('/.*@/u', '', $email);
        $vendor = self::whereJsonContains($column, $email)->first()
            ?? self::whereJsonContains($column, $domain)->first();
        self::$senders[$key] = $vendor?->id;

        return $vendor;
    }

    /** @var array<string, ?int> «сторона:адрес» → id вендора (`forSender`) */
    private static array $senders = [];

    private static int $sendersAt = 0;

    /** Адреса вендоров поменялись — `forSender` спрашивает базу заново. */
    public static function forgetSenders(): void
    {
        self::$senders = [];
    }

    public static function sendersColumn(Scope $scope): string
    {
        return $scope === Scope::Park ? 'park_senders' : 'senders';
    }

    /** Адрес уже в списке другого вендора той же стороны — текст ошибки формы, иначе null. */
    public static function takenSender(array $senders, Scope $scope, self $except): ?string
    {
        foreach ($senders as $sender) {
            if ($other = self::whereJsonContains(self::sendersColumn($scope), $sender)->whereKeyNot($except->id)->first()) {
                return "{$sender} уже у «{$other->name}»";
            }
        }

        return null;
    }

    /** Строки «домен или адрес» из формы → список без дублей и пустот. */
    public static function parseSenders(?string $raw): array
    {
        $items = preg_split('/[\s,;]+/u', mb_strtolower((string) $raw)) ?: [];

        return array_values(array_unique(array_filter(array_map(fn ($s) => trim($s, " \t@"), $items))));
    }
}
