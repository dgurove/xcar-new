{{-- Под сообщением площадки «Когда покупатель сможет подписать?» (`AskSigningTime`, `chat_messages.ask = signing`, 11.11.2026,
     владелец: «как „Берём?“ — кнопками в сообщении»): менеджеру, пока поставщик готовит договор и время не названо, — кнопка
     «Выбрать время» на шаг сделки (сетка «день × час», `x-deal.signing-slots`; владелец: «в сообщении просто кнопка»). Названо — ответом
     менеджера в чате («Могу подписать: …», «За менеджера: …», `SaveSigningWish`; строки с галкой нет с 12.12.2026, владелец: «не
     галочками, а сообщениями»), под вопросом менеджеру только «Изменить день», пока поставщик готовит договор (11.12.2026); сотруднику,
     пока ждём, — «Ждём ответа менеджера». --}}
@props(['message' => null, 'chat', 'user' => null, 'readonly' => false])
@php
    use App\Offers\Signing;
    // Спросили снова (город сменили обратно на Москву, `AskSigningTime`) — кнопки только под последним вопросом, как у шага.
    $later = $message && \App\Chats\Message::where('chat_id', $chat->id)->where('ask', 'signing')->whereNull('deleted_at')->where('id', '>', $message->id)->exists();
    $deal = ! $later && $chat->offer_id && $chat->user_id && ! $chat->manager_id
        ? \App\Offers\Deal::where('offer_id', $chat->offer_id)->where('buyer_id', $chat->user_id)->active()->latest('id')->first() : null;
    $manager = $user && $deal && $deal->buyer_id === $user->id && ! $readonly;
    $said = $deal && ($deal->signing_at || Signing::wishLine($deal));
    // Поставщик ещё готовит договор: день предварительный, его можно поменять (11.12.2026, менеджер: «выбрал понедельник, узнал, что не
    // окончательно, а переставить не может»).
    $preparing = $deal && ! $deal->signing_at && $deal->signsByAppointment() && Signing::asksTime($deal->offer?->position()?->stage?->loadMissing('exits.to.exits'));
    $asks = $preparing && ! $said;
    $href = $deal && $manager ? \App\Chats\Chat::carHref($deal->offer, $user, $deal->href().'#step') : null;
@endphp
@if ($deal && (($said && $preparing && $manager) || (! $said && $asks)))
    <div class="msg-step">
        @if ($said)
            <a href="{{ $href }}" class="btn btn-quiet btn-block msg-step-out" {!! \App\Chats\Chat::sheetAttrs($deal->offer) !!}>Изменить день</a>
        @elseif ($manager)
            <a href="{{ $href }}" class="btn btn-accent btn-block msg-step-out" {!! \App\Chats\Chat::sheetAttrs($deal->offer) !!}>Выбрать день</a>
        @else
            <div class="msg-step-off"><span>Ждём ответа менеджера</span></div>
        @endif
    </div>
@endif
