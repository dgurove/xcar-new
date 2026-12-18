{{-- Дело письма — куда это письмо (17.11.2026, владелец со скриншота iPhone: «из телефона при просмотре письма никак невозможно попасть в дело
     машины», «ради этого всё и затевалось — из писем заходить в сделку либо заводить её»). Над цепочкой в окне писем, открытом из почты
     (`from=mail`: из самой сделки ссылка вела бы в неё же), и справа в шапке листа письма на ПК (`compact`).
     - Машина CRM или ТС парковки — строка-ссылка: значок типа, название, справа серым где она («Сделка», вкладка, состояние ТС), «›».
     - Цепочка «Из писем» ждёт — её шапка с «Не заявка» и «Завести» (`x-mail.chain-head`); в листе ПК — только «Завести».
     - Ни того ни другого — «ТС не привязано», «Привязать» (форма номера, как в «⋯» письма) и у письма поставщика «Завести»
       (черновик из письма — тот же POST, что «Завести» в «Все делами»). --}}
@props(['thread' => null, 'offer' => null, 'vehicle' => null, 'candidate' => null, 'base' => '/work/mail', 'park' => false, 'compact' => false, 'messages' => null])
@php
    use App\Mail\CandidateState;
    use App\Support\Surface;
    $candidate ??= $thread?->candidate;
    $offer ??= $park ? null : ($thread?->offer ?? ($candidate?->state === CandidateState::Promoted ? $candidate->offer : null));
    $vehicle ??= $park ? ($thread?->vehicle ?? ($candidate?->state === CandidateState::Promoted ? $candidate->vehicle : null)) : null;
    $queue = $park ? '/requests/from-mail' : '/offers/from-mail';
    $car = match (true) {
        (bool) $offer => ['href' => \App\Support\DealSheet::crm($offer), 'sheet' => \App\Support\DealSheet::attrs(), 'cat' => $offer->category(), 'photo' => $offer->mainPhoto(), 'name' => $offer->titleWithYear(), 'place' => $offer->crmPlace(auth()->user())],
        (bool) $vehicle => ['href' => '/cars/'.$vehicle->id, 'cat' => $vehicle->category ?? \App\Cars\Category::guess($vehicle->titleWithYear()) ?? \App\Cars\Category::Passenger,
            'photo' => $vehicle->mainPhoto(), 'name' => $vehicle->titleWithYear(), 'place' => $vehicle->state->label()],
        default => null,
    };
    $fresh = ! $car && $candidate?->state === CandidateState::New ? $candidate : null;
    $loose = ! $car && ! $fresh && ! $candidate && $thread ? $thread : null;
    // Цепочка в архиве (закрыта при переходе парковки или «Не заявка») — её можно вернуть в «Из писем».
    $archived = ! $car && ! $fresh && in_array($candidate?->state, [CandidateState::Closed, CandidateState::Rejected], true) ? $candidate : null;
    // «Завести» — письму поставщика: у внутренней переписки и рассылок заводить нечего.
    $letters = $messages ?? ($loose?->relationLoaded('messages') ? $loose->messages : $loose?->messages()->get());
    $enroll = $loose && collect($letters)->contains(fn ($m) => $m->isFromVendor());
@endphp
@if ($car)
    {{-- Машина — капсулой, как в чате (16.12.2026, владелец по макету `notes/mockups/mail-reader-2026-12-16.html`: одна капсула везде,
         где читают письмо): фото, название с годом, где она сейчас, «›»; в шапке письма ПК (`compact`) — без второй строки. --}}
    <x-car.pill :class="$compact ? 'case-car case-car--compact' : 'case-car'" :href="$car['href']" data-turbo-frame="_top" :attrs="$car['sheet'] ?? ''"
        :media="$car['photo'] ?? null" :cat="$car['cat']" :name="$car['name']" :sub="$car['place']" :compact="$compact"/>
@elseif ($fresh)
    @if ($compact)
        @if ($park)
            <a href="/requests/new?candidate={{ $fresh->id }}" class="btn btn-s btn-accent case-head-do gap-1.5" data-turbo-frame="_top"><x-ui.spark class="size-4"/>Завести</a>
        @else
            <form method="post" action="{{ $queue }}/{{ $fresh->id }}/create" class="contents" data-turbo-frame="_top">@csrf<button class="btn btn-s btn-accent case-head-do gap-1.5"><x-ui.spark class="size-4"/>Завести</button></form>
        @endif
    @else
        <div class="case-head-chain"><x-mail.chain-head :candidate="$fresh" :queue="$queue" :park="$park" window/></div>
    @endif
@elseif ($archived)
    <div @class(['case-head' => ! $compact, 'case-head-acts' => $compact])>
        @unless ($compact)
            <x-ui.row-icon><x-ui.cat-icon :category="\App\Cars\Category::guess($archived->title()) ?? \App\Cars\Category::Passenger"/></x-ui.row-icon>
            <span class="case-head-name">{{ $archived->title() }}</span>
            <span class="case-head-place">в архиве</span>
        @endunless
        <form method="post" action="{{ $queue }}/{{ $archived->id }}/restore" class="contents" data-turbo-frame="_top">@csrf<button class="btn btn-s btn-quiet case-head-do">Вернуть из архива</button></form>
    </div>
@elseif ($loose)
    {{-- Не привязано — та же капсула: значок машины, «ТС не привязано», «Привязать» и у письма поставщика «Завести»; форма — под ней. --}}
    @if ($compact)
    <div class="case-head-acts" data-controller="unhide"><x-mail.link-acts :loose="$loose" :enroll="$enroll" :base="$base" :park="$park"/></div>
    @else
    <x-car.pill class="case-car case-car--loose" data-controller="unhide" name="ТС не привязано" muted><x-mail.link-acts :loose="$loose" :enroll="$enroll" :base="$base" :park="$park"/></x-car.pill>
    @endif
@endif
