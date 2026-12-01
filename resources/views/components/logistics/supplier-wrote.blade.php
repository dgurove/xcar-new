{{-- Поставщик написал о вывозе (01.12.2026, владелец по 696962: «ждёт звонка» на почте, а в логистике не видно; `Logistics\PickupMail`)
     — плашкой первым в окне вывоза и в дорожке «Вывоз» CRM, тем же видом, что письмо поставщика в ходе сделки (`x-deal.reply-card`):
     когда, его слова (нажатие — письмо в окне писем), «Ответить» — окно писем с ответом на это письмо, «Прочитано» — дело гаснет.
     Ведущим логистику; писем без почты CRM не открыть — тогда только слова и «Прочитано». `action` — адрес «Прочитано» своего хоста. --}}
@props(['t', 'action'])
@php
    $me = auth()->user();
    $letter = $me?->leadsLogistics() && $t->supplierWrote() ? $t->supplierLetter : null;
    $offer = $letter ? $t->saleOffer() : null;
    $mail = $letter && $offer && $me->canCrmMail();
    $words = $letter ? (\App\Offers\InsurerReplies::words($letter) ?: 'Письмо без текста') : '';
    $at = $offer ? '/offers/'.$offer->number.'/letters?at='.$letter->id : null;
@endphp
@if ($letter)
    <div {{ $attributes->class('reply-card rounded-(--radius-m) bg-surface-2 p-3') }}>
        <div class="flex flex-wrap items-baseline gap-x-2">
            <span class="text-sm text-ink-muted">{{ $offer?->vendor?->name ?? 'Поставщик' }} написал</span>
            <span class="nums text-sm text-ink-dim">{!! \App\Support\Ago::html($letter->date_at ?? $t->supplier_wrote_at, true, words: false) !!}</span>
        </div>
        @if ($mail)
            <button type="button" class="mt-1 block w-full text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $at }}">
                <span class="line-clamp-3 break-words">{{ $words }}</span>
            </button>
        @else
            <p class="mt-1 line-clamp-3 break-words">{{ $words }}</p>
        @endif
        <div class="step-acts mt-3">
            @if ($mail)
                <button type="button" class="btn btn-s btn-accent step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $at }}&reply=1">Ответить</button>
            @endif
            <form method="post" action="{{ $action }}">@csrf<button class="btn btn-s btn-quiet">Прочитано</button></form>
        </div>
    </div>
@endif
