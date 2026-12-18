{{-- Строка выдачи (`Search\Hit`): слева снимок машины или силуэт её типа, у людей — кружок с инициалами, у денег, писем, вендоров и
     вывоза — серый символ без подложки; два этажа — название (совпадение начертанием 600, `Term::mark`) и номер убытка с логотипом
     вендора (CRM и парковка) с фразой «где». У незаведённого номера из таблицы Кати — «Завести» справа. `data-remember` — открытая
     строка встаёт в «Недавно открытые» (`data-icon` — её значок там). --}}
@php
    $icons = ['money' => 'cash', 'mail' => 'mail', 'vendors' => 'company', 'transports' => 'logistics'];
    $sign = $key === 'people' ? 'avatar' : ($hit->photo || $hit->car ? $hit->icon : ($icons[$key] ?? $hit->icon));
@endphp
<div class="search-hit">
    <a href="{{ $hit->href }}" class="search-link" data-hit data-remember data-icon="{{ $sign }}" data-turbo-frame="_top" @if ($hit->external) data-turbo="false" @endif>
        @if ($hit->photo || $hit->car)
            <span class="search-pic" data-cat="{{ $hit->icon }}"><x-offer.photo :media="$hit->photo" :cat="$hit->icon" sizes="44px"/></span>
        @elseif ($key === 'people')
            <span class="search-pic is-round"><x-ui.avatar :name="$hit->title" :size="44"/></span>
        @elseif ($sign)
            <span class="search-pic is-icon"><x-ui.icon :name="$sign" class="size-6"/></span>
        @endif
        <span class="search-text">
            <span class="search-title">{{ $t->mark($hit->title) }}</span>
            @if (($hit->ref && $hit->ref !== $hit->title) || $hit->line)
                <span class="search-line">
                    @if ($hit->ref && $hit->ref !== $hit->title)<span class="search-ref"><x-vendor.ref :vendor-id="$hit->vendorId" :ref="$t->mark($hit->ref)"/></span>@endif
                    @foreach ($hit->line as $part)<span>{{ $part }}</span>@endforeach
                </span>
            @endif
        </span>
    </a>
    @if ($hit->action)
        <form method="post" action="{{ $hit->action['url'] }}" data-turbo-frame="_top" class="search-do">@csrf<button class="pill pill-accent">{{ $hit->action['label'] }}</button></form>
    @endif
</div>
