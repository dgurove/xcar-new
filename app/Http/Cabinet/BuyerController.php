<?php

namespace App\Http\Cabinet;

use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\PartyRules;
use App\Chats\Chat;
use App\Live\Publisher;
use App\Live\Topics;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Interest;
use App\Offers\InterestState;
use App\Offers\Jobs\RetractOfferNotices;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\Showing;
use App\Support\ListPrefs;
use App\Support\Sort;
use App\Users\Actions\CloseBuyerAccess;
use App\Users\Actions\GiveBuyerAccess;
use App\Users\Actions\IssuePasswordLink;
use App\Users\BuyerGroup;
use App\Users\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Покупатели менеджера: группы и люди одним списком, страница человека. */
class BuyerController
{
    /** Справочник — по имени (владелец 06.10.2026); дата и сколько видит — выбором. */
    public const SORTS = ['name' => ['Имя', 'asc'], 'created' => ['Дата добавления', 'desc'], 'seen' => ['Видит предложений', 'desc']];

    public function index(Request $request)
    {
        $me = $request->user();
        ListPrefs::sync($request, 'buyers', view: false, keep: ['sort']);
        $term = trim((string) $request->query('q'));
        // С доступом и без (11.11.2026, владелец: «разделить понятия»): пилюли над списком; поиск — по всем, у строки без
        // доступа — пометка. Сортировка «Видит предложений» — только у тех, кто видит.
        $access = $request->query('access') === 'none' ? 'none' : 'open';
        // Держатель гаража (`User::keepsBuyers`, 26.11.2026) — клиенты только данными: все одним списком, без доступа, групп,
        // интереса и приглашений.
        $manages = $me->isManager();
        $sorts = $access === 'none' && ! $term ? array_diff_key(self::SORTS, ['seen' => 1]) : self::SORTS;
        $sort = Sort::from($request->query('sort'), $sorts, 'name');
        $accessCounts = $me->buyers()->selectRaw('count(*) filter (where buyer_access_at is not null) as open, count(*) filter (where buyer_access_at is null) as none')
            ->reorder()->first()?->only(['open', 'none']) ?? ['open' => 0, 'none' => 0];
        // «Видит N» — подзапросом в той же выборке (было по два запроса на человека); аватары — сразу.
        $q = $me->buyers()->with(['groups', 'media' => fn ($m) => $m->where('collection_name', 'avatar')])
            ->when(! $term && $manages, fn ($q) => $access === 'none' ? $q->whereNull('users.buyer_access_at') : $q->withBuyerAccess())
            ->when($sort->key === 'seen', fn ($q) => $q->orderByRaw("(users.buyer_sees <> 'picked') ".$sort->dir()))
            ->orderBy(match ($sort->key) {
                'created' => 'users.created_at', 'seen' => 'seen_count', default => 'users.name'
            }, $sort->dir())->orderBy('users.id')
            // «Выбранные» — то же правило, что `Offer::scopeVisibleTo` у покупателя: срочное — всем, остальное — показом лично
            // или через группу (11.11.2026: без срочного число в списке было меньше, чем на странице покупателя).
            ->addSelect(['seen_count' => Offer::query()->selectRaw('count(*)')->where('state', OfferState::Open)
                ->where(fn ($p) => $p->where(fn ($u) => $u->urgent())->orWhereHas('showings', fn ($s) => $s->where('manager_id', $me->id)
                    ->where(fn ($w) => $w->whereColumn('showings.user_id', 'users.id')
                        ->orWhereIn('showings.group_id', DB::table('buyer_group_user')->select('group_id')->whereColumn('buyer_group_user.user_id', 'users.id')))))
                ->whereHas('viewers', fn ($v) => $v->where('user_id', $me->id)->where('opens_at', '<=', now()))]);
        if ($term) {
            $q->search($term);
        }
        $buyers = $q->paginate(50)->withQueryString();

        // Группы — свои объекты над списком (при поиске не показываются: ищут людей); на строке —
        // сколько человек и сколько предложений открыто группе.
        $groups = $term || ! $manages ? collect() : $me->ownGroups()->withCount('members')->get();
        $groupSeen = $groups->isEmpty() ? collect() : Showing::whereIn('group_id', $groups->pluck('id'))
            ->whereHas('offer', fn ($o) => $o->where('state', OfferState::Open))
            ->selectRaw('group_id, count(*) as n')->groupBy('group_id')->pluck('n', 'group_id');

        // Числа на строках — одним проходом: сколько машин видит и сколько интересов в работе.
        $ids = $buyers->pluck('id')->all();
        // Видящий всё видит всё открытое менеджеру — одно число на всех.
        $all = Offer::where('state', OfferState::Open)->whereHas('viewers', fn ($v) => $v->where('user_id', $me->id)->where('opens_at', '<=', now()))->count();
        $seen = $buyers->getCollection()->mapWithKeys(fn ($b) => [$b->id => $b->buyerSeesAll() ? $all : (int) $b->seen_count]);
        $interests = Interest::whereIn('user_id', $ids)->where('state', InterestState::New)->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');
        // Строка «Интерес» над списком: новых — лаймом, иначе сколько всего.
        $mine = Interest::ofManager($me);
        $interestAll = $term ? 0 : (clone $mine)->count();
        $interestNew = $term ? 0 : $mine->where('state', InterestState::New)->count();

        // Один экран по двум адресам (12.10.2026): «Сделки → Покупатели» и кабинет. «Пригласить» из кабинета — в кабинетные
        // «Ссылки»; админу-менеджеру `/account/invites` — его приглашения сотрудников, ему — ссылки в «Покупателях».
        $base = $request->is('account/*') ? '/account/buyers' : '/buyers';

        return view('cabinet.buyers.index', [
            'manages' => $manages,
            'base' => $base,
            'invitesUrl' => $base === '/account/buyers' && ! $me->isAdmin() ? '/account/invites' : '/buyers/invites',
            'interestNew' => $interestNew,
            'interestAll' => $interestAll,
            'buyers' => $buyers,
            'access' => $access,
            'accessCounts' => array_map('intval', $accessCounts),
            'sort' => $sort,
            'groups' => $groups,
            'groupSeen' => $groupSeen,
            'term' => $term,
            'seen' => $seen,
            'interests' => $interests,
        ]);
    }

    public function show(Request $request, User $user)
    {
        $me = $request->user();
        $user->load(['groups', 'party']);
        // Скан паспорта прикрепляется к контрагенту — он нужен и до первого сохранения полей.
        $user->party ?? $user->setRelation('party', Party::forUser($user));

        // Без доступа (11.11.2026) — ничего не видит: ни числа, ни списка, ни показов — экран их и не рисует.
        $access = $user->hasBuyerAccess();
        $direct = $access ? Showing::where('manager_id', $me->id)->where('user_id', $user->id)->pluck('offer_id')->all() : [];
        // Видит всё открытое менеджеру — списка нет (это весь его каталог), только число.
        $seesAll = $user->buyerSeesAll();
        $seenCount = $access ? Offer::where('state', OfferState::Open)->visibleTo($user)->count() : 0;
        $offers = $seesAll || ! $access ? collect() : Offer::with(['settlement', 'media', 'favorites'])->where('state', OfferState::Open)->visibleTo($user)->orderByDesc('published_at')->get();
        // Через какую группу пришёл показ — чипом на карточке; прямой показ снимается здесь же.
        $via = $offers->isEmpty() ? collect() : Showing::where('manager_id', $me->id)->whereIn('offer_id', $offers->pluck('id'))->whereIn('group_id', $user->groups->pluck('id'))->with('group')->get()->groupBy('offer_id');

        // Пришли из шапки чата — «‹ Чат» вместо «‹ Покупатели».
        $chat = $request->integer('chat') ? Chat::whereKey($request->integer('chat'))->where('user_id', $user->id)->where('manager_id', $me->id)->first() : null;

        return view('cabinet.buyers.show', [
            'manages' => $me->isManager(),
            'back' => $chat ? ['Чат', \App\Chats\Chat::path($chat->id)] : null,
            'buyer' => $user,
            'groups' => $me->ownGroups,
            'offers' => $offers,
            'seesAll' => $seesAll,
            'seenCount' => $seenCount,
            'direct' => $direct,
            'via' => $via,
            'interests' => $interests = $user->interests()->with('offer', 'offer.media')->latest()->get(),
            'visible' => Offer::visibleIdsTo($me, $interests->pluck('offer')),
            // Строки — как в «Чатах» (`Chat::withLast` + `x-chat.row`): удалённое не видно текстом, ссылки очищены.
            'chats' => Chat::withLast()->where('user_id', $user->id)->where('manager_id', $me->id)->orderByDesc('last_message_at')->get(),
            'link' => session('password_link'),
        ]);
    }

    /**
     * Что видит покупатель (12.10.2026): всё, что открыто менеджеру, или только открытое вручную; VIN в режиме «все»; «Поделиться» —
     * галкой в любом режиме (17.12.2026, `buyer_share`).
     * Ручные показы при переключении не трогаются — вернулся к «выбранным», выбор прежний. VIN «всем» в «выбранных» не хранится
     * (17.12.2026): галка там скрыта, но уходила формой и сама открывала VIN при возврате к «все».
     */
    public function sees(Request $request, User $user)
    {
        abort_unless($user->hasBuyerAccess(), 404);
        $data = $request->validate(['buyer_sees' => ['required', 'in:all,picked']]);
        $user->update(['buyer_sees' => $data['buyer_sees'], 'buyer_show_vin' => $data['buyer_sees'] === 'all' && $request->boolean('buyer_show_vin'), 'buyer_share' => $request->boolean('buyer_share')]);
        app(Publisher::class)->refresh(Topics::user($user->id), ['/offers', '/account']);
        RetractOfferNotices::forUser($user);

        return back()->with('toast', $data['buyer_sees'] === 'picked' ? 'Видит только выбранные' : 'Видит все предложения');
    }

    /** В каких группах покупатель — чипы с автосохранением. */
    public function groups(Request $request, User $user)
    {
        $me = $request->user();
        $ids = collect($request->input('groups', []))->map(fn ($v) => (int) $v)->all();
        $allowed = BuyerGroup::whereIn('id', $ids)->where('manager_id', $me->id)->pluck('id')->all();
        $user->groups()->sync(collect($allowed)->mapWithKeys(fn ($id) => [$id => ['created_at' => now()]])->all());
        RetractOfferNotices::forUser($user);

        return back()->with('toast', 'Группы сохранены');
    }

    /** Паспорт покупателя для ДКП — у его контрагента (физлицо). */
    public function passport(Request $request, User $user)
    {
        PartyRules::squeeze($request);
        $data = $request->validate(PartyRules::passport('buyer'), PartyRules::messages(), ['buyer.name' => 'ФИО'])['buyer'];
        $party = Party::forUser($user);
        $party->fill(['kind' => PartyKind::Person] + array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v, $data))->save();
        // Поправили ФИО — имя покупателя в списках за ним (`SaveBuyerData::renameBuyer`).
        \App\Billing\Actions\SaveBuyerData::renameBuyer($party);
        // Паспорт со сканом готов — счёт и договор его сделок встают сами.
        PassportScanController::resyncFor($user, $request->user(), app(SyncDealInvoices::class));

        return back()->with('toast', 'Паспорт сохранён');
    }

    /** «Дать доступ» покупателю без доступа: телефон или почта (если нет), что видит и пароль — шторкой входа (`GiveBuyerAccess`). */
    public function access(Request $request, User $user, GiveBuyerAccess $give)
    {
        $sees = $request->validate(['buyer_sees' => ['nullable', 'in:all,picked']])['buyer_sees'] ?? 'all';

        return back()->with('credentials', $give($user, $request->input('contact'), $sees))->with('toast', 'Доступ открыт');
    }

    /** «Закрыть доступ»: войти не может и ничего не видит, покупателем остаётся (`CloseBuyerAccess`). */
    public function closeAccess(Request $request, User $user, CloseBuyerAccess $close)
    {
        $close($user);

        return back()->with('toast', 'Доступ закрыт');
    }

    public function passwordLink(Request $request, User $user, IssuePasswordLink $issue)
    {
        $me = $request->user();

        return back()->with('password_link', ['user' => $user->id, 'url' => $issue($user, $me)]);
    }
}
