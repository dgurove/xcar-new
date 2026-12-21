<?php

namespace App\Park;

use App\Billing\Charge;
use App\Billing\Invoice;
use App\Cars\Settlement;
use App\Mail\Account;
use App\Mail\Candidate;
use App\Mail\Message;
use App\Mail\Scope;
use App\Support\Surface;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Город парковки — граница того, что видит управляющий (владелец 09.10.2026: у Питера свой управляющий, он видит только
 * свою парковку и письма питерской Альфы, московские — только Москву, весь парк — администраторы парковки).
 *
 * Город ТС и цепочки «Из писем» хранится с источником (`city_id`, `city_source`) и решается одной дверью `CityGuess`:
 * парковка, решение человека, адрес в письме, контакт, история отправителя, вендор; пусто — не уверены, видна всем.
 * Ветка — город своей ТС или цепочки, без них — вендора (`vendorIds`); счёт — по ТС своих строк. Человек с городом (`users.park_city_id`) видит только его: области
 * `SCOPE` у ТС, заявок, веток, цепочек и счетов включаются им самим (`viewing`); очереди, расписание и разбор писем
 * идут без вошедшего — для них города нет.
 */
final class City
{
    public const SCOPE = 'park-city';

    private static ?int $moscow = null;

    /** Глубина `unscoped`: внутри — служебная работа (приём почты, привязка писем, уникальность), город не режет. */
    private static int $paused = 0;

    /** @var list<int>|null ящики парковки — на процесс, их набор меняется раз в год */
    private static ?array $parkAccounts = null;

    /**
     * Служебная работа в запросе управляющего с городом — без областей: приём почты («Проверить почту»), разбор письма,
     * цепочки, привязка веток и предложений, проверки уникальности должны видеть весь парк, иначе плодят вторые ветки
     * и цепочки или привязывают не всё. Город — граница просмотра, а не данных.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function unscoped(callable $fn): mixed
    {
        self::$paused++;
        try {
            return $fn();
        } finally {
            self::$paused--;
        }
    }

    /** Основной город: ТС и письма без парковки и без вендора с парковкой — его. */
    public static function main(): ?int
    {
        return self::$moscow ??= Settlement::where('name', 'Москва')->where('region_id', 77)->orderBy('id')->value('id');
    }

    /** Город, которым ограничен человек; null — весь парк. Администратору парковки — всегда весь. */
    public static function of(?User $user): ?int
    {
        return $user && $user->park_city_id && ! $user->isParkAdmin() ? (int) $user->park_city_id : null;
    }

    /**
     * Город вошедшего — только уже поднятого из сессии (`hasUser`): проверка не должна запускать вход. И только на
     * парковке (05.11.2026: Роман Корабельников — менеджер и управляющий Москвы — платил на xcar.ru по своей ссылке, счёт
     * без ТС парковки область прятала, «Оплатить» падало «ошибкой ЮKassa»): на сайте и в CRM он не управляющий.
     */
    public static function viewing(): ?int
    {
        return self::$paused === 0 && Auth::hasUser() && Surface::current() === Surface::Park ? self::of(Auth::user()) : null;
    }

    /**
     * Город писем вендора без своей парковки у отправителя (27.10.2026, владелец: «если не уверены, к какому городу заявка,
     * — пусть и там и там»): парковка вендора по умолчанию; без неё — город, где его ТС стояли; стояли в разных (ВСК —
     * Москва и Питер) — null: не уверены, ТС видна управляющим всех городов, пока её не примут на парковку. Вендор не узнан
     * или новый, без истории, — тоже null (21.12.2026, владелец: «чтобы не было, что письмо для Питера пришло, а он его не
     * видит, — это катастрофа»; до того такое шло только Москве).
     */
    public static function vendorCity(?int $vendorId): ?int
    {
        if (! $vendorId) {
            return null;
        }
        if ($home = self::ofVendor($vendorId)) {
            return $home;
        }
        $cities = self::vendorCities()[$vendorId] ?? [];

        return count($cities) === 1 ? $cities[0] : null;
    }

    /**
     * Признаки города в тексте письма (21.12.2026, владелец: питерское письмо не должно уйти только в Москву). Сейчас — только
     * Питер: город, адрес, Ленобласть, пригороды, наша парковка, госномер 78/98/178/198/47/147, номер убытка Альфы «78xx/046/»
     * (на проде 321 питерская ТС против 5 московских). Нет голого «ленинградск» («Ленинградское шоссе» — Москва) и городов-фамилий
     * (Пушкин, Ломоносов). Признак не решает город сам: догадку другого города он делает «не уверены» (`CityGuess::letters`), а
     * ветку открывает и этому городу (`mail_threads.mark_city_id`, `threads`). @return list<int>
     */
    public static function marks(string $text): array
    {
        $text = mb_strtolower($text);
        if (trim($text) === '') {
            return [];
        }
        $found = [];
        foreach (self::MARKS as $name => $patterns) {
            $city = array_search($name, self::options(), true);
            if ($city === false) {
                continue;
            }
            foreach ($patterns as $re) {
                if (preg_match($re, $text) === 1) {
                    $found[] = (int) $city;
                    break;
                }
            }
        }

        return $found;
    }

    /** Признаки — по имени города парковки (`options`), текст уже строчными. */
    private const MARKS = [
        'Санкт-Петербург' => [
            '/петербург|(?<!\p{L})питер|(?<!\p{L})(?:спб|с-пб|с\.\s?-?пб)(?!\p{L})/u',
            '/ленинградск\p{L}*\s+обл|ленобл|(?<!\p{L})лен\.\s?обл/u',
            '/(?<!\p{L})(?:колпино|гатчин|всеволожск|кудрово|мурино|шушар|парголово|сестрорецк|петергоф|кронштадт|красное\s+село|тосно|выборг)/u',
            '/краснопутиловск|пулковск/u',
            // Госномер: буква, три цифры, две буквы, регион — кириллица и похожая латиница, не кусок VIN.
            '/(?<![\p{L}\d])[авекмнорстухabekmhopctyx]\s?\d{3}\s?[авекмнорстухabekmhopctyx]{2}\s?(?:78|98|178|198|47|147)(?!\d)/u',
            '/(?<![\p{L}\d])78[\da-zа-я]{2}\/046\//u',
        ],
    ];

    /** Текст письма для признаков: тема, текст (или HTML без тегов), имена вложений, поля разбора. */
    public static function textOf(Message $m): string
    {
        $body = (string) ($m->text_body ?: strip_tags((string) $m->html_body));
        $fields = collect(['city', 'address', 'from_address', 'pickup_address', 'plate', 'claim_ref'])->map(fn ($k) => $m->field($k))->filter(fn ($v) => is_scalar($v))->implode(' ');
        $files = $m->relationLoaded('attachments') ? $m->attachments->pluck('filename') : $m->attachments()->pluck('filename');

        return implode(' ', [(string) $m->subject, $body, $fields, $files->implode(' ')]);
    }

    /** Письмо стороны вендора (их или пересланное сотрудником) — его признаки; наше — нет: свои ответы цитируют их. @return list<int> */
    public static function marksOf(Message $m): array
    {
        return ! $m->isOurs() || $m->isForwardedByStaff() ? self::marks(self::textOf($m)) : [];
    }

    /** @return array<int, list<int>> вендор → города, где его ТС стояли на парковке */
    private static function vendorCities(): array
    {
        return once(fn () => DB::table('park_vehicles')->whereNotNull('yard_id')->whereNotNull('vendor_id')->whereNotNull('city_id')
            ->distinct()->get(['vendor_id', 'city_id'])->groupBy('vendor_id')->map(fn ($g) => $g->pluck('city_id')->map(fn ($c) => (int) $c)->all())->all());
    }

    /** Город вендора — его парковки по умолчанию; null — нет такой (письма такого вендора — основного города). */
    public static function ofVendor(?int $vendorId): ?int
    {
        if (! $vendorId) {
            return null;
        }
        $city = DB::table('vendors')->join('park_yards', 'park_yards.id', '=', 'vendors.home_yard_id')->where('vendors.id', $vendorId)->value('park_yards.settlement_id');

        return $city ? (int) $city : null;
    }

    /** Город счёта: его ТС, иначе вендора-плательщика реестра, иначе основной. */
    public static function ofInvoice(Invoice $i): ?int
    {
        $vehicle = $i->vehicle_id ? Vehicle::withoutGlobalScope(self::SCOPE)->whereKey($i->vehicle_id)->value('city_id') : null;

        return $vehicle ? (int) $vehicle : (self::ofVendor(Vendor::where('party_id', $i->party_id)->value('id')) ?? self::main());
    }

    /** Вендоры, чьи письма относятся к городу (`vendorCity`): его город или не уверены — тогда ко всем. @return list<int> */
    public static function vendorIds(int $city): array
    {
        return once(fn () => DB::table('vendors')->pluck('id')->filter(fn ($id) => in_array(self::vendorCity((int) $id), [$city, null], true))->values()->all());
    }

    /** @return list<int> парковки, которые человек видит: его города или все */
    public static function yardIdsOf(?User $user): array
    {
        $city = self::of($user);

        return $city ? self::yardIds($city) : Yard::withoutGlobalScope(self::SCOPE)->pluck('id')->all();
    }

    /** @return list<int> парковки города */
    public static function yardIds(int $city): array
    {
        return Yard::withoutGlobalScope(self::SCOPE)->where('settlement_id', $city)->pluck('id')->all();
    }

    /**
     * Куда перевести ТС из её города: парковки других городов и «город, парковка не известна» (`Actions\Transfer`).
     * Пусто — город один. @return array<string, string>
     */
    public static function transferTargets(Vehicle $vehicle): array
    {
        $out = [];
        foreach (self::options() as $city => $name) {
            if ($city === (int) $vehicle->city_id) {
                continue;
            }
            foreach (Yard::withoutGlobalScope(self::SCOPE)->where('settlement_id', $city)->where('is_active', true)->orderBy('name')->get() as $yard) {
                $out['y:'.$yard->id] = $name.', '.$yard->name;
            }
            $out['c:'.$city] = $name.', парковка не известна';
        }

        return $out;
    }

    /** Подпись города для людей: «Москва», «Санкт-Петербург». */
    public static function name(?int $city): ?string
    {
        return $city ? once(fn () => Settlement::whereKey($city)->value('name')) : null;
    }

    /** Города, где есть парковки, — выбор в ссылке и у человека. @return array<int, string> */
    public static function options(): array
    {
        return once(fn () => Settlement::whereIn('id', Yard::withoutGlobalScope(self::SCOPE)->whereNotNull('settlement_id')->select('settlement_id'))->orderBy('name')->pluck('name', 'id')->all());
    }

    // Области по городу: каждая вешается моделью в `booted` и молчит без города у вошедшего.

    /** ТС города — и ТС без города (не уверены, `vendorCity`): её видят все, пока не примут на парковку. */
    public static function vehicles(Builder $q, int $city): void
    {
        $column = $q->getModel()->qualifyColumn('city_id');
        $q->where(fn ($w) => $w->where($column, $city)->orWhereNull($column));
    }

    /**
     * «Заявки» одного города у человека, который видит весь парк (`users.park_requests_city_id`, 05.11.2026, Сергей: питерские
     * заявки не его, счета и акты — по обоим городам). Только список и его числа; ТС, счета, почта и окно заявки — как были.
     * Заявки ТС без города (не уверены, `vendorCity`) остаются у всех.
     */
    public static function requestsList(Builder $q, ?User $user): Builder
    {
        $city = $user && ! self::of($user) ? $user->park_requests_city_id : null;

        return $q->when($city, fn ($w) => $w->whereIn($q->getModel()->qualifyColumn('vehicle_id'),
            Vehicle::withoutGlobalScope(self::SCOPE)->where(fn ($v) => $v->where('city_id', $city)->orWhereNull('city_id'))->select('id')));
    }

    public static function requests(Builder $q, int $city): void
    {
        $q->whereIn($q->getModel()->qualifyColumn('vehicle_id'), Vehicle::query()->select('id'));
    }

    /** Ветки парковки — своей ТС, своей цепочки или, без них, вендора города; ветки CRM этой областью не трогаются. */
    public static function threads(Builder $q, int $city): void
    {
        $t = $q->getModel();
        $park = self::$parkAccounts ??= Account::where('scope', Scope::Park)->pluck('id')->all();
        $q->where(fn ($w) => $w->whereNotIn($t->qualifyColumn('account_id'), $park ?: [0])
            // Признак города в письмах ветки (`marks`) открывает её этому городу, чья бы ни была ТС (21.12.2026).
            ->orWhere($t->qualifyColumn('mark_city_id'), $city)
            ->orWhereIn($t->qualifyColumn('vehicle_id'), Vehicle::query()->select('id'))
            ->orWhere(fn ($n) => $n->whereNull($t->qualifyColumn('vehicle_id'))->where(fn ($c) => $c
                ->whereIn($t->qualifyColumn('candidate_id'), Candidate::query()->select('id'))
                ->orWhereIn($t->qualifyColumn('vendor_id'), self::vendorIds($city))
                // Вендор не узнан: основной город видит всё, остальные — всё, кроме служебного (рассылки, вход в почту,
                // бухгалтерия, отказ сервера). Без цепочки: у неё свой город (`candidates`).
                ->orWhere(fn ($u) => $u->whereNull($t->qualifyColumn('vendor_id'))
                    ->when($city !== self::main(), fn ($s) => $s->whereNull($t->qualifyColumn('candidate_id'))
                        ->whereRaw('coalesce('.$t->qualifyColumn('last_intent').", '') not in ('auto', 'billing', 'bounce')")
                        ->whereExists(fn ($m) => $m->selectRaw('1')->from('mail_messages')->whereColumn('mail_messages.thread_id', $t->qualifyColumn('id'))
                            ->where('mail_messages.direction', 'in')))))));
    }

    /**
     * Цепочки «Из писем» парковки — своей ТС, без неё — свой город (`mail_candidates.city_id`, ставит свёртка через
     * `CityGuess`; пусто — не уверены, видна всем); цепочки CRM этой областью не трогаются.
     */
    public static function candidates(Builder $q, int $city): void
    {
        $c = $q->getModel();
        $q->where(fn ($w) => $w->where($c->qualifyColumn('scope'), '!=', Scope::Park->value)
            ->orWhereIn($c->qualifyColumn('vehicle_id'), Vehicle::query()->select('id'))
            ->orWhere(fn ($n) => $n->whereNull($c->qualifyColumn('vehicle_id'))->where(fn ($v) => $v
                ->where($c->qualifyColumn('city_id'), $city)->orWhereNull($c->qualifyColumn('city_id')))));
    }

    /** Счета: своей ТС, без ТС (реестр, покупатель, комитент) — по ТС своих строк: реестр видит город его машин. */
    public static function invoices(Builder $q, int $city): void
    {
        $i = $q->getModel();
        $q->where(fn ($w) => $w->whereIn($i->qualifyColumn('vehicle_id'), Vehicle::query()->select('id'))
            ->orWhere(fn ($n) => $n->whereNull($i->qualifyColumn('vehicle_id'))
                ->whereIn($i->qualifyColumn('id'), Charge::whereIn('vehicle_id', Vehicle::query()->select('id'))->whereNotNull('invoice_id')->select('invoice_id'))));
    }
}
