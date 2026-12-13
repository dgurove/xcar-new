{{-- Заморозка на странице менеджера в CRM (01.12.2026, владелец; макет CRM 3). `as="act"` — круглая «Заморозить» в ряду действий и
     шторка с галками (`admin/users/freeze-list`, грузится по открытию): все его долги (`ManagerDebts::of`), самые долгие первыми,
     уже замороженные отмечены и не снимаются, справа — кто поставил. `as="block"` — «Заморозка»: по каким сделкам (логотип вендора и номер убытка — `x-vendor.ref`), что ждём, кто и когда поставил, «Снять» — только своё. Только админу. --}}
@props(['user', 'as' => 'block'])
@php
    $me = auth()->user();
    $show = $me?->isAdmin() && \App\Support\Surface::current() === \App\Support\Surface::Crm && $user->hasDeals() && ! $user->isAdmin() && ! $user->isStaff();
    $open = $show && $as !== 'act' ? \App\Offers\Debts\DebtFreeze::open()->where('manager_id', $user->id)->with(['offer.vendor', 'author'])->orderBy('waiting_since')->get() : collect();
@endphp
@if ($show && $as === 'act')
    <div class="contents" data-controller="sheet">
        <button type="button" class="act" data-action="sheet#open"><span class="btn btn-ice btn-round"><x-ice.flake/></span>Заморозить</button>
        <x-ui.sheet :id="'user-freeze-'.$user->id" title="Заморозить доступ">
            {{-- Долги считаются, когда шторку открыли (`FreezeController::list`): у самого занятого их больше сотни сделок. --}}
            <turbo-frame id="user-freeze-list-{{ $user->id }}" src="/settings/users/{{ $user->id }}/freeze" loading="lazy" class="block text-left"><x-ui.skeleton :rows="4"/></turbo-frame>
        </x-ui.sheet>
    </div>
@elseif ($show && $open->isNotEmpty())
    <section {{ $attributes->class('mb-8') }}>
        <h2 class="list-head">Заморозка <span class="nums text-ink-muted">{{ $open->count() }}</span></h2>
        <div class="list">
            @foreach ($open as $f)
                <div class="row items-center gap-3">
                    <span class="ice-line-dot"><x-ice.flake class="size-[18px]"/></span>
                    <span class="min-w-0 flex-1">
                        <a href="/offers/{{ $f->offer?->number }}" class="block truncate">{{ $f->offer?->titleWithYear() }}</a>
                        <x-vendor.ref class="row-sub" :vendor="$f->offer?->vendor" :ref="$f->offer?->claim_ref"/>
                        <span class="row-sub"><span>{{ \App\Users\Wording::mine($f->task) }}</span>@if ($f->waiting_since)<span class="nums text-danger" title="ждём с {{ \App\Support\Ago::day($f->waiting_since) }}">{{ \App\Support\Ago::since($f->waiting_since, hours: true) }}</span>@endif</span>
                        <span class="row-sub">{{ $f->author?->name }}, {{ \App\Support\Ago::at($f->frozen_at, time: true) }}</span>
                    </span>
                    @if ($f->liftableBy($me))
                        <form method="post" action="/work/freezes/{{ $f->id }}/lift" class="contents" data-turbo-confirm="Снять заморозку?" data-turbo-confirm-label="Да, снять">
                            @csrf<button type="submit" class="btn btn-s btn-ice-quiet shrink-0">Снять</button>
                        </form>
                    @endif
                </div>
            @endforeach
        </div>
    </section>
@endif
