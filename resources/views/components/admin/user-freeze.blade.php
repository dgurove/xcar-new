{{-- Заморозка на странице менеджера в CRM (01.12.2026, владелец; макет CRM 3). `as="act"` — круглая «Заморозить» в ряду действий и
     шторка с галками: все его долги (`ManagerDebts::of`), самые долгие первыми, уже замороженные отмечены и не снимаются, справа —
     кто поставил. `as="block"` — «Заморозка»: по каким сделкам, что ждём, кто и когда поставил, «Снять» — только своё. Только админу. --}}
@props(['user', 'as' => 'block'])
@php
    $me = auth()->user();
    $show = $me?->isAdmin() && \App\Support\Surface::current() === \App\Support\Surface::Crm && $user->hasDeals() && ! $user->isAdmin() && ! $user->isStaff();
    $open = $show ? \App\Offers\Debts\DebtFreeze::open()->where('manager_id', $user->id)->with(['offer', 'author'])->orderBy('waiting_since')->get() : collect();
@endphp
@if ($show && $as === 'act')
    @php
        $debts = \App\Offers\Debts\ManagerDebts::of($user);
        $taken = $open->mapWithKeys(fn ($f) => [$f->deal_id.':'.$f->key => $f]);
        $free = $debts->reject(fn ($d) => $taken->has($d->deal->id.':'.$d->key))->count();
    @endphp
    <div class="contents" data-controller="sheet">
        <button type="button" class="act" data-action="sheet#open"><span class="btn btn-ice btn-round"><x-ice.flake/></span>Заморозить</button>
        <x-ui.sheet :id="'user-freeze-'.$user->id" title="Заморозить доступ">
            @if ($debts->isEmpty())
                <p class="text-left text-sm text-ink-muted">Сейчас ни в одной сделке не ход менеджера</p>
            @else
                <form method="post" action="/settings/users/{{ $user->id }}/freeze" class="flex flex-col gap-4 text-left" data-turbo-frame="_top">
                    @csrf
                    <p class="text-sm text-ink-muted">Сделки, где ход менеджера, сначала самые долгие</p>
                    <div class="list">
                        @foreach ($debts as $d)
                            @php $was = $taken[$d->deal->id.':'.$d->key] ?? null; @endphp
                            <label @class(['row', 'row-check' => ! $was])>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate">{{ $d->deal->offer?->titleWithYear() }}</span>
                                    <span class="row-sub">{{ \App\Users\Wording::mine($d->task) }}</span>
                                </span>
                                <span class="shrink-0 text-right text-sm">
                                    @if ($d->since)<span class="nums block text-danger">{{ \App\Support\Ago::since($d->since, hours: true) }}</span>@endif
                                    @if ($was)<span class="block text-ink-muted">{{ $was->author?->shortName() }}</span>@endif
                                </span>
                                @if ($was)
                                    <span class="ice-line-dot !size-6"><x-ice.flake class="size-3.5"/></span>
                                @else
                                    <span class="check"><input type="checkbox" name="picks[]" value="{{ $d->deal->id }}:{{ $d->key }}"></span>
                                @endif
                            </label>
                        @endforeach
                    </div>
                    @if ($free)
                        <div class="sheet-foot"><button type="submit" class="btn btn-ice btn-block gap-2"><x-ice.flake class="size-5"/>Заморозить</button></div>
                    @endif
                </form>
            @endif
        </x-ui.sheet>
    </div>
@elseif ($show && $open->isNotEmpty())
    <section {{ $attributes->class('mb-8') }}>
        <h2 class="list-head">Заморозка <span class="nums text-ink-dim">{{ $open->count() }}</span></h2>
        <div class="list">
            @foreach ($open as $f)
                <div class="row items-center gap-3">
                    <span class="ice-line-dot"><x-ice.flake class="size-[18px]"/></span>
                    <span class="min-w-0 flex-1">
                        <a href="/offers/{{ $f->offer?->number }}" class="block truncate">{{ $f->offer?->titleWithYear() }}</a>
                        <span class="row-sub">{{ \App\Users\Wording::mine($f->task) }}@if ($f->waiting_since), ждём с {{ \App\Support\Ago::day($f->waiting_since) }}@endif</span>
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
