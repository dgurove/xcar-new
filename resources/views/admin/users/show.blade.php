{{-- Карточка человека для сотрудников: контакт как у покупателя в кабинете (кружок, имя, чипы, ряд действий),
     ниже его чаты, у менеджера сделки, у покупателя интерес. Админу — «Изменить» тем же шитом, что в списке,
     ждущему — форма допуска. Из шапки чата открывается с «‹ Чат». --}}
@php use App\Http\Admin\UserController; $me = auth()->user(); $base = UserController::base(); $crm = \App\Support\Surface::current() === \App\Support\Surface::Crm; $link = ($link['user'] ?? null) === $user->id ? $link : null; $park = \App\Support\Surface::current() === \App\Support\Surface::Park; $edits = UserController::manages($me, $user); @endphp
<x-ui.cabinet :title="$user->name" :back="$back" :phone-heading="false">

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[1fr_18rem]">
        <div class="lg:col-start-2 lg:row-start-1" data-controller="sheet">
            <x-ui.contact :name="$user->name" :user="$user" sidebar>
                {{-- Под именем — кто он (роль словом, группы чипами), строкой текста — как связаться (логин, телефон, почта,
                     Telegram), ещё строкой — с кем связан (менеджер, покупатели, сколько видит) и с какого дня. Владелец
                     10.10.2026: «одно к машине относится, другое к фактам — что-то чипами, что-то текстом». --}}
                <x-slot:chips>
                    @if ($park)
                        {{-- На парковке — роль на парковке (31.10.2026). --}}
                        <x-ui.state :tone="$user->isParkAdmin() ? 'soft' : 'plain'">{{ mb_ucfirst((string) \App\Park\Roles::label($user)) }}</x-ui.state>
                    @else
                        <x-ui.state :tone="$user->isAdmin() ? 'soft' : ($user->isStaff() ? 'plain' : 'closed')">{{ $user->rolesLabel() }}</x-ui.state>
                    @endif
                    @if ($user->isPending())<x-ui.state tone="urgent">Ждёт</x-ui.state>@elseif ($user->isRejected())<x-ui.state tone="danger">Отклонён</x-ui.state>@endif
                    {{-- Группы человека (менеджеров или модераторов) — ведутся в «Пользователях». --}}
                    @foreach ($user->userGroups as $g)<span class="tag">{{ $g->name }}</span>@endforeach
                    <div class="detail-line basis-full !mt-0.5 text-sm lg:justify-center">
                        @if ($user->login)<span class="nums">{{ $user->login }}</span>@endif
                        @if ($user->phone)<x-ui.phone :user="$user"/>@endif
                        @if ($user->email)<a href="mailto:{{ $user->email }}" class="text-accent-text">{{ $user->email }}</a>@endif
                        @if ($user->telegram_username)<a href="https://t.me/{{ $user->telegram_username }}" target="_blank" rel="noopener" data-turbo="false" class="text-accent-text">{{ '@'.$user->telegram_username }}</a>@elseif ($user->telegram_chat_id)<span>Telegram</span>@endif
                    </div>
                    <div class="detail-line basis-full !mt-0 text-sm text-ink-muted lg:justify-center">
                        @if ($user->isBuyer() && $user->manager && ! $park)<a href="{{ $base }}/{{ $user->manager_id }}" class="text-ink">менеджер {{ $user->manager->shortName() }}</a>@endif
                        @if ($user->isManager() && ! $park)<a href="{{ $base }}?preset=buyers&manager={{ $user->id }}" class="nums text-ink">{{ $buyersCount }} {{ \App\Support\Plural::of($buyersCount, ['покупатель', 'покупателя', 'покупателей']) }}</a>@endif
                        @if ($seen !== null)<span class="nums">видит {{ $seen }}</span>@elseif ($user->isBuyer())<span>без доступа</span>@endif
                        <span class="nums">с {{ $user->created_at->format('d.m.Y') }}</span>
                    </div>
                </x-slot:chips>
                <x-slot:acts>
                    {{-- Почтой пишут сотруднику; покупателю — нет (11.11.2026, владелец: «„Написать“ — кому ты писать собирался»). --}}
                    @if ($user->email && ! $user->isBuyer())<a href="mailto:{{ $user->email }}" class="act"><span class="btn btn-quiet btn-round"><x-ui.icon name="mail"/></span>Написать</a>@endif
                    @if ($me->isAdmin() && $user->telegram_chat_id && \App\Support\Surface::current() === \App\Support\Surface::Crm)<a href="/settings/telegram/{{ $user->telegram_chat_id }}" class="act"><span class="btn btn-quiet btn-round"><x-ui.icon name="chat"/></span>Переписка</a>@endif
                    @if ($edits)<button type="button" class="act" data-action="sheet#open"><span class="btn btn-quiet btn-round"><x-ui.icon name="edit"/></span>Изменить</button>@endif
                    {{-- Заморозка доступа за долги по сделкам (01.12.2026, `Offers\Debts`): только админу. --}}
                    <x-admin.user-freeze :user="$user" as="act"/>
                    @if (\App\Users\Impersonation::allowed($me, $user) && $user->isApproved())
                        <form method="post" action="{{ $base }}/{{ $user->id }}/impersonate" class="contents">
                            @csrf<button type="submit" class="act"><span class="btn btn-quiet btn-round"><x-ui.icon name="login"/></span>Войти как</button>
                        </form>
                    @endif
                </x-slot:acts>
            </x-ui.contact>
            {{-- Куда доходят уведомления — тому, кто может войти; покупателю без доступа слать нечего. --}}
            @if ($edits && $user->hasBuyerAccess())<x-users.reach :user="$user"/>@endif
            {{-- Регионы (22.10.2026): откуда ему показывать предложения — админ правит за менеджера. --}}
            @if ($me->isAdmin() && ! $park && ($user->isManager() || $user->isSuperBuyer()))
                <div class="list mt-4">
                    <a href="/settings/users/{{ $user->id }}/regions" class="row items-center gap-3">
                        <x-ui.row-icon name="map-pin" size="s"/>
                        <span class="min-w-0 flex-1">Регионы</span>
                        <span class="text-ink-muted">{{ \App\Users\Actions\SetOfferRegions::label($user) }}</span>
                        <x-ui.chevron/>
                    </a>
                </div>
            @endif
            {{-- Паспорт покупателя (16.11.2026, владелец: из «Кто заберёт» и «Кто платит» — карандашом сюда, править данные): та же
                 шторка со сканом, что у менеджера в кабинете (`cabinet/buyers/show`), сохранение — `UserController::passport`. --}}
            {{-- И сотруднику и исполнителю вывоза (06.12.2026, `Users\PersonPassport`): скан распознаётся, поля правятся тут же. --}}
            @php $staffPassport = \App\Users\PersonPassport::allows($me, $user); @endphp
            @if (($me->canManageCrm() && ! $park && $user->isBuyer()) || $staffPassport)
                @php $bp = $staffPassport ? \App\Billing\Party::forUser($user) : $user->party; $bpReady = $bp?->readyAsBuyer(); @endphp
                <div class="list mt-4" data-controller="sheet">
                    <x-ui.sheet-row>
                        <x-ui.row-icon name="file" size="s"/>
                        <span class="min-w-0 flex-1">Паспорт</span>
                        <span @class(['text-ink-muted' => ! $bpReady, 'text-open' => $bpReady])>{{ match (true) { (bool) $bpReady => 'заполнен', (bool) $bp?->readyForContract() => 'нет скана', default => 'не заполнен' } }}</span>
                        <x-ui.chevron/>
                    </x-ui.sheet-row>
                    <x-ui.sheet id="passport" title="Паспорт" :open="request()->boolean('passport') || $errors->has('buyer.*')">
                        <x-billing.passport-scan :party="$bp" form="crm-buyer-passport-form"/>
                        <form method="post" action="{{ $staffPassport ? '/people/'.$user->id.'/passport' : '/settings/users/'.$user->id.'/passport' }}" class="flex flex-col gap-3" id="crm-buyer-passport-form">
                            @csrf @method('put')
                            <x-billing.passport-fields :party="$bp ?? new \App\Billing\Party(['name' => $user->name])" prefix="buyer" :required="! $staffPassport"/>
                            <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                        </form>
                    </x-ui.sheet>
                </div>
            @endif
            {{-- Второй аккаунт того же человека (02.11.2026): управляющий парковки ↔ менеджер xcar — один вход, на каждом хосте свой
                 аккаунт и свой Telegram (`LinkAccounts`, `UseLinkedAccount`). --}}
            @if ($me->isAdmin() && ! $park && \App\Support\Surface::current() === \App\Support\Surface::Crm && $user->isApproved() && ! $user->isBuyer() && ! $user->isSuperBuyer())
                <form method="post" action="/settings/users/{{ $user->id }}/link" class="list mt-4" data-controller="autosubmit">
                    @csrf
                    <label class="row items-center gap-3">
                        <x-ui.row-icon name="user" size="s"/>
                        <span class="min-w-0 flex-1">Второй аккаунт</span>
                        <select name="linked_user_id" class="field-input w-auto max-w-[60%] text-right" data-action="change->autosubmit#submit">
                            <option value="">нет</option>
                            @foreach (\App\Http\Admin\UserController::linkCandidates($user) as $c)
                                <option value="{{ $c->id }}" @selected($user->linked_user_id === $c->id)>{{ $c->name }} — {{ $c->rolesLabel() }}</option>
                            @endforeach
                        </select>
                    </label>
                </form>
            @endif
            @if ($me->isAdmin() && ! $park && !$user->isApproved() && !$user->is($me))
                <div class="mt-4 flex lg:justify-center"><x-admin.user-access :user="$user" :base="$base"/></div>
            @endif
            @if ($edits)<x-admin.user-sheet :user="$user" :managers="$managers" :link="$link" :base="$base" :me="$me" :to-manager-blockers="$toManagerBlockers"/>@endif
        </div>

        <div class="min-w-0 lg:col-start-1 lg:row-start-1">
            <x-admin.user-freeze :user="$user"/>
            {{-- Экраны человека: обзор (пустого нет — сразу активность), у менеджера и супер-покупателя деньги — как у вендора,
                 активность (30.10.2026). --}}
            {{-- Одна пилюля — не выбор: без обзора и денег пилюль нет. --}}
            @if ($overview || $user->hasDeals())
            <div class="mb-5 flex flex-wrap gap-1.5">
                @if ($overview)<x-ui.pill :href="$base.'/'.$user->id" :current="$pill === 'overview'">Обзор</x-ui.pill>@endif
                @if ($user->hasDeals())<x-ui.pill :href="$base.'/'.$user->id.'?pill=money'" :current="$pill === 'money'">Деньги</x-ui.pill>@endif
                <x-ui.pill :href="$base.'/'.$user->id.'?pill=activity'" :current="$pill === 'activity'">Активность</x-ui.pill>
            </div>
            @endif
            @if ($pill === 'money')
                @include('admin.users.money')
            @elseif ($pill === 'activity')
                @include('admin.users.activity', ['a' => $activity])
            @else
            @if ($response)
                {{-- Отклик на предложения (21.10.2026, владелец: «менеджеры не видят, когда приходят новые машины»). --}}
                <section class="mb-8">
                    <h2 class="list-head">Отклик за {{ \App\Users\ManagerResponse::DAYS }} дней</h2>
                    <div class="list">
                        <div class="row"><span class="min-w-0 flex-1">Открылось предложений</span><span class="nums">{{ $response->seen }}</span></div>
                        <div class="row"><span class="min-w-0 flex-1">Открыл</span><span class="nums">{{ $response->opened }}</span>@if ($response->shareLabel())<span class="w-20 text-right {{ $response->low() ? 'text-danger' : 'text-ink-muted' }}">{{ $response->shareLabel() }}</span>@endif</div>
                        <div class="row"><span class="min-w-0 flex-1">Подтвердил</span><span class="nums">{{ $response->bids }}</span></div>
                        @if ($response->medianSeconds !== null)
                            <div class="row"><span class="min-w-0 flex-1">Обычно открывает через</span><span class="text-ink-muted">{{ \App\Support\Ago::duration($response->medianSeconds) }}</span></div>
                        @endif
                        @if ($user->seenLabel())
                            <div class="row"><span class="min-w-0 flex-1">Был</span><span class="text-ink-muted">{{ $user->seenLabel() }}</span></div>
                        @endif
                    </div>
                </section>
            @endif
            @if ($chats->isNotEmpty())
                <section class="mb-8">
                    <h2 class="list-head">Чаты <span class="nums text-ink-dim">{{ $chats->count() }}</span></h2>
                    <div class="chat-rows-list">
                        @foreach ($chats as $c)
                            {{-- Чат покупателя с менеджером на сайте сотруднику не открыть — только в CRM. --}}
                            <x-chat.row :chat="$c" :me="$me" :href="$crm ? '/work/chats/'.$c->id : ($c->manager_id ? \App\Support\Surface::Crm->url('/work/chats/'.$c->id) : \App\Chats\Chat::path($c->id))" staff/>
                        @endforeach
                    </div>
                </section>
            @endif

            @if ($deals->isNotEmpty())
                <section class="mb-8">
                    <h2 class="list-head">Сделки <span class="nums text-ink-dim">{{ $deals->count() }}</span></h2>
                    <div class="list">
                        @foreach ($deals as $deal)
                            @include('admin.deals.row', ['deal' => $deal, 'person' => false])
                        @endforeach
                    </div>
                </section>
            @endif

            @if ($interests->isNotEmpty())
                <section class="mb-8">
                    <h2 class="list-head">Интерес <span class="nums text-ink-dim">{{ $interests->count() }}</span></h2>
                    <div class="list">
                        @foreach ($interests as $interest)
                            @php $offer = $interest->offer; $price = \App\Offers\PriceView::for($offer, $me); @endphp
                            <a href="/offers/{{ $offer->number }}" class="row">
                                <span class="row-photo"><x-offer.photo :media="$offer->mainPhoto()" :cat="$offer->category()->icon()" sizes="72px"/></span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate">{{ $offer->titleWithYear() }}</span>
                                    <span class="row-sub">
                                        @if ($interest->state !== \App\Offers\InterestState::New)<span>{{ mb_strtolower($interest->state->label()) }}</span>@endif
                                        @if ($price->shown())<span class="nums">{{ $price::money($price->to) }}&nbsp;₽</span>@endif
                                    </span>
                                    @if ($interest->comment)<span class="mt-1.5 block text-sm">{{ $interest->comment }}</span>@endif
                                </span>
                                <span class="nums shrink-0 text-sm text-ink-dim">{{ \App\Support\Ago::html($interest->created_at, short: true) }}</span>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif
            @endif
        </div>
    </div>
</x-ui.cabinet>
