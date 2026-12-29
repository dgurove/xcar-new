<?php

namespace App\Users;

use App\Billing\MoneyBook;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\PayView;
use App\Chats\Chat;
use App\Garage\Car;
use App\Garage\CarState;
use App\Http\Admin\MoneyController;
use App\Logistics\Channel;
use App\Logistics\Transport;
use App\Mail\Boxes;
use App\Mail\Scope;
use App\Media\MediaUrl;
use App\Notifications\Categories;
use App\Notifications\PasswordResetLetter;
use App\Notifications\TasksView;
use App\Offers\Actions\SyncViewers;
use App\Offers\Deal;
use App\Offers\Interest;
use App\Offers\Offer;
use App\Park\City;
use App\Push\Subscription;
use App\Search\Term;
use App\Support\Ago;
use App\Support\Demo\HidesDemo;
use App\Support\FastAttributes;
use App\Support\Nav;
use App\Support\OrgName;
use App\Support\Phone;
use App\Support\Surface;
use App\Telegram\Bot;
use App\Users\Actions\AddPerson;
use App\Vendors\Vendor;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Laragear\WebAuthn\Contracts\WebAuthnAuthenticatable;
use Laragear\WebAuthn\WebAuthnAuthentication;
use Laragear\WebAuthn\WebAuthnData;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

#[Fillable(['consent_precheck', 'extra_ask_button', 'staff_takes', 'name', 'first_name', 'last_name', 'phone', 'login', 'email', 'password', 'roles', 'access', 'notification_settings', 'approved_at', 'approved_by', 'rejected_at', 'manager_id', 'invite_id', 'contact_fields', 'park_readonly', 'party_id', 'park_city_id', 'park_requests_city_id', 'buyer_sees', 'buyer_show_vin', 'buyer_share', 'buyer_access_at', 'logist_id', 'logistics_city', 'cdek_point', 'garage_enabled', 'garage_price_shown', 'garage_share', 'deal_share', 'offer_regions', 'vendor_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements HasMedia, WebAuthnAuthenticatable
{
    use FastAttributes;

    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithMedia, Notifiable, WebAuthnAuthentication;

    use HidesDemo;

    /** Стал менеджером или перестал — круги показа опубликованных пересчитываются: правило «все» его касается. */
    /** Прежний подтверждённый адрес на время сохранения — ему «Почта изменена». */
    public ?string $mailWas = null;

    protected static function booted(): void
    {
        // Имя и фамилия — два поля (05.10.2026), `name` — их сборка «Имя Фамилия»: по нему ищут, сортируют и рисуют
        // короткое имя. Код, что пишет только `name` (команды, фабрика), получает разбивку по первому слову.
        static::saving(function (self $user) {
            if ($user->isDirty(['first_name', 'last_name'])) {
                $user->name = trim($user->first_name.' '.$user->last_name);
            } elseif ($user->isDirty('name') || $user->first_name === null) {
                $parts = preg_split('/\s+/u', trim((string) $user->name), 2) ?: [];
                $user->first_name = $parts[0] ?? '';
                $user->last_name = $parts[1] ?? null;
            }
        });
        // Почта сменилась — подтверждать заново, а прежнему адресу (если был подтверждён) — «Почта изменена» (06.11.2026:
        // письма с no-reply идут только на подтверждённую). Пароль сменился — «Пароль изменён» (`SecurityLetter`).
        static::saving(function (self $user) {
            if ($user->exists && $user->isDirty('email')) {
                $user->mailWas = $user->getOriginal('email_verified_at') ? $user->getOriginal('email') : null;
                $user->email_verified_at = null;
            }
        });
        static::saved(function (self $user) {
            if (! $user->wasRecentlyCreated && $user->wasChanged('password')) {
                SecurityLetter::passwordChanged($user);
            }
            if ($user->mailWas) {
                SecurityLetter::emailChanged($user, $user->mailWas);
                $user->mailWas = null;
            }
        });
        static::saved(function (self $user) {
            if ($user->wasChanged('roles') || ($user->wasRecentlyCreated && ($user->isManager() || $user->isSuperBuyer()))) {
                app(SyncViewers::class)->all();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'roles' => AsEnumCollection::of(Role::class),
            'access' => 'array',
            'park_readonly' => 'bool',
            'notification_settings' => 'array',
            'offer_regions' => 'array',
            'seen_at' => 'datetime',
            'list_prefs' => 'array',
            'contact_fields' => 'array',
            'buyer_show_vin' => 'bool',
            'buyer_share' => 'bool',
            'buyer_access_at' => 'datetime',
            'garage_enabled' => 'bool',
            'consent_precheck' => 'bool',
            'extra_ask_button' => 'bool',
            'staff_takes' => 'bool',
            'garage_share' => 'int',
            'deal_share' => 'int',
            'garage_price_shown' => 'bool',
            'email_verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'system' => 'bool',
            'rejected_at' => 'datetime',
            'telegram_linked_at' => 'datetime',
            'whatsapp_linked_at' => 'datetime',
        ];
    }

    /**
     * Регионы, откуда ему показывать предложения (22.10.2026, Сахиб с Урала): id регионов, пусто — вся Россия. Покупателю —
     * регионы его менеджера: видит он то, что открыто менеджеру.
     *
     * @return list<int>
     */
    public function offerRegions(): array
    {
        $own = $this->hasRole(Role::Buyer) && $this->manager_id ? $this->manager?->offer_regions : $this->offer_regions;

        return array_values(array_map('intval', $own ?? []));
    }

    public function setPhoneAttribute(?string $value): void
    {
        $this->attributes['phone'] = $value === null || $value === '' ? null : (Phone::normalize($value) ?? $value);
    }

    /** Логин хранится строчными: вход и уникальность без оглядки на регистр. */
    public function setLoginAttribute(?string $value): void
    {
        $this->attributes['login'] = $value === null || trim($value) === '' ? null : mb_strtolower(trim($value));
    }

    // -------------------------------------------------------------- роли

    /**
     * Ролей у человека может быть несколько (04.10.2026): менеджер и модератор, админ и менеджер… Покупатель — только
     * один (он человек своего менеджера). Способность человека — если её даёт хоть одна его роль (Role::canX).
     */
    public function hasRole(Role ...$any): bool
    {
        $mine = $this->roleSet();
        foreach ($any as $r) {
            if (isset($mine[$r->value])) {
                return true;
            }
        }

        return false;
    }

    /** @var array{0: mixed, 1: array<string, Role>, 2: array<string, bool>}|null сырое `roles`, роли по значению, способности */
    private ?array $roleMemo = null;

    /**
     * Роли — словарём, пока не сменилось сырое `roles` (29.10.2026): `hasRole` через коллекцию enum стоил 10–20 мкс, а
     * строка таблицы спрашивает «админ ли» десяток раз — на 667 строках это была десятая часть страницы.
     *
     * @return array<string, Role>
     */
    private function roleSet(): array
    {
        $raw = $this->attributes['roles'] ?? null;
        if ($this->roleMemo === null || $this->roleMemo[0] !== $raw) {
            // Системный «XCAR» (`Billing\Robot`) действует как админ, но роли в базе у него нет — в списки и получатели не попадает.
            $this->roleMemo = [$raw, $this->isSystem() ? [Role::Admin->value => Role::Admin] : ($this->roles ?? collect())->keyBy(fn (Role $r) => $r->value)->all(), []];
        }

        return $this->roleMemo[1];
    }

    /** Люди с любой из ролей: `User::withRole(Role::Manager)`. */

    /**
     * Поиск человека — одна дверь для «Пользователей», покупателей менеджера, «За менеджера», чатов, сделок и шапок: имя,
     * логин, почта, телефон цифрами (от трёх — иначе поиск по имени находил всех с телефоном).
     */
    public function scopeSearch(Builder $q, string|Term $term): Builder
    {
        $t = Term::of($term);
        if ($t->blank()) {
            return $q;
        }
        $like = Term::like($t->raw);
        $digits = (string) preg_replace('/\D+/', '', $t->raw);

        return $q->where(fn ($w) => $w->where('users.name', 'ilike', $like)->orWhere('users.login', 'ilike', $like)->orWhere('users.email', 'ilike', $like)
            ->when(strlen($digits) >= 3, fn ($w) => $w->orWhere('users.phone', 'like', Term::like($digits))));
    }

    /** Покупатели и супер-покупатели с гаражом по тумблеру (`garageBuyer`), кому его можно отдать: «Отдать → Покупателю». */
    public static function garageBuyers(): Builder
    {
        return self::query()->where('garage_enabled', true)->where('is_demo', false)->whereNull('rejected_at')
            ->withRole(Role::Buyer, Role::SuperBuyer)->where(fn ($q) => $q->whereJsonDoesntContain('roles', Role::Manager->value));
    }

    public function scopeWithRole(Builder $query, Role ...$roles): Builder
    {
        return $query->where(function ($w) use ($roles) {
            foreach ($roles as $role) {
                $w->orWhereJsonContains('roles', $role->value);
            }
        });
    }

    private function roleCan(string $ability): bool
    {
        $roles = $this->roleSet();

        return $this->roleMemo[2][$ability] ??= array_any($roles, fn (Role $r) => $r->{$ability}());
    }

    /** Роли словами через запятую: «Менеджер, Модератор». */
    public function rolesLabel(): string
    {
        return ($this->roles ?? collect())->map(fn (Role $r) => $r->label())->implode(', ');
    }

    public function canSeePrices(): bool
    {
        return $this->roleCan('canSeePrices');
    }

    public function canBid(): bool
    {
        return $this->roleCan('canBid');
    }

    /**
     * Форма подтверждения на сайте: у менеджера — своё, у админа — за менеджера (08.10.2026, владелец: «как и менеджеры
     * жмёт подтвердить… только в финале спрашивает, за какого менеджера»; `Site\BidController` → `PlaceBidFor`).
     */
    public function bidsOnSite(): bool
    {
        return $this->canBid() || $this->isAdmin() || $this->moderatesOnSite();
    }

    /**
     * Модератор на xcar.ru (08.12.2026, владелец: «чтобы администраторы и модераторы могли на XCar.ru подтверждать на себя или на
     * других менеджеров, как в CRM»): до того сайта у него не было (`SiteWall` уводил в CRM). Видит его, как админ: всё открытое,
     * цены, «Подтвердить предложение» за менеджера или «Себе». Менеджер-модератор на сайте — менеджер, как был.
     */
    public function moderatesOnSite(): bool
    {
        return $this->isModerator() && ! $this->hasRole(Role::Manager, Role::SuperBuyer) && Surface::current() === Surface::Site;
    }

    /** Сотрудник на сайте подтверждает за других (за менеджера или «Себе»): админ и модератор (08.12.2026). */
    public function bidsForOthers(): bool
    {
        return $this->canEditDeals();
    }

    /**
     * «Поделиться»: по роли, а покупателю менеджера — галкой `buyer_share` (17.12.2026, владелец: Давиду Зайцева «доступен шеринг»;
     * ставят менеджер и админ). Цена в тексте у него — только продажная (`PriceView`), VIN — как ему на сайте (`Offer::vinFor`).
     */
    public function canShare(): bool
    {
        return $this->roleCan('canShare') || ($this->isBuyer() && $this->buyer_share && $this->hasBuyerAccess());
    }

    /** Интерес — покупателю и гостю; у кого есть подтверждение ценой (менеджер, админ) — интереса нет. */
    public function canInterest(): bool
    {
        return $this->roleCan('canInterest') && ! $this->canBid();
    }

    /**
     * Интерес к этому предложению: в галерее — менеджеру, покупателю и посетителю (владелец 08.10.2026: «чтобы все могли
     * оставлять интерес»), на открытом — тем, кто не подтверждает ценой.
     */
    public function canInterestIn(Offer $offer): bool
    {
        if ($offer->isGallery()) {
            if ($this->onlyGarage()) {
                return false;
            }

            // Админ на сайте видит галерею как менеджер (08.10.2026) — и интерес оставляет так же.
            return $this->hasRole(Role::Manager, Role::Buyer, Role::SuperBuyer, Role::Visitor, Role::Admin);
        }

        return $offer->state->acceptsInterest() && $this->canInterest();
    }

    // -------------------------------------------------------------- покупатели и менеджер

    public function isBuyer(): bool
    {
        return $this->hasRole(Role::Buyer);
    }

    /**
     * Доступ покупателя к предложениям (11.11.2026, владелец: «разделить покупателей с доступом и без доступа»;
     * `users.buyer_access_at`): с ним входит и видит предложения (все или выбранные — `buyer_sees`), без него — только
     * данные для сделок: войти не может, ничего не видит и ни в одном «видит / видят N» не считается. Дают и закрывают —
     * `GiveBuyerAccess` / `CloseBuyerAccess`. Сотрудникам и остальным ролям — не про них, всегда true.
     */
    public function hasBuyerAccess(): bool
    {
        return ! $this->isBuyer() || $this->buyer_access_at !== null;
    }

    /** Покупатели с доступом к предложениям — одна дверь для всех «видит / видят N», показов и уведомлений покупателям. */
    public function scopeWithBuyerAccess(Builder $q): Builder
    {
        return $q->whereNotNull('users.buyer_access_at');
    }

    /** Есть чем войти — логин, телефон или почта; нет — «Дать доступ» спросит телефон или почту (`GiveBuyerAccess`). */
    public function hasSignInContact(): bool
    {
        return filled($this->login) || filled($this->phone) || filled($this->email);
    }

    /**
     * Покупатель видит всё, что открыто его менеджеру (12.10.2026, владелец; `users.buyer_sees = all`, по умолчанию), а не
     * только открытое вручную (`picked`). Одна дверь видимости, «нового», VIN и уведомлений о новых предложениях. Режим —
     * без учёта доступа: видит ли вообще, говорит `hasBuyerAccess`.
     */
    public function buyerSeesAll(): bool
    {
        return $this->isBuyer() && ($this->buyer_sees ?? 'all') !== 'picked';
    }

    public function isManager(): bool
    {
        return $this->hasRole(Role::Manager);
    }

    /** Архив предложений на сайте (`/offers/archive`, `Offer::scopeArchivedFor`): менеджеру — своё, админу — всё ушедшее (23.11.2026). */
    public function seesOfferArchive(): bool
    {
        return $this->isManager() || $this->isAdmin();
    }

    /**
     * Супер-покупатель (10.10.2026): покупает у нас без менеджера — видит предложения своей волны (все супер-покупатели
     * в волнах как один менеджер, `AudienceRules`), только цену продажи, подтверждает ценой и ведёт свои сделки, как
     * менеджер; покупателей, гаража, закупок и шеринга у него нет. Сам себя он видит «Покупателем» (`Role::selfLabel`).
     */
    public function isSuperBuyer(): bool
    {
        return $this->hasRole(Role::SuperBuyer);
    }

    /**
     * Свои сделки и деньги по ним на сайте: менеджер, супер-покупатель (`ability:hasDeals`) и покупатель с гаражом — у его
     * машины в гараже своя сделка со счётом (20.10.2026).
     */
    public function hasDeals(): bool
    {
        // Держатель без тумблера гаража и без машины в гараже, а сделка на нём ещё идёт (счёт, договор) — тоже свои сделки (26.11.2026).
        return $this->isManager() || $this->isSuperBuyer() || ($this->holdsAsBuyer() && ($this->canGarage()
            || once(fn () => Deal::where('buyer_id', $this->id)->live()->exists())));
    }

    /**
     * Покупатель или супер-покупатель, которому админ включил гараж (20.10.2026, владелец: «у покупателей гаража быть не
     * должно, но тумблером — чтобы мы могли им тачки отдавать»). Машину ему отдают по своей цене (`garage_cars.buyer_price`),
     * закупочную он не видит нигде; поставщику платим мы, расчёта и вознаграждения нет.
     */
    public function garageBuyer(): bool
    {
        return $this->garage_enabled && ($this->isBuyer() || $this->isSuperBuyer()) && ! $this->is_demo;
    }

    /**
     * Покупатель без менеджера (21.10.2026, владелец про Лобуса: «не супер-покупатель, а покупатель, которому дали доступ к
     * продаже одной конкретной тачки»): ему отдали машину в гараж — и всё. Ни предложений, ни галереи, ни интереса, только
     * «Гараж» (`Nav`, `SiteWall`, `Offer::scopeVisibleTo`).
     */
    public function onlyGarage(): bool
    {
        return $this->hasRole(Role::Buyer) && ! $this->manager_id && ! $this->hasRole(Role::Manager, Role::SuperBuyer, Role::Admin);
    }

    /**
     * Свои покупатели (клиенты для договора): менеджер — и покупатель с гаражом, ему машину отдали продавать (26.11.2026,
     * владелец про Ананьева: «если ему что-то отдают в сделку, он может как полноценный менеджер вести сделку или гараж»).
     * Держатель заводит их только данными: ни доступа к предложениям, ни ссылки, ни групп и показов (`isManager`).
     */
    public function keepsBuyers(): bool
    {
        return ($this->isManager() && ! $this->isSuperBuyer()) || ($this->holdsAsBuyer() && $this->canGarage());
    }

    /** Держатель гаража — покупатель, а не менеджер: ему цена, а не закупочная, и чат с площадкой. */
    public function holdsAsBuyer(): bool
    {
        return ($this->isBuyer() || $this->isSuperBuyer()) && ! $this->isManager();
    }

    /**
     * Менеджер под замком (07.10.2026, владелец: ему видна заявленная — по сути закупочная): одно устройство, вход только
     * через Telegram, окно 15 минут (`Access\Lock`). Админа, совмещающего менеджера, и демо-кабинет не касается.
     */
    public function underLock(): bool
    {
        return $this->isManager() && ! $this->isAdmin() && ! $this->is_demo;
    }

    /** Чат по предложению: по роли, а покупателю — только со своим менеджером. */
    public function canChat(): bool
    {
        // Покупатель без менеджера пишет только по машине у себя в гараже — с площадкой (20.10.2026).
        return $this->roleCan('canChat') && (! $this->isBuyer() || $this->manager_id || $this->canGarage());
    }

    /** Закупки по роли; демо-кабинету закрыты — закупки настоящие. */
    public function canSeePurchases(): bool
    {
        return $this->roleCan('canSeePurchases') && ! $this->is_demo;
    }

    /**
     * Гараж по роли, а покупателю — по тумблеру (`garageBuyer`); выключили тумблер — новых машин не отдают, начатые он
     * доводит до расчёта. Демо-кабинету гаража нет.
     */
    public function canGarage(): bool
    {
        if ($this->is_demo) {
            return false;
        }

        return $this->roleCan('canGarage') || $this->garageBuyer()
            || ($this->holdsAsBuyer() && once(fn () => Car::where('manager_id', $this->id)->where('state', '!=', CarState::Settled)->exists()));
    }

    /** Менеджер покупателя — тот, чью пригласительную ссылку он открыл. */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * Заготовка покупателя (18.11.2026): нажали плитку вида («Физ. лицо», «ИП», «Юр. лицо», `Cabinet\DealController::buyerNew`), а
     * данных не внесли — имя «Новый покупатель», ФИО у контрагента пустое. Покупателем ещё не считается: задача «Укажите
     * покупателя» стоит, в списках своих её нет.
     */
    public function isBuyerDraft(): bool
    {
        return $this->name === AddPerson::UNNAMED && blank($this->party?->name);
    }

    /**
     * Значок покупателя в его строке (18.11.2026, владелец: «серую иконку человечка, организации или ИП перед именем, как в других
     * строках»): те же, что у плиток вида (`x-deal.buyer-kind`).
     */
    public function buyerIcon(): string
    {
        return ($this->party?->kind ?? PartyKind::Person)->icon();
    }

    /**
     * Реквизиты человека записаны на другого (16.12.2026, владелец по 835137/2026: у Дмитрия Макарова «на себя» стоял паспорт
     * Минаковой, счёт уходил на неё, а в строке было «Дмитрий Макаров, на себя»): ФИО стороны физлица без общих слов с именем
     * человека — это ФИО, иначе null. Строка «на себя» показывает его, чтобы чужое имя не пряталось под именем менеджера.
     */
    public function partyOtherName(): ?string
    {
        $party = $this->party;
        if (! $party || filled($party->kind) && $party->kind !== PartyKind::Person || blank($party->name)) {
            return null;
        }
        $words = fn (string $s) => array_filter(preg_split('/[\s.,]+/u', mb_strtolower(str_replace('ё', 'е', $s))), fn ($w) => mb_strlen($w) > 2);
        $mine = $words(implode(' ', [$this->name, $this->first_name, $this->last_name]));

        return array_intersect($words($party->name), $mine) === [] ? $party->name : null;
    }

    /** Покупатель словами: имя, у заготовки — вид лица («Физ. лицо», «ИП», «Юр. лицо»), а не «Новый покупатель» (18.11.2026). */
    public function buyerLabel(): string
    {
        // Организация и ИП — коротко по названию («ООО «1АВТО»», а не «ОБЩЕСТВО С ОГРАНИЧЕННОЙ ОТВЕТСТВЕННОСТЬЮ…»).
        if (in_array($this->party?->kind, [PartyKind::Company, PartyKind::Entrepreneur], true) && filled($this->party->name)) {
            return OrgName::short($this->party->name) ?: $this->party->name;
        }
        if ($this->name !== AddPerson::UNNAMED) {
            // Имя и фамилия, без отчества (18.11.2026, владелец: «отчество тут отображать не надо»).
            return filled($this->first_name) && filled($this->last_name) ? $this->first_name.' '.$this->last_name : $this->name;
        }

        return filled($this->party?->name) ? $this->party->name : ($this->party?->kind ?? PartyKind::Person)->label();
    }

    public function buyers(): HasMany
    {
        return $this->hasMany(User::class, 'manager_id')->whereJsonContains('roles', Role::Buyer->value);
    }

    /** Группы, в которых состоит покупатель. */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(BuyerGroup::class, 'buyer_group_user', 'user_id', 'group_id')->withPivot('created_at');
    }

    /** Группы покупателя id-шниками — круг видимости спрашивает их на каждый подсчёт: в запросе раз. */
    public function groupIds(): array
    {
        if ($this->relationLoaded('groups')) {
            return $this->groups->modelKeys();
        }
        $ids = fn () => $this->groups()->pluck('buyer_groups.id')->all();

        return app()->runningInConsole() ? $ids() : once($ids);
    }

    /** Группы, которые завёл менеджер. */
    public function ownGroups(): HasMany
    {
        return $this->hasMany(BuyerGroup::class, 'manager_id')->orderBy('position')->orderBy('id');
    }

    public function invites(): HasMany
    {
        return $this->hasMany(Invite::class, 'manager_id');
    }

    public function invite(): BelongsTo
    {
        return $this->belongsTo(Invite::class);
    }

    public function interests(): HasMany
    {
        return $this->hasMany(Interest::class);
    }

    /**
     * Может ли покупатель указывать этот контакт. Менеджер решает при создании
     * ссылки; у всех остальных ролей ограничений нет.
     */
    public function mayHave(string $field): bool
    {
        return ! $this->isBuyer() || in_array($field, $this->contact_fields ?? [], true);
    }

    /** Чем человек входит: логин, телефон или почта — первое, что есть. */
    public function loginLabel(): string
    {
        return $this->login ?: ($this->phone ? $this->phoneFormatted() : (string) $this->email);
    }

    public function isStaff(): bool
    {
        return $this->roleCan('isStaff');
    }

    /**
     * Почты и телефоны сотрудников CRM (админ, модератор): письмо поставщика «свяжитесь с нашим представителем Екатерина +7 909…»
     * (01.12.2026) — это наш человек, а не контакт владельца и не покупатель аукциона. @return array{emails: list<string>, phones: list<string>}
     */
    public static function staffContacts(): array
    {
        return once(function () {
            $staff = self::withRole(Role::Admin, Role::Moderator)->get(['email', 'phone']);

            return ['emails' => $staff->pluck('email')->filter()->map(fn ($e) => mb_strtolower($e))->values()->all(),
                'phones' => $staff->pluck('phone')->map(fn ($p) => Phone::normalize((string) $p))->filter()->values()->all()];
        });
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(Role::Admin);
    }

    /**
     * «Беру в работу» за менеджера (и «Уже согласился», «Берёт» доп. просьбы) сразу — админ (07.12.2026, начальник: «у модераторов
     * убрать»); модератор — у менеджера с `staff_takes` (тот же день, владелец: «для Сахиба модераторы могут нажимать, просто
     * дисклеймер им показывать», `Warnings::takeFor`), остальным он просит админа согласовать (`Offers\TakeApprovals`). Прочие
     * ответы «За менеджера: …» модератору остаются (`canEditDeals`).
     */
    public function takesForManager(?self $manager = null): bool
    {
        return $this->isAdmin() || ($manager?->staff_takes && $this->canEditDeals());
    }

    /** Модератор жмёт «Беру в работу» за этого менеджера без согласования, но с «Вы уверены?» (`Warnings::takeFor`). */
    public function takesForWarned(?self $manager): bool
    {
        return ! $this->isAdmin() && $this->takesForManager($manager);
    }

    /** Вся CRM, а не только черновики (Role::canManageCrm) — для `ability:canManageCrm` и проверок в видах. */
    public function canManageCrm(): bool
    {
        return $this->roleCan('canManageCrm');
    }

    /** Цена продажи, публикация и «Отдать» (29.12.2026): админ и модератор с галкой `CrmArea::Sale`; что можно с ТС — `Offers\Selling`. */
    public function canSell(): bool
    {
        return $this->canCrm(CrmArea::Sale);
    }

    /** Сделки для документов — сумма договора и ДКП (`Role::canEditDeals`): админ и модератор. */
    public function canEditDeals(): bool
    {
        return $this->roleCan('canEditDeals');
    }

    /**
     * Сторона площадки в гараже: админ, а в CRM — и модератор (17.11.2026, владелец: модераторам вся работа со сделками и гаражом).
     * На сайте модератор-менеджер — менеджер со своими машинами.
     */
    public function garageStaff(): bool
    {
        return $this->isAdmin() || ($this->isModerator() && Surface::current() === Surface::Crm);
    }

    public function isModerator(): bool
    {
        return $this->hasRole(Role::Moderator);
    }

    /** Раздел CRM сверх черновиков (почта): админу — всё, модератору — отмеченное. */
    public function canCrm(CrmArea $area): bool
    {
        return $this->isAdmin() || ($this->isModerator() && in_array($area->value, $this->access ?? [], true));
    }

    /**
     * Модераторы его групп, он сам — первым: их предложения он видит и правит (`Offer::visibleTo`). Без группы — один.
     *
     * @return list<int>
     */
    public function teamIds(): array
    {
        $ids = fn () => array_values(array_unique([$this->id, ...DB::table('user_group_user as mine')
            ->join('user_groups as g', fn ($j) => $j->on('g.id', '=', 'mine.group_id')->where('g.kind', UserGroup::MODERATORS))
            ->join('user_group_user as theirs', 'theirs.group_id', '=', 'mine.group_id')
            ->where('mine.user_id', $this->id)->pluck('theirs.user_id')->all()]));

        // В очереди объект живёт весь job — там считаем каждый раз, как unreadCount.
        return app()->runningInConsole() ? $ids() : once($ids);
    }

    /** id его групп в «Пользователях» (`user_group_user`, не группы покупателя) — один запрос на веб-запрос: видимость сделки спрашивает их на каждый счётчик. */
    public function userGroupIds(): array
    {
        $ids = fn () => DB::table('user_group_user')->where('user_id', $this->id)->pluck('group_id')->all();

        return app()->runningInConsole() ? $ids() : once($ids);
    }

    /** Группы человека в «Пользователях»: менеджеру — для волн показа, модератору — общие предложения (UserGroup). */
    public function userGroups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, 'user_group_user', 'user_id', 'group_id')->orderBy('position')->orderBy('name');
    }

    /** В группы видов его ролей (менеджер — волны, модератор — общие предложения), только они. Чужого вида id отбрасываются. */
    public function syncUserGroups(array $ids): void
    {
        $kinds = ($this->roles ?? collect())->map(fn (Role $r) => UserGroup::kindFor($r))->filter()->values()->all();
        $this->userGroups()->sync($kinds ? UserGroup::whereIn('kind', $kinds)->whereIn('id', array_map('intval', $ids))->pluck('id')->all() : []);
    }

    /** Почта CRM — для `ability:canCrmMail` на маршрутах. */
    public function canCrmMail(): bool
    {
        return $this->canCrm(CrmArea::Mail);
    }

    /** Сайт закрыт: внутрь — сотрудник или тот, кому доступ открыли. */
    public function isApproved(): bool
    {
        return $this->approved_at !== null || $this->isStaff();
    }

    public function isRejected(): bool
    {
        return $this->rejected_at !== null && ! $this->isApproved();
    }

    public function isPending(): bool
    {
        return ! $this->isApproved() && ! $this->isRejected();
    }

    /**
     * Работа парковки — у всех её людей, и у приёмщика (30.10.2026, владелец: «всё, что не касается денег, — свобода»):
     * заявки, приём, выдача, правка ТС и её оценочной стоимости, «✨» из документов, фото и документы, почта, вывоз,
     * отмены, контакты вендоров. Деньги — `parkMoney`; настройки (прайс, правила вендоров, парковки, люди) —
     * `isParkAdmin`; продажа — `isAdmin`.
     */
    /** Второй аккаунт того же человека (`LinkAccounts`): на своём хосте работает он (`UseLinkedAccount`). */
    public function linked(): BelongsTo
    {
        return $this->belongsTo(self::class, 'linked_user_id');
    }

    public function canManagePark(): bool
    {
        return $this->isParkAdmin() || $this->isParking();
    }

    /**
     * Даты приёма и выдачи ТС (02.11.2026, владелец: «приёмщики и Серёга тоже должны иметь право менять, как и админ»): все
     * люди парковки — администратор, управляющий, приёмщик.
     */
    public function parkDates(): bool
    {
        return $this->canManagePark();
    }

    /** Схема парковки — места и ряды (31.10.2026, владелец): администратор и управляющие, не приёмщик. Ставить ТС на места — все. */
    public function editsYardPlan(): bool
    {
        return $this->isParkAdmin() || ($this->isParking() && ! $this->park_readonly);
    }

    /** Управляющий парковкой: только park.xcar, без продаж и настроек. */
    /**
     * Город, которым ограничена парковка человека (`Park\City`): видит только его ТС, письма и счета. Пусто — весь парк;
     * у администратора парковки — всегда весь.
     */
    public function parkCity(): ?int
    {
        return City::of($this);
    }

    /** Раздел «Парковки» — тому, у кого их больше одной: управляющему одной парковки он ни к чему (владелец 09.10.2026). */
    public function seesYards(): bool
    {
        $city = $this->parkCity();

        return ! $city || count(City::yardIds($city)) > 1;
    }

    public function isParking(): bool
    {
        return $this->hasRole(Role::Parking);
    }

    /**
     * Администратор парковки — своя роль (владелец 08.10.2026): админ CRM без неё на парковку не входит, а с ней —
     * настройки парковки и её люди. У Дмитрия и Андрея она есть, у Екатерины — нет.
     */
    /**
     * «Поделиться» ТС парковки (PDF, фото, архив) — админам и всем людям парковки: администратор, управляющий, приёмщик
     * (02.11.2026, владелец: сначала админам, вечером — «Серёге и приёмщикам тоже»).
     */
    public function sharesPark(): bool
    {
        return $this->isAdmin() || $this->canManagePark();
    }

    public function isParkAdmin(): bool
    {
        return $this->hasRole(Role::ParkAdmin);
    }

    /**
     * Приёмщик (`park_readonly`, 27.10.2026, владелец: Роман в Москве и Никита в Питере «просто принимают и выдают»):
     * всё, что не деньги (30.10.2026, владелец: «касается денег — ограничить, остальное — свобода»), денег не видит —
     * только «получить N ₽ наличными» при выдаче: ни «Оплат», ни ставки, ни счетов, ни выгрузки с начислениями.
     */
    public function isParkHelper(): bool
    {
        return $this->isParking() && $this->park_readonly && ! $this->isParkAdmin();
    }

    /**
     * Главный администратор (27.10.2026, владелец): входит «Войти как» и за администраторов, а за него — никто; правят его
     * карточку, закрывают доступ и удаляют только он сам. Роль ставится только в базе — в шторке её нет (`Role::Owner`).
     */
    /** Системный пользователь «XCAR» — то, что сделал не человек (`Billing\Robot`, 21.12.2026). */
    public function isSystem(): bool
    {
        return (bool) ($this->attributes['system'] ?? false);
    }

    public function isOwner(): bool
    {
        return $this->hasRole(Role::Owner);
    }

    /** Принимает и выдаёт: вся роль «Парковка» (и приёмщик) и администратор парковки — `ability:parkHandles`. */
    public function parkHandles(): bool
    {
        return $this->isParkAdmin() || $this->isParking();
    }

    /**
     * Видит деньги парковки: ставки, начисления, долги, счета, «Оплаты», выгрузку, «Условия», договор комиссии — управляющий
     * и администратор, не приёмщик (`ability:parkMoney`). Одна дверь для видов и маршрутов.
     */
    public function parkMoney(): bool
    {
        return $this->isParkAdmin() || ($this->isParking() && ! $this->park_readonly);
    }

    /** Личная заметка к ТС на xcar.ru (18.10.2026): менеджеру, покупателю, супер-покупателю и админу; демо и проверяющему — нет. */
    public function keepsNotes(): bool
    {
        return ! $this->is_demo && ($this->isManager() || $this->isBuyer() || $this->isSuperBuyer() || $this->isAdmin());
    }

    /** Сайтовое (избранное, чаты, интересы, поддержка, поток каталога) — всем, у кого сайт есть: не только парковка, логистика или партнёр. */
    public function usesSite(): bool
    {
        return ! in_array(Surface::onlyFor($this), [Surface::Park, Surface::Logistics, Surface::Partner], true);
    }

    // -------------------------------------------------------------- поставщик

    /**
     * Поставщик (07.11.2026): сотрудник страховой своего вендора — только partner.xcar.ru, черновики вендора без закупочной
     * (`Offers\Partner\PartnerOffers`). Ни сайта, ни CRM, ни уведомлений; роль не совмещается с другими.
     */
    public function isSupplier(): bool
    {
        return $this->hasRole(Role::Supplier);
    }

    /** Вендор поставщика (CRM-вендор: «АльфаСтрахование», а не «АльфаСтрахование СПб» парковки). */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    // -------------------------------------------------------------- логистика

    /** Логист (Татьяна): вывозы в регионах — назначает своих исполнителей, вводит расстояние и цену. */
    public function isLogist(): bool
    {
        return $this->hasRole(Role::Logist);
    }

    /** Наш человек на вывозе (ООО «ПРАЙМ»): только свои задачи. */
    public function isDriver(): bool
    {
        return $this->hasRole(Role::Driver);
    }

    /** Исполнитель логиста в регионах: только свои задачи, заводит его логист. */
    public function isContractor(): bool
    {
        return $this->hasRole(Role::Contractor);
    }

    /** Чей исполнитель (логист, что его позвал). */
    public function logist(): BelongsTo
    {
        return $this->belongsTo(self::class, 'logist_id');
    }

    /** Исполнители логиста. */
    public function contractors(): HasMany
    {
        return $this->hasMany(self::class, 'logist_id');
    }

    /** Исполнители, которых видит человек: логисту — свои, админу — все исполнители логистов. */
    public static function contractorsFor(self $user): Builder
    {
        return self::withRole(Role::Contractor)->when(! $user->isAdmin() && ! $user->isModerator(), fn ($q) => $q->where('logist_id', $user->id));
    }

    /**
     * logistics.xcar.ru: админ и модераторы — всё (`leadsLogistics`, 18.10.2026); логист — свои вывозы и исполнители; наши
     * люди и исполнители логиста — свои задачи; менеджер — только когда ему поручили вывоз чужой сделки
     * (`Channel::Partner`). Свою он забирает сам — в своей сделке, логистики ему для этого не нужно.
     */
    public function canLogistics(): bool
    {
        return $this->isAdmin() || $this->isLogist() || $this->isDriver() || $this->isContractor() || $this->isModerator() || $this->carriesForLogistics();
    }

    /** Менеджер, которому поручили вывоз чужой сделки (`Channel::Partner`), — исполнитель логистики. Раз на запрос. */
    public function carriesForLogistics(): bool
    {
        return $this->isManager() && once(fn () => Transport::where('channel', Channel::Partner->value)->where('executor_id', $this->id)->exists());
    }

    /**
     * Ведёт логистику: видит все задачи вывоза, продажу и менеджера, назначает и отменяет (в том числе пачкой) — админ и
     * модераторы (18.10.2026, владелец: таблицей пользуются Катя и Лиза). Выплаты логистам — по-прежнему только админ (CRM).
     */
    public function leadsLogistics(): bool
    {
        return $this->isAdmin() || $this->isModerator();
    }

    /** Кто ведёт логистику — кому сводки и «новый вывоз» (`leadsLogistics`). */
    public function scopeLogisticsLeads($query)
    {
        return $query->withRole(Role::Admin, Role::Moderator)->whereNull('rejected_at');
    }

    /**
     * Исполнители логиста — сам логист и админ; с 26.11.2026 и модератор (владелец: «Лизе в логистике все нужные права, чтобы она
     * там работала»): все наши исполнители, как у админа (`contractorsFor`), ссылка, правка (пункт СДЭК). Оплаты им — `paysContractors`.
     */
    public function managesContractors(): bool
    {
        return $this->isAdmin() || $this->isLogist() || $this->isModerator();
    }

    /** «Оплаты» логистики (выплаты исполнителям) — админ и логист, модератору нет. */
    public function paysContractors(): bool
    {
        return $this->isAdmin() || $this->isLogist();
    }

    /** Отправка документов СДЭКом — модератору (Лизе) и админу. */
    public function sendsLogisticsDocs(): bool
    {
        return $this->isAdmin() || $this->isModerator();
    }

    /** Кто работает на парковке: администраторы парковки и управляющие — список «Кто ведёт», уведомления, закрытие месяца. */
    public function scopeParkStaff($query)
    {
        return $query->withRole(Role::ParkAdmin, Role::Parking);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    /** Парковка — администраторам парковки и управляющим; админу CRM без роли «Администратор парковки», менеджерам и прочим — нет. */
    public function canAccess(Section $section): bool
    {
        return $section === Section::Park && ($this->isParkAdmin() || $this->isParking());
    }

    /** Не отписался от писем (ссылка в письме, галка «Письма о событиях» у админа). Что слать — `wantsMailFor`. */
    public function wantsMail(): bool
    {
        return ($this->notification_settings['mail'] ?? true) !== false;
    }

    /** Почта подтверждена: только на неё уходят уведомления и письма безопасности (06.11.2026). */
    public function mailVerified(): bool
    {
        return $this->email && $this->email_verified_at;
    }

    /**
     * Уведомления этой категории — на почту (06.11.2026, владелец: «только по очень важным вещам», по умолчанию выключено):
     * человек сам включил категорию (`notification_settings.mail_on`, из `Categories::mail`), почта подтверждена, не отписан.
     */
    public function wantsMailFor(string $category): bool
    {
        return $this->mailVerified() && $this->wantsMail() && in_array($category, $this->notification_settings['mail_on'] ?? [], true)
            && array_key_exists($category, Categories::mail($this));
    }

    /** Звук важных уведомлений в приложении — по умолчанию включён. */
    public function wantsSound(): bool
    {
        return ($this->notification_settings['sound'] ?? true) !== false;
    }

    /** Категория уведомлений не выключена (Notifications\Categories). */
    public function wants(string $category): bool
    {
        return ! in_array($category, $this->notification_settings['off'] ?? [], true);
    }

    /** Тихие часы включены и сейчас ночь по Москве: пуш не шлём, лента и почта работают. */
    public function quietHours(): bool
    {
        if (! ($this->notification_settings['quiet'] ?? false)) {
            return false;
        }
        $h = (int) now('Europe/Moscow')->format('G');

        return $h >= 22 || $h < 8;
    }

    /** Telegram привязан и не выключен в настройках уведомлений. */
    /** Telegram привязан и включён; с категорией — она ещё и не выключена «в Telegram» (`telegram_off`, Categories::telegram). */
    public function wantsTelegram(?string $category = null): bool
    {
        $s = $this->notification_settings ?? [];

        return $this->telegram_chat_id !== null && ($s['telegram'] ?? true) !== false
            && ($category === null || ! in_array($category, $s['telegram_off'] ?? [], true));
    }

    /**
     * Тема × канал (19.11.2026, `Categories::topics`): тема `$topic` в канал `push` или `telegram` не выключена
     * (`push_off`, `telegram_off`; прежний `off` выключал оба). Критичная тема с обоими выключенными — всё равно в оба: экран
     * последний тумблер не даёт снять, это страховка от старых настроек. Тема не из списка — включена.
     */
    public function wantsVia(string $topic, string $channel, bool $critical = false): bool
    {
        $s = $this->notification_settings ?? [];
        $off = fn (string $ch) => in_array($topic, $s[$ch.'_off'] ?? [], true) || in_array($topic, $s['off'] ?? [], true);
        if (! $off($channel)) {
            return true;
        }
        if (! $critical) {
            return false;
        }
        // Критичное: выключен этот канал — идёт сюда, если другого нет (Telegram не привязан или выключен) или он тоже выключен.
        $other = $channel === 'push' ? 'telegram' : 'push';
        $otherWorks = $other === 'push' || ($this->telegram_chat_id !== null && ($s['telegram'] ?? true) !== false);

        return ! $otherWorks || $off($other);
    }

    /**
     * Подключить Telegram можно: менеджеру, его покупателю и супер-покупателю (12.10.2026: машины от менеджера и чат),
     * админу, модератору (вход в CRM, новое из писем) и парковке без привязки. Не за человека —
     * админ привязал бы свой чат к чужому аккаунту.
     */
    public function canLinkTelegram(): bool
    {
        return ($this->isManager() || $this->isBuyer() || $this->isSuperBuyer() || $this->isAdmin() || $this->isModerator() || $this->isParking() || $this->isParkAdmin() || $this->isLogist() || $this->isDriver() || $this->isContractor()) && $this->telegram_chat_id === null && ! $this->is_demo
            && app(Bot::class)->username() !== null;
    }

    /**
     * Привязать по-настоящему можно только свой Telegram: под «Войти как» админ видит всё, что видит человек,
     * но шторка в Telegram не ведёт — иначе к чужому аккаунту привязался бы Telegram админа (решение владельца 01.10.2026).
     */
    public function linksOwnTelegram(): bool
    {
        return ! Impersonation::active();
    }

    /**
     * Пуши потеряны (30.11.2026, Макаров: подписка истекла 13.11, и две недели пуши молча не шли): человек их включал,
     * а живой подписки не осталось ни одной. Страница отдаёт это мета-тегом `push-lost` — телефон подписывается заново
     * (`push-sync.js`) или открывает окно «Уведомления отключились» (`push_offer_controller`).
     */
    public function pushLost(): bool
    {
        // Раз на запрос: страница спрашивает дважды (мета-тег и окно), это на каждой странице (20.12.2026).
        $id = $this->id;

        return ($this->notification_settings['push'] ?? null) === true && ! $this->is_demo
            && once(fn () => ! Subscription::where('user_id', $id)->whereNull('failed_at')->exists());
    }

    /**
     * Когда шторка подключения открывается сама (решение владельца 30.09.2026):
     * intro — один раз за всё время при входе; менеджеру и супер-покупателю без Telegram и без пушей — раз в сутки, пока не
     * подключит (21.10.2026, владелец: «менеджеры не видят, когда приходят новые машины»); bid — после подтверждения ценой
     * (покупателю — после интереса), не чаще раза в неделю и не больше трёх раз; card — карточка в «Сделках», пока не скрыли.
     * Отметки ставит TelegramController::seen.
     *
     * @return list<'intro'|'bid'|'card'>
     */
    public function telegramMoments(): array
    {
        $s = $this->notification_settings ?? [];
        $bidAt = $s['telegram_bid_at'] ?? null;
        $hidden = $s['telegram_card_hidden'] ?? null;
        $introAt = $s['telegram_intro'] ?? null;
        $unreached = fn () => $this->hasRole(Role::Manager, Role::SuperBuyer) && ! $this->telegram_chat_id
            && ! Subscription::where('user_id', $this->id)->whereNull('failed_at')->exists();

        return array_values(array_filter([
            empty($introAt) || (now()->subDay()->greaterThan($introAt) && $unreached()) ? 'intro' : null,
            ($s['telegram_bid_n'] ?? 0) < 3 && (! $bidAt || now()->subDays(7)->greaterThan($bidAt)) ? 'bid' : null,
            ! $hidden || now()->greaterThan($hidden) ? 'card' : null,
        ]));
    }

    /**
     * Карточка «Не пропускайте вывозы / заявки» над списком логистики и парковки (`x-reach.card`, 20.10.2026: у логиста и
     * управляющих не было ни Telegram, ни пушей — уведомления лежали только в колокольчике). Кому она: логистика и
     * парковка без админов CRM; «×» — `reach_hidden`: `never` или дата, до которой не предлагать.
     */
    public function offersReach(bool $force = false): bool
    {
        if ($this->is_demo || Impersonation::active() || $this->isAdmin()
            || ! ($this->isLogist() || $this->isContractor() || $this->isDriver() || $this->isParking() || $this->isParkAdmin())) {
            return false;
        }
        $hidden = ($this->notification_settings ?? [])['reach_hidden'] ?? null;

        // `?reach=1` — ссылка из «Инструкции для подключения» (`x-users.reach`): показать, даже если скрыли.
        return $force || ($hidden !== 'never' && (! $hidden || now()->greaterThan($hidden)));
    }

    /** Подписанная ссылка «не присылать на почту» — работает без входа. */
    /** «Забыл пароль» — с боевого ящика: системный мейлер на проде выключен. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new PasswordResetLetter($token));
    }

    public function unsubscribeUrl(): string
    {
        return URL::signedRoute('mail.unsubscribe', ['user' => $this->id]);
    }

    /**
     * Уведомления этого приложения (`data.surface`): парковка — только свои строки (владелец, 05.10.2026), CRM — свои и
     * общие, сайт — только общие: то, что ведёт в CRM, на сайте не показываем (08.10.2026). Вне запроса хост называют
     * явно (пуш — по хосту подписки).
     */
    public function noticesHere(?Surface $surface = null)
    {
        return match ($surface ?? Surface::current()) {
            Surface::Park => $this->notifications()->where('data->surface', 'park'),
            Surface::Logistics => $this->notifications()->where('data->surface', 'logistics'),
            Surface::Crm => $this->notifications()->where(fn ($q) => $q->whereNull('data->surface')->orWhere('data->surface', 'crm')),
            Surface::Site => $this->notifications()->whereNull('data->surface'),
            Surface::Partner => $this->notifications()->where('data->surface', 'partner'),
            // У XCAR Chat ленты уведомлений нет: число на значке — непрочитанные чаты (`Nav::badges`).
            Surface::Chat => $this->notifications()->where('data->surface', 'chat'),
            // И у XCAR Mail: на значке — непрочитанные «Входящие».
            Surface::Mail => $this->notifications()->where('data->surface', 'mail'),
            // И у XCAR Pay: на значке — что ждёт в «Оплатах».
            Surface::Pay => $this->notifications()->where('data->surface', 'pay'),
            // XCAR Tasks (29.11.2026) — лента основного приложения человека: сотруднику CRM, менеджеру сайта.
            Surface::Tasks => $this->noticesHere(TasksView::feed($this)),
        };
    }

    /** Непрочитанные уведомления; в запросе считаются раз — их читают значок приложения, шапка и таб-бар. */
    public function unreadCount(?Surface $surface = null): int
    {
        $count = fn () => $this->noticesHere($surface)->whereNull('read_at')->count();

        // В очереди объект человека живёт весь job — там считаем каждый раз (значок пуша после нового уведомления).
        return app()->runningInConsole() || $surface ? $count() : once($count);
    }

    /**
     * Число на значке приложения (и «(3)» в названии вкладки). На сайте — только новые сообщения в чатах и сделки, где ход
     * за ним (21.10.2026, владелец: «если там будет слишком много, взгляд замылится»; уведомления ленты и новые предложения —
     * не сюда): `/deals/asks` и гаражные просьбы `/garage` из `Nav::badges`. В CRM — уведомления и чаты; у парковки и
     * логистики чатов нет.
     */
    public function badgeCount(?Surface $surface = null): int
    {
        $here = $surface ?? Surface::current();
        if ($here === Surface::Site) {
            // Только эти два запроса, а не весь таб-бар: значок считается и на каждый пуш в очереди.
            $asks = Nav::asks($this);

            // «Сделки» считают и гаражные (02.11.2026) — гаражные отдельно прибавляются только тому, у кого «Сделок» нет.
            $deals = $this->isManager() || $this->isSuperBuyer();

            return $this->unreadChats(platform: false) + ($deals ? $asks['deals'] : 0)
                + (! $deals && $this->holdsAsBuyer() && $this->canGarage() ? $asks['garage'] : 0);
        }

        // XCAR Chat — только чаты: сотруднику и площадки, как в CRM.
        if ($here === Surface::Chat) {
            return $this->unreadChats(platform: Chat::staffView($this));
        }

        // XCAR Mail — непрочитанные «Входящие», то же число, что у «Почты» в таб-баре CRM.
        if ($here === Surface::Mail) {
            return $this->canCrmMail() ? Boxes::unreadCount(Scope::Offers) : 0;
        }

        // XCAR Pay — сотруднику то же число, что у «Оплат» в таб-баре CRM (проверить «Пришли?», не прошла по ссылке, выплаты),
        // менеджеру — сколько его счетов ждут оплаты.
        if ($here === Surface::Pay) {
            if (PayView::staff($this)) {
                return MoneyController::todo(dealsOnly: ! $this->canManageCrm());
            }

            // Менеджеру — то же, что у его разделов «Комиссии» и «ДКП».
            return $this->hasDeals() ? MoneyBook::ownToPay($this) : 0;
        }

        // XCAR Tasks — задачи «просрочено + сегодня» (13.12.2026, владелец), лента — своим числом во вкладке.
        if ($here === Surface::Tasks) {
            return \App\Tasks\Counts::of($this)['now'];
        }

        // Чаты площадки — работа CRM: на значке сайта их нет (08.10.2026).
        // На парковке и в логистике чатов нет — их непрочитанное в значок приложения не идёт.
        return $this->unreadCount($surface) + (in_array($here, [Surface::Park, Surface::Logistics, Surface::Partner], true) ? 0 : $this->unreadChats(platform: $here === Surface::Crm));
    }

    /** Непрочитанное в чатах: свои чаты и чаты покупателей, где человек — вторая сторона; сотруднику — и площадки. */
    public function unreadChats(bool $platform = true): int
    {
        $staff = $this->canEditDeals() && $platform;
        // Свои чаты — и у сотрудника: его лички (22.11.2026, `Chats\Direct`).
        $own = $this->canChat() || $this->canEditDeals();
        if (! $staff && ! $own) {
            return 0;
        }

        // Одним запросом (было три суммы), в запросе — раз: его читают значок приложения, шапка и таб-бар.
        $sum = function () use ($staff, $own) {
            $sums = Chat::query()
                ->where(fn ($q) => $q
                    ->when($own, fn ($q) => $q->where('user_id', $this->id)->orWhere('manager_id', $this->id))
                    ->when($staff, fn ($q) => $q->orWhereNull('manager_id')))
                ->selectRaw('coalesce(sum(case when user_id = ? then unread_for_user end), 0) as mine,
                    coalesce(sum(case when manager_id = ? then unread_for_staff end), 0) as buyers,
                    coalesce(sum(case when manager_id is null then unread_for_staff end), 0) as platform', [$this->id, $this->id])
                ->toBase()->first();

            return ($own ? (int) $sums->mine + (int) $sums->buyers : 0) + ($staff ? (int) $sums->platform : 0);
        };

        return app()->runningInConsole() ? $sum() : once($sum);
    }

    /** Сколько личек с непрочитанным у человека (`Chats\Direct`) — к числу «Чатов» CRM, где чаты площадки общие на всех. */
    public function unreadDirectChats(): int
    {
        $count = fn () => Chat::whereNull('offer_id')->whereNotNull('manager_id')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('user_id', $this->id)->where('unread_for_user', '>', 0))
                ->orWhere(fn ($q) => $q->where('manager_id', $this->id)->where('unread_for_staff', '>', 0)))
            ->count();

        return app()->runningInConsole() ? $count() : once($count);
    }

    /** Сколько полных дней не заходил (по отметке «в сети»); null — ни разу. Неделя и больше — красным в «Пользователях». */
    public function awayDays(): ?int
    {
        return $this->seen_at ? (int) $this->seen_at->copy()->startOfDay()->diffInDays(today()) : null;
    }

    /** «в сети» — был здесь только что; иначе когда: «в сети 12:40», «в сети вчера», «в сети 12 сен». */
    public function seenLabel(): ?string
    {
        $at = $this->seen_at;
        if (! $at) {
            return null;
        }
        if ($at->gt(now()->subMinutes(2))) {
            return 'в сети';
        }

        return 'в сети '.match (true) {
            $at->isToday() => $at->format('H:i'),
            $at->isYesterday() => 'вчера',
            default => Ago::day($at),
        };
    }

    /** Подпись ключа в связке устройства: почта, телефон или логин и имя. Пакет ждёт строки, а почты может не быть. */
    public function webAuthnData(): WebAuthnData
    {
        $handle = $this->email ?: ($this->phone ? $this->phoneFormatted() : (string) $this->login);

        return WebAuthnData::make($handle, $this->name ?: $handle);
    }

    public function phoneFormatted(): string
    {
        return $this->phone ? Phone::format($this->phone) : '';
    }

    // -------------------------------------------------------------- имя и аватар

    /**
     * Имя в строках, капсулах и подписях — полностью, «Иван Петров» (05.11.2026, владелец: «раздражает везде писать только
     * первую букву фамилии — сотрудников много, их по фамилиям и называют»). Было «Иван П.». Длинное режет вёрстка (`truncate`).
     */
    public function shortName(): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $this->name));
    }

    /** «Иван» — обращение в приветствии. */
    public function firstName(): string
    {
        return preg_split('/\s+/', trim($this->name))[0] ?? $this->name;
    }

    /** Одна-две буквы для кружка без фото. */
    public function initials(): string
    {
        $parts = array_slice(preg_split('/\s+/', trim($this->name)) ?: [], 0, 2);

        return mb_strtoupper(implode('', array_map(fn ($p) => mb_substr($p, 0, 1), $parts))) ?: '·';
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')->useDisk('media')->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')->fit(Fit::Crop, 128, 128)->format('webp')->nonQueued();
    }

    /** Жадная загрузка аватара для списков людей: без неё каждый кружок — свой запрос. `$path` — 'media', 'user.media'. */
    public static function withAvatar(string $path = 'media'): array
    {
        return [$path => fn ($m) => $m->where('collection_name', 'avatar')];
    }

    public function avatarUrl(): ?string
    {
        return MediaUrl::first($this, 'avatar', 'thumb');
    }
}
