{{-- Заморозка доступа менеджера в текущем шаге «Хода сделки» CRM (01.12.2026, владелец: «голубая кнопка „Заморозить доступ“ в
     каждый шаг, который „Ждём менеджера“, только админам»; макет CRM 1 и 2). Строка «Доступ заморожен» — кто и когда поставил,
     «Снять заморозку» — только поставившему. Долги сделки, что ещё не заморожены (`ManagerDebts::ofDeal`: шаг, подбор, оплата ТС,
     оригиналы), — кнопкой «Заморозить доступ» и шторкой: что увидит менеджер и сколько ждём; долгов несколько — галками.
     `menu` (01.12.2026, шаг из четырёх частей): кнопки нет — шторку открывает пункт «···» шага событием `freeze-{id}:open`. --}}
@props(['deal', 'menu' => false])
@php
    $me = auth()->user();
    $manager = $deal->buyer;
    $show = $me?->isAdmin() && $manager && ! $manager->isAdmin() && ! $manager->isStaff() && $deal->isActive();
    $open = $show ? \App\Offers\Debts\Freezes::ofDeal($deal->id) : collect();
    $debts = $show ? \App\Offers\Debts\ManagerDebts::ofDeal($deal->loadMissing(\App\Offers\Debts\ManagerDebts::WITH))
        ->reject(fn ($d) => $open->contains(fn ($f) => $f->key === $d->key))->values() : collect();
    $id = 'freeze-'.$deal->id;
@endphp
@if ($open->isNotEmpty() || $debts->isNotEmpty())
    <div {{ $attributes->class('flex w-full flex-col gap-2') }}>
        @foreach ($open as $f)
            <div class="step-task">
                <span class="step-task-icon ice-line-dot"><x-ice.flake class="size-4"/></span>
                <span class="min-w-0 flex-1"><span class="block">Доступ заморожен</span><span class="step-task-sub">{{ $f->author?->name ?? 'Админ' }}, {{ \App\Support\Ago::at($f->frozen_at, time: true) }}@if ($open->count() > 1 || $f->key !== \App\Offers\Debts\Debt::STEP), {{ mb_strtolower(mb_substr($f->task, 0, 1)).mb_substr($f->task, 1) }}@endif</span></span>
            </div>
            @if ($f->liftableBy($me))
                <form method="post" action="/work/freezes/{{ $f->id }}/lift" class="contents" data-turbo-confirm="Снять заморозку?" data-turbo-confirm-text="{{ $manager->shortName() }} снова сможет подтверждать предложения, если других заморозок нет" data-turbo-confirm-label="Да, снять">
                    @csrf<button type="submit" class="btn btn-s btn-ice-quiet">Снять заморозку</button>
                </form>
            @endif
        @endforeach
        @if ($debts->isNotEmpty())
            <div class="contents" data-controller="sheet" data-action="{{ $id }}:open@window->sheet#open">
                @unless ($menu)<button type="button" class="btn btn-s btn-ice gap-2" data-action="sheet#open"><x-ice.flake class="size-4"/>Заморозить доступ</button>@endunless
                <x-ui.sheet :id="$id" title="Заморозить доступ?">
                    <form method="post" action="/settings/users/{{ $manager->id }}/freeze" class="flex flex-col gap-4 text-left" data-turbo-frame="_top">
                        @csrf
                        <p class="text-sm text-ink-muted">{{ $manager->name }} не сможет подтверждать предложения, пока не сделает это или пока заморозку не снимут</p>
                        <div class="list">
                            @foreach ($debts as $d)
                                @if ($debts->count() > 1)
                                    <label class="row row-check">
                                        <span class="min-w-0 flex-1"><span class="block">{{ \App\Users\Wording::mine($d->task) }}</span>@if ($d->since)<span class="row-sub">ждём {{ \App\Support\Ago::since($d->since, hours: true) }}</span>@endif</span>
                                        <span class="check"><input type="checkbox" name="picks[]" value="{{ $deal->id }}:{{ $d->key }}" checked></span>
                                    </label>
                                @else
                                    <input type="hidden" name="picks[]" value="{{ $deal->id }}:{{ $d->key }}">
                                    <div class="row"><span class="min-w-0 flex-1"><span class="row-sub">Он увидит</span><span class="block">{{ $deal->offer?->titleWithYear() }}</span><span class="block text-sm text-ice-deep">{{ \App\Users\Wording::mine($d->task) }}</span>@if ($d->since)<span class="row-sub">ждём {{ \App\Support\Ago::since($d->since, hours: true) }}</span>@endif</span></div>
                                @endif
                            @endforeach
                        </div>
                        <div class="sheet-foot"><button type="submit" class="btn btn-ice btn-block gap-2"><x-ice.flake class="size-5"/>Заморозить</button></div>
                    </form>
                </x-ui.sheet>
            </div>
        @endif
    </div>
@endif
