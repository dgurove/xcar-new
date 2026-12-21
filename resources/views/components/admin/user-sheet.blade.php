{{-- Шит «Изменить» человека (админ): имя, у покупателя менеджер, у остальных контакты, роли галками и доступ;
     ниже «Войти как», ссылка на новый пароль, закрыть доступ или удалить. Открывается сам, если ссылка на пароль только что выдана.
     07.10.2026: поля строками (.fields), кнопка .sheet-foot. На парковке (31.10.2026) — контакты у всех, вместо ролей CRM —
     роль на парковке и город (себе не меняют), внизу «Закрыть доступ к парковке». --}}
@props(['user', 'managers', 'link' => null, 'base', 'me', 'toManagerBlockers' => null])
@php
    use App\Http\Admin\UserController;
    $park = \App\Support\Surface::current() === \App\Support\Surface::Park;
    // Блокеры перехода в менеджеры приходят пачкой на список; карточка может не передать их вовсе.
    $toManagerBlockers = is_array($toManagerBlockers) ? $toManagerBlockers : [];
@endphp
{{-- Не прошло проверку — шторка этого человека открывается снова с ошибками (old('_user')). --}}
<x-ui.sheet id="user-{{ $user->id }}" :title="$user->name" tall :open="($link['user'] ?? null) === $user->id || (int) old('_user') === $user->id">
    @if (($link['user'] ?? null) === $user->id)
        <x-ui.share-link :url="$link['url']" title="Ссылка для нового пароля" show-url class="mb-6">
            <x-slot:below><p class="text-sm text-ink-muted">Действует сутки, один раз. Передать {{ $user->shortName() }} любым способом</p></x-slot:below>
        </x-ui.share-link>
        <x-users.link-mail :user="$user" :url="$link['url']" class="-mt-3 mb-6"/>
    @endif
    {{-- Пуши (30.11.2026, Макаров две недели без пушей, и никто не знал): что сообщил его телефон (`push-sync.js` → `/push/state`),
         без запроса на человека — только `notification_settings`. --}}
    @php
        $ns = $user->notification_settings ?? [];
        $pd = $ns['push_device'] ?? null;
        $pushState = match (true) {
            ($ns['push'] ?? null) !== true => 'не включены',
            ! $pd => 'включены',
            $pd['permission'] === 'denied' => 'запрещены на телефоне',
            $pd['permission'] === 'default' => 'разрешение отозвано',
            ! ($pd['subscribed'] ?? false) => 'подписка пропала',
            default => 'работают',
        };
        $pushBad = in_array($pushState, ['запрещены на телефоне', 'разрешение отозвано', 'подписка пропала'], true);
    @endphp
    <div class="list mb-3"><div class="row justify-between"><span class="text-ink-muted">Пуши</span><span @class(['text-danger' => $pushBad])>{{ $pushState }}@if ($pd && $pushBad) <span class="text-ink-muted">{{ \App\Support\Ago::day(\Illuminate\Support\Carbon::parse($pd['at'])) }}</span>@endif</span></div></div>
    <form method="post" action="{{ $base }}/{{ $user->id }}" class="user-form flex flex-col gap-3">
        @csrf @method('put')
        <input type="hidden" name="_user" value="{{ $user->id }}">
        <div class="fields">
            <x-ui.field name="first_name" id="user-first-{{ $user->id }}" label="Имя" :value="$user->first_name" required/>
            <x-ui.field name="last_name" id="user-last-{{ $user->id }}" label="Фамилия" :value="$user->last_name" :required="! $user->isBuyer() && ! \App\Users\PersonPassport::of($user)"/>
        </div>
        @if ($park)
            <div class="fields">
                <x-ui.field name="phone" label="Телефон" type="tel" :value="$user->phoneFormatted()"/>
                <x-ui.field name="email" label="Почта" type="email" :value="$user->email"/>
                <x-ui.field name="login" label="Логин" :value="$user->login" autocapitalize="none"/>
            </div>
            @unless ($user->is($me))
                @php $kind = old('kind', \App\Park\Roles::kindOf($user)); @endphp
                <div class="field">
                    <span class="field-label">Роль на парковке</span>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach (\App\Park\Roles::KINDS as $key => $label)
                            <label class="choice"><input type="radio" name="kind" value="{{ $key }}" @checked($kind === $key)><span>{{ $label }}</span></label>
                        @endforeach
                    </div>
                    @error('kind')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <x-park.city-field :city="$user->park_city_id" :requests="$user->park_requests_city_id" with-requests/>
            @endunless
        @elseif ($user->isBuyer())
            {{-- Логин и контакты — строкой текста (10.10.2026: «что-то чипами, что-то текстом»). --}}
            <div class="detail-line !mt-0 text-sm text-ink-muted">
                @if ($user->login)<span class="nums">{{ $user->login }}</span>@endif
                @if ($user->phone)<x-ui.tel :value="$user->phone"/>@endif
                @if ($user->email)<x-ui.email :value="$user->email"/>@endif
            </div>
            <div class="fields">
                <x-ui.field name="manager_id" label="Менеджер" :options="$managers->mapWithKeys(fn ($m) => [$m->id => $m->name])" :value="$user->manager_id" placeholder="Без менеджера"/>
            </div>
            <x-admin.garage-toggle :user="$user"/>
            {{-- VIN и «Поделиться» — те же галки, что у менеджера в «Что видит» (17.12.2026). VIN «всем» — только когда он видит все
                 предложения (`Offer::vinOpenTo`); у «выбранных» VIN открывает менеджер в показе. --}}
            @if ($user->buyerSeesAll())
                <x-ui.check name="buyer_show_vin" :checked="$user->buyer_show_vin" id="buyer-vin-{{ $user->id }}">Показывать VIN</x-ui.check>
            @endif
            <x-ui.check name="buyer_share" :checked="$user->buyer_share" id="buyer-share-{{ $user->id }}">Может делиться</x-ui.check>
            <x-ui.check name="contractor" :checked="$user->isContractor()" id="contractor-{{ $user->id }}">Исполнитель вывоза</x-ui.check>
        @else
            <div class="fields">
                <x-ui.field name="phone" label="Телефон" type="tel" :value="$user->phoneFormatted()"/>
                <x-ui.field name="email" label="Почта" type="email" :value="$user->email"/>
                <x-ui.field name="login" label="Логин" :value="$user->login" autocapitalize="none"/>
            </div>
            {{-- Роли галками: их может быть несколько (менеджер и модератор, админ и менеджер…). Под каждой отмеченной — её
                 настройки. Себе «Админ» не снять. --}}
            @php $checked = old('roles', ($user->roles ?? collect())->map->value->all()); @endphp
            <div class="field">
                <span class="field-label">Роли</span>
                <div class="flex flex-wrap gap-x-5 gap-y-2.5">
                    @foreach (UserController::ROLES as $r)
                        <label class="check">
                            <input type="checkbox" switch name="roles[]" value="{{ $r->value }}" @checked(in_array($r->value, $checked, true)) @if ($r === \App\Users\Role::Admin && $user->is($me)) disabled @endif>
                            <span>{{ $r->label() }}</span>
                        </label>
                    @endforeach
                </div>
                @error('roles')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            {{-- Сняли «Менеджер» у того, у кого есть покупатели, — к кому они перейдут. --}}
            @if ($user->isManager() && ($buyers = $user->buyers()->count()))
                <div data-transfer class="fields">
                    <x-ui.field name="transfer_to" :label="'Передать покупателей ('.$buyers.')'" :options="$managers->reject(fn ($m) => $m->is($user))->mapWithKeys(fn ($m) => [$m->id => $m->name])" placeholder="Не выбран"/>
                </div>
            @endif
            <div data-managers class="flex flex-col gap-3">
                <x-admin.group-picker :groups="\App\Users\UserGroup::ofKind(\App\Users\UserGroup::MANAGERS)->get()" :user="$user" name="manager"/>
                {{-- Доля навара по гаражу (12.11.2026): от неё вознаграждение при продаже (`Deal::suggestedCommission`). Не
                     задана — стоит общая `Deal::GARAGE_SHARE` значением, а не серой подсказкой: подсказка читалась как данные.
                     С 16.11.2026 — долей менеджера (владелец: «всегда писали вознаграждение менеджеру», как «Менеджеру от
                     разницы» рядом): хранится по-прежнему наша (`users.garage_share`), здесь — 100 минус она. --}}
                {{-- Менеджеру от разницы в сделке (13.11.2026, владелец: «у Сахиба по умолчанию 50:50»): вознаграждение по умолчанию
                     при принятии (`Deal::defaultCommission`). Пусто — не подставляется. --}}
                <div class="fields">
                    <x-ui.field name="garage_manager_share" :id="'garage-share-'.$user->id" label="Менеджеру от навара в гараже, %" :value="old('garage_manager_share', 100 - ($user->garage_share ?? \App\Offers\Deal::GARAGE_SHARE))"/>
                    <x-ui.field name="deal_share" :id="'deal-share-'.$user->id" label="Менеджеру от разницы, %" :value="old('deal_share', $user->deal_share)"/>
                </div>
                {{-- Доп. запрос до «Беру в работу» (20.11.2026, Корабельников): по грузовым Альфы сначала ПТС и осмотр (`Deal::needsPrecheck`). --}}
                <x-ui.check name="consent_precheck" :checked="old('consent_precheck', $user->consent_precheck)" id="precheck-{{ $user->id }}">Грузовые Альфы: сначала доп. запрос ПТС и осмотра</x-ui.check>
                {{-- «Доп. запрос…» рядом с «Беру в работу» (27.11.2026, Корабельников): сам отмечает, что запросить (`Offers\ExtraWant`). --}}
                <x-ui.check name="extra_ask_button" :checked="old('extra_ask_button', $user->extra_ask_button)" id="extra-ask-button-{{ $user->id }}">Кнопка «Доп. запрос…» у «Беру в работу»</x-ui.check>
                {{-- «Беру в работу» за него модератор жмёт сам, с «Вы уверены?», без согласования админа (07.12.2026, Сахиб; `Offers\TakeApprovals`). --}}
                <x-ui.check name="staff_takes" :checked="old('staff_takes', $user->staff_takes)" id="staff-takes-{{ $user->id }}">Модераторы жмут «Беру в работу» без согласования</x-ui.check>
            </div>
            <div data-super class="flex flex-col gap-3">
                <x-admin.garage-toggle :user="$user"/>
            </div>
            <div data-crm class="flex flex-col gap-3">
                <x-admin.crm-access-fields :areas="$user->access ?? []" :user="$user"/>
            </div>
            {{-- Поставщик (partner.xcar.ru, 07.11.2026) — его вендор. --}}
            <div data-supplier class="fields">
                <x-ui.field name="vendor_id" label="Вендор поставщика" :options="\App\Vendors\Vendor::query()->whereNull('crm_vendor_id')->where('is_active', true)->orderBy('name')->pluck('name', 'id')" placeholder="Не выбран" :value="old('vendor_id', $user->vendor_id)"/>
            </div>
            <x-ui.check name="mail" :checked="$user->wantsMail()">Письма о событиях</x-ui.check>
        @endif
        <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
    </form>
    @if (! $park && ! $user->isBuyer() && ! $user->is($me) && ! $user->isOwner() && $user->isApproved())
        {{-- Покупатель — отдельная дверь, а не ещё одна галка ролей (14.11.2026): у него менеджер и своя карточка. --}}
        <div class="mt-3 flex flex-col gap-2" data-controller="sheet">
            <p class="text-sm text-ink-muted">Покупатель не входит в роли сотрудников. У него один менеджер и своя карточка.</p>
            <x-ui.button type="button" variant="secondary" size="sm" class="self-start" data-action="sheet#open">Сделать покупателем…</x-ui.button>
            <x-admin.to-buyer-sheet :user="$user" :managers="$managers" :base="$base"/>
        </div>
    @endif
    @if (! $park && $user->isBuyer() && ! $user->is($me) && ! $user->isOwner())
        {{-- Обратная дверь (14.11.2026): покупатель становится менеджером. Группы менеджера — уже в карточке, чтобы
             переход не смешивал покупательские и менеджерские группы. --}}
        <div class="mt-3 flex flex-col gap-2" data-controller="sheet">
            <p class="text-sm text-ink-muted">Менеджер видит цены, подтверждает, ведёт сделки и заводит своих покупателей.</p>
            <x-ui.button type="button" variant="secondary" size="sm" class="self-start" data-action="sheet#open">Сделать менеджером…</x-ui.button>
            <x-admin.to-manager-sheet :user="$user" :base="$base" :blockers="$toManagerBlockers[$user->id] ?? null"/>
        </div>
    @endif
    @if (\App\Users\Impersonation::allowed($me, $user) && $user->isApproved())
        <form method="post" action="{{ $base }}/{{ $user->id }}/impersonate" class="mt-3">
            @csrf
            <x-ui.button type="submit" variant="secondary" block><x-ui.icon name="login-as" class="size-5"/> Войти как {{ $user->shortName() }}</x-ui.button>
        </form>
    @endif
    @unless ($user->is($me))
        @if (! $park && \App\Users\Access\Lock::enabled() && $user->underLock() && $user->telegram_chat_id)
            {{-- Под замком вход только через Telegram: потерял его — отвязать, дальше вход паролем и привязка нового. --}}
            <form method="post" action="{{ $base }}/{{ $user->id }}/telegram/unlink" class="mt-3"
                data-turbo-confirm="Отвязать Telegram {{ $user->shortName() }}?" data-turbo-confirm-label="Отвязать"
                data-turbo-confirm-text="Выйдет с устройства, войдёт паролем и привяжет новый Telegram">
                @csrf
                <x-ui.button type="submit" variant="secondary" block><x-telegram.logo plain class="size-5"/> Отвязать Telegram</x-ui.button>
            </form>
        @elseif ($user->isBuyer() && ! $user->hasBuyerAccess())
            {{-- Покупатель без доступа (11.11.2026): дать — чем войдёт (если нечем), пароль шторкой входа. --}}
            <form data-ready method="post" action="{{ $base }}/{{ $user->id }}/access" class="mt-3 flex flex-col gap-3">
                @csrf<input type="hidden" name="grant" value="1"><input type="hidden" name="_user" value="{{ $user->id }}">
                @unless ($user->hasSignInContact())
                    <div class="fields"><x-ui.field name="contact" label="Телефон или почта" autocomplete="off" autocapitalize="off" required/></div>
                @endunless
                <x-ui.button type="submit" variant="secondary" block><x-ui.icon name="show" class="size-5"/> Дать доступ к предложениям</x-ui.button>
            </form>
        @else
        <form method="post" action="{{ $base }}/{{ $user->id }}/password" class="mt-3"
            data-turbo-confirm="Выдать ссылку для нового пароля?" data-turbo-confirm-label="Выдать"
            data-turbo-confirm-text="{{ $user->name }} откроет её и придумает пароль сам. Прежние ссылки погаснут, текущий пароль пока действует.">
            @csrf
            <x-ui.button type="submit" variant="secondary" block><x-ui.icon name="link" class="size-5"/> Ссылка для нового пароля</x-ui.button>
        </form>
        @endif
        {{-- Ссылка могла уйти не тому: допущенному — закрыть доступ (выйдет отовсюду, вернуть можно из «Отклонённых»);
             отклонённому без истории — удалить насовсем. --}}
        @if ($park)
            <form method="post" action="{{ $base }}/{{ $user->id }}/revoke" class="mt-3" data-turbo-confirm="Закрыть {{ $user->shortName() }} доступ к парковке?"
                data-turbo-confirm-label="Закрыть" data-turbo-confirm-text="{{ $user->roles->count() > 1 ? 'Роль на парковке снимется, остальное останется' : 'Выйдет со всех устройств и не сможет войти' }}">
                @csrf
                <x-ui.button type="submit" variant="danger" block>Закрыть доступ к парковке</x-ui.button>
            </form>
        @elseif ($user->isBuyer() && $user->isApproved())
            @if ($user->hasBuyerAccess())
                <form method="post" action="{{ $base }}/{{ $user->id }}/access" class="mt-3"
                    data-turbo-confirm="Закрыть доступ {{ $user->shortName() }}?" data-turbo-confirm-label="Закрыть"
                    data-turbo-confirm-text="Не сможет войти и не увидит предложения. Покупателем {{ $user->manager?->shortName() ?? 'менеджера' }} останется, данные для сделок тоже сохранятся">
                    @csrf<input type="hidden" name="reject" value="1">
                    <x-ui.button type="submit" variant="danger" block>Закрыть доступ</x-ui.button>
                </form>
            @endif
        @elseif ($user->isApproved())
            <form method="post" action="{{ $base }}/{{ $user->id }}/access" class="mt-3"
                data-turbo-confirm="Закрыть доступ {{ $user->shortName() }}?" data-turbo-confirm-label="Закрыть"
                data-turbo-confirm-text="{{ $user->isManager() ? 'Выйдет со всех устройств, его ссылки и покупатели закроются. Сделки останутся в истории' : 'Выйдет со всех устройств и не сможет войти' }}">
                @csrf<input type="hidden" name="reject" value="1">
                <x-ui.button type="submit" variant="danger" block>Закрыть доступ</x-ui.button>
            </form>
        @elseif ($user->isRejected() && ! UserController::traces($user))
            <form method="post" action="{{ $base }}/{{ $user->id }}" class="mt-3"
                data-turbo-confirm="Удалить {{ $user->shortName() }} насовсем?" data-turbo-confirm-label="Удалить" data-turbo-confirm-text="Данных о нём не останется">
                @csrf @method('delete')
                <x-ui.button type="submit" variant="danger" block>Удалить</x-ui.button>
            </form>
        @endif
    @endunless
</x-ui.sheet>
