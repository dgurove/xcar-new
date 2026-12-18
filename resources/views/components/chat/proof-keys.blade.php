{{-- Под просьбой «Нужен новый документ об оплате» (18.12.2026, `AskPaymentProof`, `Needs::PROOF`): менеджеру — «Приложить» в его сделку,
     к «Приложить ещё» в «Счёте поставщика» (`#money`; в XCAR Chat — шторкой сделки); сотруднику — серым, что ждём менеджера. Приложили —
     просьба закрыта, кнопки нет. --}}
@props(['message', 'chat', 'user'])
@php
    $deal = $chat->offer ? \App\Offers\Deal::forManager($chat->offer, $chat->user) : null;
    $manager = $deal && $user?->id === $deal->buyer_id;
@endphp
@if ($deal && ! $message->need_done_at)
    <div class="msg-step">
        @if ($manager)
            <a href="{{ \App\Chats\Chat::carHref($deal->offer, $user, $deal->href().'#money') }}" class="btn btn-quiet btn-block msg-step-out" {!! \App\Chats\Chat::sheetAttrs($deal->offer) !!}>Приложить</a>
        @else
            <div class="msg-step-off"><span>Ждём ответа менеджера</span></div>
        @endif
    </div>
@endif
