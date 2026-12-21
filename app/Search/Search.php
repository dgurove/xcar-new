<?php

namespace App\Search;

use App\Billing\Acquiring\PayLink;
use App\Billing\Invoice;
use App\Garage\Car as GarageCar;
use App\Http\Admin\MoneyController;
use App\Http\Admin\MoneyLinks;
use App\Logistics\Transport;
use App\Mail\Account;
use App\Mail\Candidate;
use App\Mail\CandidateState;
use App\Mail\Scope;
use App\Mail\Thread;
use App\Offers\Deal;
use App\Offers\LegacyClaim;
use App\Offers\Offer;
use App\Park\Vehicle;
use App\Support\Ago;
use App\Support\Money;
use App\Support\Surface;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Support\Collection;

/**
 * Поиск в шапке — одна выдача на три хоста (10.10.2026, владелец: «поиск должен быть прям охуенным», «чтобы находил, что
 * номер есть в таблице Кати и просто не заведён»). Группы: ТС — строка на машину, где бы она ни была (предложение, ТС
 * парковки, таблица Кати, цепочка «Из писем», сделка и гараж менеджера), дальше люди, деньги, вендоры, чаты, письма.
 * Что кому видно — те же двери, что у списков (`inCrm`, `siteList`, `Surface::opensFor`, область города парковки,
 * `canCrmMail`, `canManageCrm`); ищут те же скоупы, что лупы списков.
 */
final class Search
{
    /** Строк группы во «Все» раздела «Поиск» (`Results`): ТС, письма, остальные. */
    public const CARS = 8;

    public const LETTERS = 3;

    public const ROWS = 5;

    /**
     * Строк группы всего — вкладка группы показывает все, число во вкладке — сколько их, при упоре «50+» (18.12.2026, раздел
     * «Поиск»: вкладки выдачи). Письма — свой упор: полнотекст по почте самый тяжёлый запрос выдачи.
     */
    public const LIMIT = 50;

    public const MAIL = 20;

    /** @return array<string, array{title: string, rows: list<Hit>, limit?: int, more?: array{label: string, href: string}}> */
    public static function for(User $user, Term $t, Surface $surface): array
    {
        return self::run($user, $t, $surface)[0];
    }

    /**
     * Выдача и запрос, по которому она нашлась (18.12.2026, владелец: «не находит»). По всем словам пусто — ещё проход без
     * слов, которых нет нигде (`Term::relaxed`: вставили карточку с городом и ценой, «BMW 5 серии, 2019»), потом в другой
     * раскладке (`Term::swapped`: «еутуе» — tenet). Каждый проход — только когда прошлый пуст, запрос правда другой и
     * машина под его слова вообще есть (`CarWords::any`): найденное с первого раза не дороже, чем было, а пустое — на
     * несколько лёгких запросов. «Все ›» групп ведут на запрос, по которому нашлось.
     *
     * @return array{0: array<string, array{title: string, rows: list<Hit>, more?: array{label: string, href: string}}>, 1: Term}
     */
    public static function run(User $user, Term $t, Surface $surface): array
    {
        if ($t->blank() || ! in_array($surface, [Surface::Crm, Surface::Park, Surface::Logistics, Surface::Site], true)) {
            return [[], $t];
        }
        $groups = self::groups($user, $t, $surface);
        foreach ([fn () => $t->relaxed(CarWords::found(...)), fn () => $t->swapped()] as $next) {
            if ($groups === [] && ($other = $next()) && CarWords::any($other) && ($groups = self::groups($user, $other, $surface)) !== []) {
                return [$groups, $other];
            }
        }

        return [$groups, $t];
    }

    private static function groups(User $user, Term $t, Surface $surface): array
    {
        return array_filter(match ($surface) {
            Surface::Crm => self::crm($user, $t),
            Surface::Park => self::park($user, $t),
            Surface::Logistics => self::logistics($user, $t),
            Surface::Site => self::site($user, $t),
            // У партнёра поиска в шапке нет: лупа его списка ищет только в его черновиках (`PartnerOffers`).
            Surface::Partner, Surface::Chat, Surface::Mail, Surface::Pay, Surface::Tasks => [],
        }, fn ($g) => $g['rows'] !== []);
    }

    private static function crm(User $user, Term $t): array
    {
        $admin = $user->canManageCrm();
        $cars = new Cars($t);
        $offers = Offer::inCrm($user)->notEmptyDraft()->searchCrm($t)
            ->with(['deal.buyer', 'garageCar.manager', 'parkVehicle.yard'])->latest('updated_at')->limit(self::LIMIT)->get()
            // Машина в гараже — сразу к «Гаражу» (`Offer::crmPath`); в сделке редактор и есть сделка.
            ->each(fn (Offer $o) => $cars->offer($o, link: $admin ? $o->crmPath() : "/offers/{$o->number}", crm: true));
        if (Surface::Park->opensFor($user)) {
            Vehicle::search($t)->with(['yard'])->latest('updated_at')->limit(self::LIMIT)->get()
                ->each(fn (Vehicle $v) => $cars->vehicle($v, link: Surface::Park->url("/cars/{$v->id}"), external: true));
        }
        if ($admin && $t->claim) {
            $claims = LegacyClaim::where('claim_ref_key', 'like', Term::like($t->claim))->orderBy('position')->limit(self::ROWS * 2)->get();
            $owned = Offer::where('is_demo', false)->whereCar(fn ($c) => $c->whereIn('claim_ref_key', $claims->pluck('claim_ref_key')))->get()->keyBy('claim_ref_key');
            $claims->each(fn (LegacyClaim $c) => $cars->legacy($c, $owned->get($c->claim_ref_key)));
        }
        if ($user->canCrmMail()) {
            self::candidates(Scope::Offers, $t)->each(fn (Candidate $c) => $cars->candidate($c, '/offers/from-mail?q='.urlencode($t->raw)));
        }

        return [
            'cars' => ['title' => 'ТС', 'rows' => $cars->all(self::LIMIT)] + self::more($offers->isNotEmpty(), 'Все предложения', '/offers?q='.urlencode($t->raw)),
            'people' => ['title' => 'Люди', 'rows' => $admin ? self::people(User::query()->where('users.system', false), $t, fn (User $u) => "/settings/users/{$u->id}") : []],
            'money' => ['title' => 'Оплаты', 'rows' => $admin ? self::money(Invoice::crmMoney(), $t, crm: true) : []],
            'mail' => self::mail($user->canCrmMail() ? Scope::Offers : null, $t, '/work/mail'),
        ];
    }

    private static function park(User $user, Term $t): array
    {
        $cars = new Cars($t);
        $vehicles = Vehicle::search($t)->with(['yard'])->latest('updated_at')->limit(self::LIMIT)->get()
            ->each(fn (Vehicle $v) => $cars->vehicle($v, link: "/cars/{$v->id}"));
        self::candidates(Scope::Park, $t)->each(fn (Candidate $c) => $cars->candidate($c, '/requests/from-mail?q='.urlencode($t->raw)));
        $manage = $user->parkMoney();

        return [
            'cars' => ['title' => 'ТС', 'rows' => $cars->all(self::LIMIT)] + self::more($vehicles->isNotEmpty(), 'Все ТС', '/cars?q='.urlencode($t->raw)),
            'money' => ['title' => 'Оплаты', 'rows' => $manage ? self::money(Invoice::ofPark(), $t, crm: false) : []],
            // Вендоры — тому, кому их раздел открыт (`park.manage`): помощнику строка вела бы в 403.
            'vendors' => ['title' => 'Вендоры', 'rows' => $user->canManagePark() ? Vendor::onPark()->search($t)->with('party')->orderBy('name')->limit(self::LIMIT)->get()
                ->map(fn (Vendor $v) => new Hit($v->name, "/vendors/{$v->id}", array_filter([$v->party?->inn ? 'ИНН '.$v->party->inn : null])))->all() : []],
            'mail' => self::mail($manage ? Scope::Park : null, $t, '/mail'),
        ];
    }

    /** Логистика: вывозы, которые человек видит, — по машине, адресам, владельцу, треку. */
    private static function logistics(User $user, Term $t): array
    {
        $rows = Transport::visibleTo($user)->search($t)->with(['offer', 'vehicle', 'car', 'executor', 'logist'])
            ->latest('id')->limit(self::LIMIT)->get()
            ->map(fn (Transport $x) => new Hit($x->title(), '/transports?preset=all&peek='.$x->id, array_values(array_filter([$x->next(), $x->city(), $x->carrier()]))))->all();

        return ['transports' => ['title' => 'Вывоз', 'rows' => $rows]];
    }

    private static function site(User $user, Term $t): array
    {
        $cars = new Cars($t);
        // Свои сделки и гараж — выше витрины: это машины менеджера, о них и спрашивают.
        if ($user->hasDeals()) {
            // Отменённые — нет: такая сделка машину уже не открывает.
            Deal::of($user)->notCancelled()->whereHas('offer', fn ($o) => $o->search($t))->with(['offer'])->latest('id')->limit(self::LIMIT)->get()
                ->each(fn (Deal $d) => $cars->siteDeal($d));
        }
        if ($user->canGarage()) {
            GarageCar::of($user)->whereHas('offer', fn ($o) => $o->search($t))->with(['offer'])->latest('id')->limit(self::LIMIT)->get()
                ->each(fn (GarageCar $c) => $cars->siteGarage($c));
        }
        $offers = Offer::query()->where(fn ($w) => $w->siteList($user)->orWhere(fn ($g) => $g->inGallery()))->search($t)
            ->with([])->latest('published_at')->limit(self::LIMIT)->get()
            ->each(fn (Offer $o) => $cars->offer($o, link: "/offers/{$o->number}", crm: false));

        // Архив менеджера (23.11.2026, начальник: «через поиск — второстепенно: сначала опубликованные, потом архивные») — своей
        // группой после «ТС», без причины ухода: город строкой.
        $archive = $user->seesOfferArchive()
            ? Offer::archivedFor($user)->search($t)->whereNotIn('offers.id', $offers->pluck('id'))->with(['saleSettlement', 'settlement'])
                ->latestLeft()->limit(self::LIMIT)->get()
            : collect();

        return [
            'cars' => ['title' => 'ТС', 'rows' => $cars->all(self::LIMIT)] + self::more($offers->isNotEmpty(), 'Все предложения', '/offers?q='.urlencode($t->raw)),
            // Архив — со снимком, как ТС выше (кадры показанных строк — `Results`).
            'archive' => ['title' => 'Архив', 'rows' => $archive
                ->map(fn (Offer $o) => new Hit($o->titleWithYear(), "/offers/{$o->number}", array_values(array_filter([$o->saleCity()?->title()])), car: $o))->all()]
                + self::more($archive->isNotEmpty(), 'Весь архив', '/offers/archive?q='.urlencode($t->raw)),
            'people' => ['title' => 'Покупатели', 'rows' => $user->isManager() ? self::people($user->buyers(), $t, fn (User $u) => "/buyers/{$u->id}") : []],
        ];
    }

    /** Подсказка в поле поиска — что здесь ищут. */
    public static function hint(): string
    {
        return match (Surface::current()) {
            Surface::Crm => 'Номер, VIN, марка, имя',
            Surface::Park => 'Номер, VIN, госномер',
            Surface::Logistics => 'Марка, VIN, адрес',
            Surface::Site => 'Марка, модель, номер',
            Surface::Partner => 'Номер, VIN, марка',
            Surface::Chat => 'Имя, ТС, номер',
            Surface::Mail => 'Тема, номер, VIN',
            Surface::Pay => 'Имя, ТС, номер',
            Surface::Tasks => 'Имя, ТС, номер',
        };
    }

    /** Переход в раздел с тем же запросом — строкой в конце вкладки группы; только когда в его списке что-то есть. */
    private static function more(bool $any, string $label, string $href): array
    {
        return $any ? ['more' => ['label' => $label, 'href' => $href]] : [];
    }

    /** Живые цепочки «Из писем» своей стороны по номеру убытка, VIN или госномеру. */
    private static function candidates(Scope $scope, Term $t): Collection
    {
        $keys = array_filter([$t->claim, $t->vin ? mb_strtolower($t->vin) : null]);
        if (! $keys) {
            return collect();
        }

        return Candidate::where('scope', $scope)->where('state', CandidateState::New)->whereNull('vehicle_id')->whereNull('offer_id')
            ->where(fn ($w) => collect($keys)->each(fn ($k) => $w->orWhere('key', 'ilike', Term::like($k))))
            ->latest('last_message_at')->limit(5)->get();
    }

    /** @return list<Hit> */
    private static function people($query, Term $t, \Closure $href): array
    {
        return $query->search($t)->orderBy('users.name')->limit(self::LIMIT)->get()
            ->map(fn (User $u) => new Hit($u->name, $href($u), array_values(array_filter([$u->rolesLabel(), $u->phone ? $u->phoneFormatted() : null]))))->all();
    }

    /** @return list<Hit> */
    private static function money($query, Term $t, bool $crm): array
    {
        $invoices = $query->search($t)->with('party')->latest('id')->limit(self::LIMIT)->get();
        $rows = $invoices->map(fn (Invoice $i) => new Hit(
            $i->number ? ($i->isOwed() ? 'Выплата' : 'Счёт').' № '.$i->number : ($i->isOwed() ? 'Выплата' : 'Счёт'),
            $crm ? MoneyController::url($i) : "/money?peek={$i->id}",
            array_values(array_filter([Money::rub($i->total), $i->party?->name, $i->state->label()])),
        ));
        if ($crm && $rows->count() < self::LIMIT) {
            // Ручные ссылки без сделки: у них счёт «Услуга», его номер не ищут — ищут плательщика.
            MoneyLinks::query()->search($t, deep: false)->whereNotIn('billing_pay_links.invoice_id', $invoices->pluck('id'))
                ->latest('billing_pay_links.id')->limit(self::LIMIT - $rows->count())->get()
                ->each(fn (PayLink $l) => $rows->push(new Hit('Ссылка на оплату', MoneyController::linkUrl($l),
                    array_values(array_filter([Money::rub($l->amount), $l->payerLabel()])))));
        }

        return $rows->all();
    }

    /** Письма — числом и тремя последними темами; «Все» — почта с тем же запросом. */
    private static function mail(?Scope $scope, Term $t, string $base): array
    {
        // Письма — с трёх знаков запроса (18.12.2026): на двух буквах («Co») полнотекст по почте шёл на проде 1,7–2,5 с, и так на
        // каждую нажатую букву, а выдача из таких писем ничего не значит.
        if (! $scope || mb_strlen(trim($t->raw)) < 3) {
            return ['title' => 'Письма', 'rows' => []];
        }
        // Полнотекст по письмам — самый тяжёлый запрос выдачи: один раз и не больше `MAIL` веток.
        $threads = Thread::whereIn('account_id', Account::where('scope', $scope)->pluck('id'))->where('messages_count', '>', 0)->search($t)
            ->latest('last_message_at')->limit(self::MAIL)->get();
        $rows = $threads
            ->map(fn (Thread $th) => new Hit($th->subject ?: 'Без темы', $base.'?window='.$th->id, [Ago::day($th->last_message_at)]))->all();

        return ['title' => 'Письма', 'rows' => $rows, 'limit' => self::MAIL] + self::more($threads->isNotEmpty(), 'Все письма', $base.'?q='.urlencode($t->raw));
    }
}
