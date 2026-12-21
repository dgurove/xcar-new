<?php

namespace App\Http\Admin;

use App\Billing\Actions\SaveRequisites;
use App\Billing\Documents\StatementPdf;
use App\Billing\Export\ManagerStatement;
use App\Billing\ManagerLedger;
use App\Billing\Party;
use App\Billing\PartyRules;
use App\Chats\Chat;
use App\Garage\Car;
use App\Http\Cabinet\BuyerController;
use App\Http\Cabinet\InviteController;
use App\Offers\Actions\SyncViewers;
use App\Offers\Bid;
use App\Offers\Deal;
use App\Offers\DealTabs;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\Reprice;
use App\Park\City;
use App\Park\Roles as ParkRoles;
use App\Support\Facets\Common;
use App\Support\Facets\Facet;
use App\Support\Facets\Facets;
use App\Support\Facets\Option;
use App\Support\ListPrefs;
use App\Support\ListView;
use App\Support\OfficePreview;
use App\Support\Phone;
use App\Support\Sort;
use App\Support\Surface;
use App\Support\TempFile;
use App\Telegram\Actions\UnlinkChat;
use App\Users\Access\Lock;
use App\Users\Access\RevokeDevices;
use App\Users\Access\SwitchLock;
use App\Users\Actions\CloseBuyerAccess;
use App\Users\Actions\DecideAccess;
use App\Users\Actions\GiveBuyerAccess;
use App\Users\Actions\IssueImpersonation;
use App\Users\Actions\IssueInvite;
use App\Users\Actions\IssuePasswordLink;
use App\Users\Actions\LinkAccounts;
use App\Users\Actions\MakeBuyer;
use App\Users\Actions\MakeManager;
use App\Users\Actions\RevokePark;
use App\Users\Actions\SetParkRole;
use App\Users\Actions\TransferBuyer;
use App\Users\Actions\UnlinkAccounts;
use App\Users\Activity;
use App\Users\BuyerGroup;
use App\Users\CrmArea;
use App\Users\Invite;
use App\Users\ManagerResponse;
use App\Users\PersonPassport;
use App\Users\Role;
use App\Users\User;
use App\Users\UserGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Пользователи: список и правки — администратору, карточка человека — любому сотруднику. */
class UserController
{
    public const PRESETS = ['staff' => 'Сотрудники', 'managers' => 'Менеджеры', 'park' => 'Парковка', 'logistics' => 'Логистика', 'suppliers' => 'Поставщики', 'buyers' => 'Покупатели', 'invites' => 'Ссылки', 'waiting' => 'Ждут', 'visitors' => 'Посетители', 'rejected' => 'Отклонённые'];

    /** Люди — по имени (справочник, владелец 06.10.2026); ждущие, покупатели и отклонённые — новые сверху. */
    public const SORTS = ['name' => ['Имя', 'asc'], 'created' => ['Дата добавления', 'desc'], 'seen' => ['Последний вход', 'desc']];

    /**
     * Роли, которые админ CRM отмечает галками (ролей у человека может быть несколько); заводят людей только ссылкой.
     * Роли парковки (управляющий, администратор парковки) тут не правятся — их ведёт парковка (этот же экран на её хосте),
     * CRM их сохраняет как есть (владелец 08.10.2026: админ CRM не админ парковки). «Исполнитель» (21.10.2026, владелец: покупатель
     * с гаражом сам вывозит машину — «в логистике он ещё как исполнитель должен быть») — галкой у любого, и у покупателя: без
     * логиста он прямой исполнитель XCAR (`Channel::Partner`), у логиста — её, `logist_id` CRM не трогает.
     */
    public const ROLES = [Role::Admin, Role::Moderator, Role::Manager, Role::Reviewer, Role::SuperBuyer, Role::Logist, Role::Driver, Role::Contractor, Role::Supplier];

    /** Роли, которые ведёт парковка. */
    public const PARK_ROLES = [Role::ParkAdmin, Role::Parking];

    /** Роли, которых в шторке нет и которые сохранение не трогает: парковки (их ведёт парковка) и главного администратора. */
    private const KEPT_ROLES = [...self::PARK_ROLES, Role::Owner];

    /** Пилюли экрана на парковке: её люди и её ссылки. */
    public const PARK_PRESETS = ['people' => 'Люди', 'invites' => 'Ссылки'];

    /**
     * Один экран на трёх хостах: в CRM /settings/users, в кабинете сайта /account/users, на парковке /users (31.10.2026,
     * владелец: «одна система — в park какой-то кастрат, надо всё то же самое, только пользователи с доступом к парковке»).
     */
    public static function base(): string
    {
        return match (Surface::current()) {
            Surface::Crm => '/settings/users', Surface::Park => '/users', default => '/account/users',
        };
    }

    private static function onPark(): bool
    {
        return Surface::current() === Surface::Park;
    }

    /** Кто открывает экран: в CRM и на сайте — админ, на парковке — администратор парковки. */
    public static function opens(User $me): bool
    {
        return self::onPark() ? $me->isParkAdmin() : $me->isAdmin();
    }

    /** Чью карточку он видит: на парковке — только людей с ролью парковки. */
    public static function sees(User $me, User $user): bool
    {
        return self::opens($me) && (! self::onPark() || $user->hasRole(...ParkRoles::ROLES));
    }

    /** Кого правит: кого видит, кроме главного администратора — его правит только он сам (`User::isOwner`). */
    public static function manages(User $me, User $user): bool
    {
        return self::sees($me, $user) && (! $user->isOwner() || $user->is($me));
    }

    public function index(Request $request)
    {
        abort_unless(self::opens($request->user()), 404);
        $park = self::onPark();
        $list = $park ? 'park-users' : 'crm-users';
        // Чипы — своего вида: менеджер есть только у покупателей, группы у каждого вида свои (ключ в адресе — свой).
        $kindOf = (string) $request->query('preset', 'staff');
        $facets = Facets::for($request, $list, ...array_filter($park ? [] : [
            $kindOf === 'buyers' ? Common::manager('users.manager_id') : null,
            self::groupFacet($kindOf),
        ]));
        ListPrefs::sync($request, $list, keep: $facets->keys());
        $preset = $request->query('preset', $park ? 'people' : 'staff');
        if ($park && ! isset(self::PARK_PRESETS[$preset])) {
            $preset = 'people';
        }
        $searching = $facets->searching();
        // На сайте ссылки — своя пилюля кабинета, а не пресет.
        if ($preset === 'invites' && ! in_array(Surface::current(), [Surface::Crm, Surface::Park], true)) {
            return redirect('/account/invites');
        }
        // Системный «XCAR» (`Billing\Robot`) — не человек: в «Пользователях» его нет.
        $q = User::query()->where('users.system', false)->with(['manager', 'userGroups'])->orderBy('name');
        // На парковке — только её люди, и лупой тоже.
        if ($park) {
            $q->withRole(...ParkRoles::ROLES)->whereNotNull('approved_at')->when($preset === 'invites' && ! $searching, fn ($w) => $w->whereRaw('false'));
        }
        // Лупа — по всем людям, мимо пилюли и чипов.
        if (! $searching && ! $park) {
            match ($preset) {
                'waiting' => $q->whereNull('approved_at')->whereNull('rejected_at')->withRole(Role::Visitor)->reorder('created_at', 'desc'),
                'rejected' => $q->whereNotNull('rejected_at')->whereNull('approved_at')->reorder('rejected_at', 'desc'),
                'managers' => $q->withRole(Role::Manager)->withCount('buyers'),
                'park' => $q->withRole(Role::Parking),
                'logistics' => $q->where(fn ($w) => $w->withRole(Role::Logist, Role::Driver)->orWhere(fn ($c) => $c->withRole(Role::Contractor)->whereNull('logist_id'))),
                // Поставщики (partner.xcar.ru, 07.11.2026) — сотрудники страховых, в строке их вендор.
                'suppliers' => $q->withRole(Role::Supplier)->with('vendor'),
                // Супер-покупатели — здесь же, у них вместо менеджера «супер-покупатель» в строке.
                'buyers' => $q->withRole(Role::Buyer, Role::SuperBuyer)->reorder('created_at', 'desc'),
                'visitors' => $q->withRole(Role::Visitor)->whereNotNull('approved_at'),
                'invites' => $q->whereRaw('false'),
                default => $q->withRole(Role::Admin, Role::Moderator),
            };
        }
        // Группы — над списком своего вида: менеджеров в «Менеджерах», модераторов в «Сотрудниках» (только в CRM).
        $kind = Surface::current() === Surface::Crm ? match ($preset) {
            'managers' => UserGroup::MANAGERS, 'staff' => UserGroup::MODERATORS, default => null
        } : null;
        if ($term = trim((string) $request->query('q'))) {
            $q->search($term);
        }
        // У менеджеров — ещё «Отклик» (21.10.2026): кто реже всех открывает предложения — сверху.
        $sorts = $preset === 'managers' ? self::SORTS + ['response' => ['Отклик', 'asc']] : self::SORTS;
        $sort = Sort::from($request->query('sort'), $sorts, in_array($preset, ['waiting', 'buyers', 'rejected'], true) && ! $searching ? '-created' : 'name');
        // Сортировка — первой строкой окна «Фильтр» (`Facets::sorted`, 21.12.2026): до `apply`, окно рисуется там.
        $facets->sorted($sort);
        $facets->apply($q);
        $dir = $sort->dir();
        match ($sort->key) {
            'created' => $q->reorder($preset === 'rejected' && ! $searching ? 'rejected_at' : 'created_at', $dir),
            'seen' => $q->reorder()->orderByRaw("seen_at {$dir} nulls last"),
            // Сводка присоединяется один раз, а не считается на каждую строку.
            'response' => $q->leftJoinSub(ManagerResponse::sql(), 'resp', 'resp.user_id', '=', 'users.id')
                ->reorder()->orderByRaw("resp.opened::float / nullif(resp.seen, 0) {$dir} nulls last"),
            default => $q->reorder('name', $dir),
        };
        $q->orderBy('users.id');
        $counts = $park ? [
            'people' => User::withRole(...ParkRoles::ROLES)->whereNotNull('approved_at')->count(),
            'invites' => Invite::ofPark()->get()->filter->isActive()->count(),
        ] : [
            'staff' => User::withRole(Role::Admin, Role::Moderator)->count(),
            'managers' => User::withRole(Role::Manager)->count(),
            'park' => User::withRole(Role::Parking)->count(),
            'logistics' => User::where(fn ($w) => $w->withRole(Role::Logist, Role::Driver)->orWhere(fn ($c) => $c->withRole(Role::Contractor)->whereNull('logist_id')))->count(),
            'suppliers' => User::withRole(Role::Supplier)->count(),
            'buyers' => User::withRole(Role::Buyer, Role::SuperBuyer)->count(),
            'invites' => Invite::whereNull('disabled_at')->where(fn ($w) => $w->whereNull('max_uses')->orWhereColumn('uses_count', '<', 'max_uses'))->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            'waiting' => User::whereNull('approved_at')->whereNull('rejected_at')->withRole(Role::Visitor)->count(),
            'visitors' => User::withRole(Role::Visitor)->whereNotNull('approved_at')->count(),
            'rejected' => User::whereNotNull('rejected_at')->whereNull('approved_at')->count(),
        ];
        // Прежний допуск по заявке остался в коде, но людей там больше не бывает — пустые пилюли не показываем.
        $pills = $park ? self::PARK_PRESETS : array_filter(self::PRESETS, fn ($_, $key) => ! in_array($key, ['waiting', 'visitors', 'rejected'], true) || $counts[$key] > 0 || $preset === $key, ARRAY_FILTER_USE_BOTH);
        if (! in_array(Surface::current(), [Surface::Crm, Surface::Park], true)) {
            unset($pills['invites']);
        }

        $users = $q->paginate(ListView::perPage($request, ListView::PER_ROWS))->withQueryString();

        return view('admin.users.index', [
            'users' => $users,
            // Блокеры перехода «Покупатель → менеджер» — пачкой на всю страницу, а не по две выборки на человека.
            'toManagerBlockers' => MakeManager::forUsers($users->pluck('id')),
            'preset' => $preset,
            'pills' => $pills,
            'counts' => $counts,
            'managers' => User::withRole(Role::Manager)->orderBy('name')->get(),
            'responses' => $preset === 'managers' ? ManagerResponse::all() : [],
            // Все ссылки — и админские, и менеджерские: админ видит, кто кого зовёт.
            'invites' => $preset !== 'invites' ? collect() : ($park ? Invite::ofPark()->with(['creator', 'buyers'])->latest()->get() : InviteController::listFor($request->user())),
            'groupKind' => $kind,
            'groups' => $kind ? UserGroup::ofKind($kind)->with('members')->get() : collect(),
            'fresh' => session('invite'),
            'facets' => $facets,
            'sort' => $preset === 'invites' ? null : $sort,
        ]);
    }

    /**
     * Чип «Группа»: у менеджеров и сотрудников — группы CRM (волны показа, модераторы), у покупателей — группы их
     * менеджеров; одноимённые группы разных менеджеров различает имя менеджера подсказкой.
     */
    private static function groupFacet(string $preset): ?Facet
    {
        $key = match ($preset) {
            'buyers' => 'bgroup', 'managers' => 'group', 'staff' => 'team', default => null
        };
        if (! $key) {
            return null;
        }
        $pivot = $preset === 'buyers' ? 'buyer_group_user' : 'user_group_user';

        return Facet::custom($key, 'Группа', ['группа', 'группы', 'групп'],
            fn ($q, array $ids) => $q->whereExists(fn ($e) => $e->from($pivot)->whereColumn("{$pivot}.user_id", 'users.id')->whereIn("{$pivot}.group_id", Common::ints($ids))),
            fn ($q) => DB::table($pivot)->whereIn('user_id', Facet::bare($q->toBase())->select('users.id'))
                ->groupBy('group_id')->selectRaw('group_id::text as v, count(*) as n')->pluck('n', 'v')->map(fn ($n) => (int) $n)->all(),
        )->labels(fn (array $ids) => $preset === 'buyers'
            ? BuyerGroup::whereIn('id', Common::ints($ids))->with('manager')->get()->mapWithKeys(fn (BuyerGroup $g) => [(string) $g->id => new Option((string) $g->id, $g->name, hint: $g->manager?->shortName())])->all()
            : UserGroup::whereIn('id', Common::ints($ids))->get()->mapWithKeys(fn (UserGroup $g) => [(string) $g->id => new Option((string) $g->id, $g->name)])->all());
    }

    /**
     * Карточка человека — админу, из шапки чата и из списка: контакт, его чаты (у менеджера —
     * и чаты его покупателей), менеджеру сделки, покупателю интерес. Правки — админу тем же шитом, что в списке.
     */
    public function show(Request $request, User $user)
    {
        $me = $request->user();
        abort_unless(self::sees($me, $user), 404);
        $user->load('manager');
        // И лички человека (22.11.2026, `Chats\Direct`) — те, что смотрящему можно открыть (`Chat::allows`).
        $chats = Chat::where(fn ($q) => $q->where('user_id', $user->id)->orWhere('manager_id', $user->id))
            ->withLast()->with(['offer', 'offer.media', 'user', 'manager'])->orderByDesc('last_message_at')->limit(50)->get()
            ->filter(fn (Chat $c) => $c->allows($me))->values();
        // Пришли из шапки чата — «‹ Чат» вместо «‹ Пользователи».
        $chat = $request->integer('chat') ? Chat::find($request->integer('chat')) : null;
        // Строки сделок (`admin.deals.row`) — со связями списка сделок: шаг, счета, переоценка, вендор. Без них карточка менеджера
        // с сотней сделок стоила тысячу запросов (20.12.2026).
        $deals = $user->hasDeals() ? Deal::where('buyer_id', $user->id)->with([...DealTabs::WITH, 'offer.deal', 'offer.positions.deal'])->latest()->get() : collect();
        // Переоценки письмом — одной выборкой, как в списке сделок (`DealTabs::rows`): иначе `Position::repriceUnanswered` спрашивал строку.
        $letters = Reprice::whereIn('offer_id', $deals->pluck('offer_id')->filter()->unique())->where('state', Reprice::APPLIED)
            ->where('source', 'letter')->whereNull('answered_at')->distinct()->pluck('offer_id')->flip();
        foreach ($deals as $deal) {
            if ($position = $deal->offer?->position()) {
                $position->letterRepriceKnown = $letters->has($deal->offer_id);
            }
        }
        // Отклик на предложения за две недели — менеджеру и супер-покупателю (21.10.2026).
        $response = $user->hasRole(Role::Manager, Role::SuperBuyer) ? (ManagerResponse::of($user) ?? new ManagerResponse(0, 0, 0, null)) : null;
        $interests = $user->isBuyer() ? $user->interests()->with(['offer', 'offer.media'])->latest()->get() : collect();
        // «Обзор» без чатов, сделок, интереса и отклика не рисуется (31.10.2026): у управляющего парковки сразу «Активность».
        $overview = $chats->isNotEmpty() || $deals->isNotEmpty() || $response || $interests->isNotEmpty();

        $pill = match (true) {
            $user->hasDeals() && $request->query('pill') === 'money' => 'money',
            // Активность (30.10.2026): когда заходил, что делал и откуда — `Users\Activity`.
            $request->query('pill') === 'activity' || ! $overview => 'activity',
            default => 'overview',
        };
        $days = in_array($request->integer('days'), Activity::PERIODS, true) ? $request->integer('days') : 30;
        $ledger = $pill === 'money' ? new ManagerLedger($user, staff: true) : null;

        return view('admin.users.show', [
            'user' => $user,
            'pill' => $pill,
            'overview' => $overview,
            'activity' => $pill === 'activity' ? new Activity($user, $days) : null,
            'position' => $ledger?->position(),
            'party' => $pill === 'money' ? Party::forUser($user, false) : null,
            // Сделки и машины гаража — те же строки, из которых сложены суммы в заголовке.
            'moneyDeals' => $ledger?->rows() ?? collect(),
            'back' => $chat ? ['Чат', Surface::current() === Surface::Crm ? '/work/chats/'.$chat->id : Chat::path($chat->id)] : null,
            'chats' => $chats,
            'deals' => $deals,
            'buyersCount' => $user->isManager() ? $user->buyers()->count() : 0,
            'response' => $response,
            'interests' => $interests,
            // Без доступа (11.11.2026) — не «видит N», а «без доступа».
            'seen' => $user->isBuyer() && $user->hasBuyerAccess() ? Offer::where('state', OfferState::Open)->visibleTo($user)->count() : null,
            'managers' => $me->isAdmin() && ! self::onPark() ? User::withRole(Role::Manager)->orderBy('name')->get() : collect(),
            'toManagerBlockers' => $user->isBuyer() ? MakeManager::forUsers([$user->id]) : [],
            'link' => session('password_link'),
        ]);
    }

    /** Паспорт покупателя из его карточки в CRM (16.11.2026) — то же, что менеджер правит в кабинете (`Cabinet\BuyerController::passport`). */
    public function passport(Request $request, User $user)
    {
        abort_unless($request->user()->canManageCrm() && $user->isBuyer(), 404);

        return app(BuyerController::class)->passport($request, $user);
    }

    /** Реквизиты менеджера — сотрудник правит те же, что менеджер в кабинете. */
    public function party(Request $request, User $user)
    {
        abort_unless($request->user()->isAdmin() && $user->hasDeals(), 404);
        PartyRules::squeezePassport($request);
        $data = $request->validate(PartyRules::rules());
        // НДС ПРАЙМ в его счетах — в сумме (разница цен), «НДС сверху» — если так договорились.
        app(SaveRequisites::class)($user, $data + ['vat_on_top' => $request->boolean('vat_on_top')]);

        return back()->with('toast', 'Реквизиты сохранены');
    }

    public function statement(Request $request, User $user, StatementPdf $pdf)
    {
        abort_unless($request->user()->isAdmin() && $user->hasDeals(), 404);
        [$from, $to] = $this->period($request);
        $name = 'akt-sverki-'.$from->format('Y-m-d').'-'.$to->format('Y-m-d').'.pdf';

        return response($pdf->render($user, $from, $to), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => ($request->boolean('inline') ? 'inline' : 'attachment').'; filename="'.$name.'"']);
    }

    public function export(Request $request, User $user, ManagerStatement $xlsx)
    {
        abort_unless($request->user()->isAdmin() && $user->hasDeals(), 404);
        [$from, $to] = $this->period($request);
        $path = $xlsx->write($user, $from, $to, TempFile::path('sdelki-', 'xlsx'));
        $name = 'sdelki-'.$from->format('Y-m-d').'-'.$to->format('Y-m-d').'.xlsx';
        // Шторка документов просит Excel HTML-фрагментом.
        if ($request->boolean('preview')) {
            try {
                return OfficePreview::response($path, $name);
            } finally {
                @unlink($path);
            }
        }

        return response()->download($path, $name, [], $request->boolean('inline') ? 'inline' : 'attachment')->deleteFileAfterSend();
    }

    /** @return array{Carbon, Carbon} */
    private function period(Request $request): array
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $from = isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : now()->startOfYear();
        $to = isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();

        return $from->lte($to) ? [$from, $to] : [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
    }

    /** Ссылка на новый пароль — админ выдаёт кому угодно: сотруднику без почты, менеджеру, покупателю. */
    public function passwordLink(Request $request, User $user, IssuePasswordLink $issue)
    {
        abort_unless(self::manages($request->user(), $user), 404);

        return back()->with('password_link', ['user' => $user->id, 'url' => $issue($user, $request->user())]);
    }

    /**
     * Менеджер потерял Telegram (замок): привязка снимается, устройство гаснет, сам он выходит. Дальше он входит паролем
     * (или по ссылке на новый) и привязывает новый Telegram.
     */
    public function unlinkTelegram(Request $request, User $user, UnlinkChat $unlink, RevokeDevices $revoke)
    {
        // Главного администратора правит только он сам (`User::isOwner`).
        abort_if($user->isOwner() && ! $user->is($request->user()), 404);
        abort_unless($request->user()->isAdmin(), 404);
        $unlink($user);
        $revoke($user);

        return back()->with('toast', 'Telegram отвязан');
    }

    /**
     * Второй аккаунт того же человека (`LinkAccounts`, 02.11.2026): управляющий парковки и менеджер xcar — один вход, на
     * каждом хосте свой аккаунт. Пустое — отвязать. Только админ, только в CRM.
     */
    public function link(Request $request, User $user, LinkAccounts $link, UnlinkAccounts $unlink)
    {
        abort_unless($request->user()->isAdmin() && self::manages($request->user(), $user), 404);
        $id = $request->validate(['linked_user_id' => ['nullable', 'integer', 'exists:users,id']])['linked_user_id'] ?? null;
        if (! $id) {
            $unlink($user);

            return back()->with('toast', 'Аккаунты разъединены');
        }
        $other = User::findOrFail($id);
        abort_unless(self::manages($request->user(), $other), 404);
        $link($user, $other);

        return back()->with('toast', 'Аккаунты связаны');
    }

    /** Кого можно связать с человеком: не покупатели и не демо, с другим домом (`Surface::homeFor`). */
    public static function linkCandidates(User $user): Collection
    {
        $home = Surface::homeFor($user);

        return User::whereNot('id', $user->id)->where('is_demo', false)->whereNotNull('approved_at')->whereNull('rejected_at')
            ->where(fn ($q) => $q->whereNull('linked_user_id')->orWhere('linked_user_id', $user->id))
            ->orderBy('name')->get(['id', 'name', 'phone', 'login', 'roles', 'linked_user_id'])
            ->reject(fn (User $u) => $u->isBuyer() || $u->isSuperBuyer() || Surface::homeFor($u) === $home)->values();
    }

    /** Замок менеджеров: одно устройство, вход только через Telegram, окно 15 минут (Access\Lock). */
    public function lock(Request $request, SwitchLock $switch)
    {
        abort_unless($request->user()->isAdmin(), 404);
        $switch(Lock::SETTING, $on = $request->boolean('on'), $request->user());

        return back()->with('toast', $on ? 'Защита доступа включена' : 'Защита доступа выключена');
    }

    /** Только одно устройство: вход на новом выкидывает прежние, без Telegram и окна (Access\Lock::lite). */
    public function singleDevice(Request $request, SwitchLock $switch)
    {
        abort_unless($request->user()->isAdmin(), 404);
        $switch(Lock::SINGLE, $on = $request->boolean('on'), $request->user());

        return back()->with('toast', $on ? 'Вход с одного устройства включён' : 'Вход с одного устройства выключен');
    }

    /** «Войти как»: одноразовая ссылка на вход за человека — админу, за не сотрудника; шторкой стримом, сразу по нажатию. */
    public function impersonate(Request $request, User $user, IssueImpersonation $issue)
    {
        return response()->view('admin.users.as-stream', ['user' => $user, 'url' => $issue($user, $request->user())])
            ->header('Content-Type', 'text/vnd.turbo-stream.html');
    }

    /**
     * Удалить насовсем — только того, за кем ничего нет: следы (подтверждения, сделки,
     * предложения, покупатели, чаты) остаются в истории, такому можно лишь закрыть доступ.
     */
    public function destroy(Request $request, User $user, DecideAccess $decide)
    {
        // Главного администратора правит только он сам (`User::isOwner`).
        abort_if($user->isOwner() && ! $user->is($request->user()), 404);
        abort_unless($request->user()->isAdmin() && ! $user->is($request->user()), 404);
        if (self::traces($user)) {
            return back()->with('toast', 'За '.$user->shortName().' есть история, можно только закрыть доступ');
        }
        $preset = $user->isRejected() ? 'rejected' : $this->presetOf($user);
        $decide->reject($user, $request->user());
        $user->delete();

        return redirect(self::base().'?preset='.$preset)->with('toast', 'Удалён');
    }

    /** Есть ли за человеком то, что должно остаться в истории. */
    public static function traces(User $user): bool
    {
        return Bid::where('user_id', $user->id)->exists()
            || Deal::where('buyer_id', $user->id)->exists()
            || $user->buyers()->exists()
            || Chat::where('user_id', $user->id)->where('messages_count', '>', 0)->exists()
            || Car::where('manager_id', $user->id)->exists();
    }

    /** Решение по ждущему или уже допущенному: открыть с выбранной ролью или закрыть доступ. */
    public function decide(Request $request, User $user, DecideAccess $decide)
    {
        // Главного администратора правит только он сам (`User::isOwner`).
        abort_if($user->isOwner() && ! $user->is($request->user()), 404);
        abort_unless($request->user()->isAdmin() && ! $user->is($request->user()), 404);
        // Покупатель (11.11.2026): доступ к предложениям — дать или закрыть, покупателем менеджера он остаётся (а не
        // посетитель, как у `DecideAccess::reject`: тот ломал его сделки).
        if ($user->isBuyer() && $user->isApproved()) {
            // Только своё: закрыть — тому, у кого доступ есть, дать — тому, у кого нет (повторная отправка формы не
            // сбрасывает пароль молча).
            if ($request->boolean('reject')) {
                abort_unless($user->hasBuyerAccess(), 422);
                app(CloseBuyerAccess::class)($user);

                return back()->with('toast', 'Доступ закрыт');
            }
            abort_unless($request->boolean('grant') && ! $user->hasBuyerAccess(), 422);
            $sees = $request->validate(['buyer_sees' => ['nullable', 'in:all,picked']])['buyer_sees'] ?? ($user->buyer_sees ?? 'all');

            return back()->with('credentials', app(GiveBuyerAccess::class)($user, $request->input('contact'), $sees))->with('toast', 'Доступ открыт');
        }
        if ($request->boolean('reject')) {
            $decide->reject($user, $request->user());

            return back()->with('toast', $user->wasChanged('approved_at') ? 'Доступ закрыт' : 'Отклонён');
        }
        $role = Role::from($request->validate(['role' => ['required', Rule::enum(Role::class)->except(Role::Owner)]])['role']);
        $decide->approve($user, $role, $request->user());

        return back()->with('toast', "Доступ открыт: {$role->label()}");
    }

    public function update(Request $request, User $user, TransferBuyer $transfer, SyncViewers $sync, SetParkRole $parkRole)
    {
        abort_unless(self::manages($request->user(), $user), 404);
        if (self::onPark()) {
            return $this->updateOnPark($request, $user, $parkRole);
        }
        if ($user->isBuyer()) {
            $data = $request->validate([
                'first_name' => ['required', 'string', 'max:60'],
                // Покупателя заводят по одному имени (05.11.2026) — фамилия по желанию, иначе его карточку не сохранить.
                'last_name' => ['nullable', 'string', 'max:60'],
                // Без менеджера — покупатель одной машины в гараже (21.10.2026, `User::onlyGarage`); у кого менеджер был, без
                // него не оставить — его покупатели и показы держатся на менеджере.
                'manager_id' => [$user->manager_id ? 'required' : 'nullable', Rule::exists('users', 'id')->where(fn ($q) => $q->whereJsonContains('roles', Role::Manager->value))],
            ]);
            // Гараж покупателю — тумблером (20.10.2026): чтобы ему можно было отдать ТС; «Исполнитель вывоза» (21.10.2026) — второй
            // ролью: свою машину он везёт сам, и задачу видит в логистике.
            $user->update(['first_name' => trim($data['first_name']), 'last_name' => trim((string) ($data['last_name'] ?? '')), 'garage_enabled' => $request->boolean('garage_enabled'),
                'garage_price_shown' => $request->boolean('garage_price_shown'),
                'buyer_show_vin' => $user->buyerSeesAll() && $request->boolean('buyer_show_vin'), 'buyer_share' => $request->boolean('buyer_share'),
                // Роли парковки и главного админа CRM не правит (`KEPT_ROLES`): Сергей Николаев — управляющий и покупатель с гаражом.
                'roles' => [Role::Buyer, ...($request->boolean('contractor') ? [Role::Contractor] : []),
                    ...array_values(array_filter(self::KEPT_ROLES, fn (Role $r) => $user->hasRole($r)))]]);
            // VIN и «Поделиться» видны ему сразу, как после «Что видит» менеджера.
            $user->wasChanged(['buyer_show_vin', 'buyer_share']) && app(\App\Live\Publisher::class)->refresh(\App\Live\Topics::user($user->id), ['/offers', '/account']);
            if ($data['manager_id'] ?? null) {
                $transfer($user, User::find($data['manager_id']));
            }

            return back()->with('toast', 'Сохранено');
        }
        // Себя из администраторов не разжаловать: иначе в панель никто не зайдёт — data() оставляет Admin.
        $data = $this->data($request, $user);
        // Сняли «Менеджер» у того, у кого есть покупатели, — они переходят к выбранному менеджеру (без него не сохраняем).
        $leaving = $user->isManager() && ! in_array(Role::Manager, $data['roles'], true) && $user->buyers()->exists();
        if ($leaving) {
            $to = $request->validate(['transfer_to' => ['required', Rule::exists('users', 'id')->whereNot('id', $user->id)->where(fn ($q) => $q->whereJsonContains('roles', Role::Manager->value))]],
                ['transfer_to.required' => 'Нужен менеджер, к которому перейдут покупатели'])['transfer_to'];
        }
        // Роль ждущему через шторку — это и есть допуск: без approved_at менеджер остался бы за стеной и пропал бы из «Ждут».
        if (! $user->isApproved() && $data['roles'] !== [Role::Visitor]) {
            $data += ['approved_at' => now(), 'approved_by' => $request->user()->id, 'rejected_at' => null];
        }
        DB::transaction(function () use ($user, $data, $leaving, $transfer) {
            if ($leaving) {
                $target = User::find(request()->input('transfer_to'));
                $user->buyers()->get()->each(fn (User $buyer) => $transfer($buyer, $target));
            }
            $user->update($data);
        });
        // Группы — видов его ролей (UserGroup): менеджеру — для волн показа, модератору — общие предложения.
        $before = $user->userGroups()->pluck('user_groups.id')->all();
        $user->syncUserGroups([...(array) $request->input('moderator_groups', []), ...(array) $request->input('manager_groups', [])]);
        if ($user->isManager() && $before !== $user->userGroups()->pluck('user_groups.id')->all()) {
            $sync->all();
        }

        return back()->with('toast', 'Сохранено');
    }

    /**
     * Сделать сотрудника покупателем (14.11.2026, Олег Данилин): отдельная дверь, потому что покупатель — не роль
     * сотрудника. Собирает менеджера, что он видит и есть ли доступ; при живых делах и своих покупателях не
     * сохраняет, пока их не передадут.
     */
    public function toBuyer(Request $request, User $user, MakeBuyer $makeBuyer)
    {
        $me = $request->user();
        abort_unless(self::manages($me, $user) && ! $user->is($me) && $user->isApproved() && ! $user->isBuyer() && ! self::onPark(), 404);

        $data = $request->validate([
            'manager_id' => ['required', Rule::exists('users', 'id')
                ->whereNot('id', $user->id)
                ->whereNotNull('approved_at')
                ->where(fn ($q) => $q->whereJsonContains('roles', Role::Manager->value))],
            'buyer_sees' => ['required', Rule::in(['all', 'picked'])],
            'access' => ['nullable', 'boolean'],
            'contact' => ['nullable', 'string', 'max:190'],
            // Свои покупатели не остаются без менеджера: к кому перейдут — обязательный выбор.
            'transfer_to' => [Rule::requiredIf(fn () => $user->buyers()->exists()), 'nullable', Rule::exists('users', 'id')
                ->whereNot('id', $user->id)
                ->whereNotNull('approved_at')
                ->where(fn ($q) => $q->whereJsonContains('roles', Role::Manager->value))],
        ], [
            'manager_id.required' => 'Менеджер не выбран',
            'transfer_to.required' => 'Нужен менеджер, к которому перейдут покупатели',
        ]);
        if ($request->boolean('access') && ! $user->hasSignInContact() && ! filled($data['contact'] ?? null)) {
            throw ValidationException::withMessages(['contact' => 'Нужен телефон или почта для входа']);
        }

        $manager = User::findOrFail($data['manager_id']);
        $transferTo = isset($data['transfer_to']) ? User::find($data['transfer_to']) : null;
        $makeBuyer($user, $manager, $data['buyer_sees'], $request->boolean('access'), $transferTo, $data['contact'] ?? null);

        return redirect(self::base().'?preset=buyers&manager='.$manager->id)
            ->with('toast', $user->shortName().' теперь покупатель '.$manager->shortName());
    }

    /**
     * Сделать покупателя менеджером (14.11.2026): обратная дверь к «Сделать покупателем…». Снимает покупательские
     * группы и показы, ставит менеджерские роли; группы менеджера админ выбирает уже в карточке. Если у покупателя
     * ещё нет пароля — сразу выдаём ссылку на новый и показываем её в карточке.
     */
    public function toManager(Request $request, User $user, MakeManager $makeManager, IssuePasswordLink $issue)
    {
        $me = $request->user();
        abort_unless(self::manages($me, $user) && ! $user->is($me) && $user->isApproved() && $user->isBuyer() && ! self::onPark(), 404);

        $data = $request->validate([
            'contact' => [Rule::requiredIf(fn () => ! $user->hasSignInContact()), 'nullable', 'string', 'max:190'],
            'password' => ['nullable', 'boolean'],
        ], [
            'contact.required' => 'Нужен телефон или почта для входа',
        ]);

        $makeManager($user, $me, $data['contact'] ?? null);

        $redirect = redirect(self::base().'/'.$user->id)->with('toast', $user->shortName().' теперь менеджер');
        if ($request->boolean('password')) {
            $redirect->with('password_link', ['user' => $user->id, 'url' => $issue($user, $me)]);
        }

        return $redirect;
    }

    /**
     * На парковке (31.10.2026): имя и контакты — как в CRM, вместо ролей CRM — роль на парковке и город; роли CRM и сайта
     * не трогаются. Себе роль парковки администратор не меняет — иначе парковкой некому управлять.
     */
    private function updateOnPark(Request $request, User $user, SetParkRole $parkRole)
    {
        $contacts = $this->contacts($request, $user);
        $user->update($contacts);
        if (! $user->is($request->user())) {
            $data = $request->validate(['kind' => ['required', Rule::in(array_keys(ParkRoles::KINDS))], 'park_city_id' => self::cityRule(), 'park_requests_city_id' => self::cityRule()]);
            $parkRole($user, $data['kind'], isset($data['park_city_id']) ? (int) $data['park_city_id'] : null);
            $user->update(['park_requests_city_id' => isset($data['park_requests_city_id']) ? (int) $data['park_requests_city_id'] : null]);
        }

        return back()->with('toast', 'Сохранено');
    }

    /** Закрыть доступ к парковке — админ парковки, не себе. */
    public function revokePark(Request $request, User $user, RevokePark $revoke)
    {
        abort_unless(self::onPark() && self::manages($request->user(), $user) && ! $user->is($request->user()), 404);
        $revoke($user, $request->user());

        return redirect(self::base())->with('toast', 'Доступ к парковке закрыт');
    }

    /** Ссылка управляющему или приёмщику парковки: одноразовая, со сроком; строка ссылки — общий `invites.row`. */
    public function parkInvite(Request $request, IssueInvite $issue)
    {
        abort_unless(self::onPark() && self::opens($request->user()), 404);
        $data = $request->validate(['expires_at' => ['required', 'date', 'after:now'], 'park_city_id' => self::cityRule()]);
        $invite = $issue->park($request->user(), Carbon::parse($data['expires_at']), $request->boolean('park_readonly'), isset($data['park_city_id']) ? (int) $data['park_city_id'] : null);

        return redirect(InviteController::home())->with('invite', $invite->id);
    }

    /** Город управляющего — один из городов парковок; пусто — весь парк. */
    private static function cityRule(): array
    {
        return ['nullable', 'integer', Rule::in(array_keys(City::options()))];
    }

    /** Имя и контакты: чем-то человек должен входить — телефон, почта или логин. */
    private function contacts(Request $request, ?User $user = null): array
    {
        // Логин хранится и проверяется на уникальность строчными — приводим до валидации.
        $request->merge([
            'phone' => $request->filled('phone') ? Phone::normalize($request->input('phone')) : null,
            'login' => mb_strtolower(trim((string) $request->input('login'))) ?: null,
        ]);
        // Сотрудник и исполнитель вывоза (06.12.2026, `PersonPassport`): бывает без входа и без фамилии — его просто выбирают в вывозе.
        $loose = $user && PersonPassport::of($user);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:60'],
            'last_name' => [$loose ? 'nullable' : 'required', 'string', 'max:60'],
            'phone' => ['nullable', 'digits:11', Rule::unique('users', 'phone')->ignore($user)],
            'email' => ['nullable', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user)],
            'login' => ['nullable', 'string', \App\Http\Auth\InviteController::LOGIN_RULE, Rule::unique('users', 'login')->ignore($user)],
        ], ['login.regex' => 'Логин латиницей, от трёх знаков: буквы, цифры, точка']);
        $data += ['phone' => null, 'email' => null, 'login' => null];
        if (! $loose && ! $data['phone'] && ! $data['email'] && ! $data['login']) {
            throw ValidationException::withMessages(['phone' => 'Нужен телефон, почта или логин: чем-то человек должен входить']);
        }

        return ['first_name' => trim($data['first_name']), 'last_name' => trim((string) $data['last_name']), 'email' => $data['email'] ?: null,
            'phone' => $data['phone'] ?: null, 'login' => $data['login']];
    }

    private function data(Request $request, ?User $user = null): array
    {
        // У себя роль не меняется — селект отключён и в запрос не попадает.
        $self = $user?->is($request->user()) ?? false;
        $parkRoles = array_values(array_filter(self::KEPT_ROLES, fn (Role $r) => (bool) $user?->hasRole($r)));
        $data = $this->contacts($request, $user) + $request->validate([
            // У кого есть роль парковки, CRM-ролей может не быть вовсе.
            'roles' => [$self || $parkRoles ? 'nullable' : 'required', 'array', 'min:1'],
            'roles.*' => [Rule::in(array_map(fn (Role $r) => $r->value, self::ROLES))],
        ], [
            'roles.required' => 'Нужна хотя бы одна роль',
            'roles.min' => 'Нужна хотя бы одна роль',
        ]);
        // Ролей бывает несколько; себе админ «Админ» не снимет — остаётся при любых галках.
        $roles = array_map(fn ($r) => Role::from($r), (array) ($data['roles'] ?? []));
        // Супер-покупатель — покупатель, а не сотрудник: с другими ролями не совмещается, кроме исполнителя вывоза.
        if (in_array(Role::SuperBuyer, $roles, true) && (array_diff(array_map(fn (Role $r) => $r->value, $roles), [Role::SuperBuyer->value, Role::Contractor->value]) || $parkRoles || $self)) {
            throw ValidationException::withMessages(['roles' => 'Супер-покупатель совмещается только с исполнителем вывоза']);
        }
        // Поставщик (partner.xcar.ru) — только поставщик и только со своим вендором: ни сайта, ни CRM ему нельзя.
        if (in_array(Role::Supplier, $roles, true) && (count($roles) > 1 || $parkRoles || $self)) {
            throw ValidationException::withMessages(['roles' => 'Поставщик не совмещается с другими ролями']);
        }
        if (in_array(Role::Supplier, $roles, true)) {
            $data['vendor_id'] = (int) $request->validate(['vendor_id' => ['required', Rule::exists('vendors', 'id')->whereNull('crm_vendor_id')]], ['vendor_id.required' => 'Вендор не выбран'])['vendor_id'];
        } else {
            $data['vendor_id'] = null;
        }
        if ($self && ! in_array(Role::Admin, $roles, true)) {
            $roles[] = Role::Admin;
        }
        // Роли парковки остаются, какими их сделала парковка.
        $data['roles'] = array_values(array_unique([...$roles, ...$parkRoles], SORT_REGULAR));
        $request->validate(['crm_areas' => ['nullable', 'array'], 'crm_areas.*' => [Rule::in(CrmArea::values())]]);
        // Галки областей — модератору сверх черновиков (почта CRM).
        $data['access'] = in_array(Role::Moderator, $data['roles'], true) ? array_values(array_intersect(CrmArea::values(), (array) $request->input('crm_areas', []))) : [];
        $data['notification_settings'] = array_merge($user?->notification_settings ?? [], ['mail' => $request->boolean('mail')]);
        // Гараж по тумблеру — только у супер-покупателя (у покупателя — своя ветка `update`), остальным гараж даёт роль.
        $data['garage_enabled'] = in_array(Role::SuperBuyer, $data['roles'], true) && $request->boolean('garage_enabled');
        $data['garage_price_shown'] = in_array(Role::SuperBuyer, $data['roles'], true) && $request->boolean('garage_price_shown');
        // Наша доля навара по гаражу (12.11.2026, у каждого менеджера своя): от неё вознаграждение при продаже, пусто — 60 %.
        // В шторке с 16.11.2026 — доля менеджера (`garage_manager_share`), храним нашу: 100 минус она.
        $share = $request->validate(['garage_manager_share' => ['nullable', 'integer', 'min:0', 'max:100']], [], ['garage_manager_share' => 'доля'])['garage_manager_share'] ?? null;
        $data['garage_share'] = in_array(Role::Manager, $data['roles'], true) && $share !== null && $share !== '' ? 100 - (int) $share : null;
        // Менеджеру от разницы в сделке (13.11.2026): вознаграждение по умолчанию при принятии, пусто — не подставляется.
        $dealShare = $request->validate(['deal_share' => ['nullable', 'integer', 'min:0', 'max:100']], [], ['deal_share' => 'доля'])['deal_share'] ?? null;
        $data['deal_share'] = in_array(Role::Manager, $data['roles'], true) && $dealShare !== null && $dealShare !== '' ? (int) $dealShare : null;
        $data['consent_precheck'] = in_array(Role::Manager, $data['roles'], true) && $request->boolean('consent_precheck');
        $data['extra_ask_button'] = in_array(Role::Manager, $data['roles'], true) && $request->boolean('extra_ask_button');
        // Модераторы жмут за него «Беру в работу» без согласования админа (07.12.2026, Сахиб; `User::takesForManager`).
        $data['staff_takes'] = in_array(Role::Manager, $data['roles'], true) && $request->boolean('staff_takes');

        return $data;
    }

    private function presetOf(User $user): string
    {
        return match (true) {
            $user->isStaff() => 'staff', $user->isManager() => 'managers', $user->isSuperBuyer() => 'buyers', $user->isParking() => 'park', $user->isLogist() || $user->isDriver() || $user->isContractor() => 'logistics', $user->isSupplier() => 'suppliers', $user->hasRole(Role::Visitor) => 'visitors', default => 'staff'
        };
    }
}
