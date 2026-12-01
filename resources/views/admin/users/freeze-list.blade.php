{{-- Шторка «Заморозить доступ» страницы менеджера (`x-admin.user-freeze as="act"`), по открытию: его долги галками, самые долгие
     первыми; уже замороженные отмечены снежинкой и кем поставлены. --}}
@php
    $debts = \App\Offers\Debts\ManagerDebts::of($user);
    $taken = \App\Offers\Debts\DebtFreeze::open()->where('manager_id', $user->id)->with('author')->get()->mapWithKeys(fn ($f) => [$f->deal_id.':'.$f->key => $f]);
    $free = $debts->reject(fn ($d) => $taken->has($d->deal->id.':'.$d->key))->count();
@endphp
<turbo-frame id="user-freeze-list-{{ $user->id }}" class="block text-left">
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
</turbo-frame>
