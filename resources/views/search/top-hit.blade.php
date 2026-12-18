{{-- «Лучшее совпадение» (`Search\Results::top`): одна машина под точный номер убытка, VIN или номер предложения — крупным кадром,
     под ним название и строка «где», как у строки выдачи. Открытая — тоже в «Недавно открытые». --}}
<div class="search-rows">
    <a href="{{ $hit->href }}" class="search-top" data-hit data-remember data-icon="{{ $hit->icon }}" data-turbo-frame="_top" @if ($hit->external) data-turbo="false" @endif>
        <span class="search-top-pic" data-cat="{{ $hit->icon }}"><x-offer.photo :media="$hit->photo" :cat="$hit->icon" sizes="(min-width: 768px) 34rem, 100vw" eager/></span>
        <span class="search-title search-top-title">{{ $t->mark($hit->title) }}</span>
        @if (($hit->ref && $hit->ref !== $hit->title) || $hit->line)
            <span class="search-line">
                @if ($hit->ref && $hit->ref !== $hit->title)<span class="search-ref"><x-vendor.ref :vendor-id="$hit->vendorId" :ref="$t->mark($hit->ref)"/></span>@endif
                @foreach ($hit->line as $part)<span>{{ $part }}</span>@endforeach
            </span>
        @endif
    </a>
</div>
