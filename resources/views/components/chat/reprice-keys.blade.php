{{-- Под сообщением площадки «Привет, новая цена» (`ApplyReprice::tellInChat`, `chat_messages.ask = reprice`, 04.12.2026, владелец
     выбрал «текст + кнопка „Ответить“»): менеджеру, пока ход его (вопрос или наше контрпредложение), — «Ответить» на сделку к
     карточке новой цены (`x-offer.reprice-ask`, якорь `#reprice`); сотруднику — «Ждём ответа менеджера». Ответили — под вопросом
     ничего: ответ своим сообщением с цитатой (`AnswerReprice::said`, 12.12.2026, владелец: «не галочками, а сообщениями»). Вопрос —
     тот, что завёл это сообщение: последний по сделке этого чата не позже сообщения. --}}
@props(['message', 'chat', 'user' => null, 'readonly' => false])
@php
    use App\Offers\RepriceAsk;
    $ask = $chat->offer_id && $chat->user_id && ! $chat->manager_id
        ? RepriceAsk::where('offer_id', $chat->offer_id)->where('user_id', $chat->user_id)->whereNotNull('deal_id')
            ->where('created_at', '<=', $message->created_at)->with('deal')->latest('id')->first() : null;
    $deal = $ask?->deal;
    $manager = $user && $ask && $ask->user_id === $user->id && ! $readonly;
    $done = in_array($ask?->state, [RepriceAsk::AGREED, RepriceAsk::DECLINED, RepriceAsk::OFFERED], true);
    $waits = ! $done && $ask?->hisTurn() && $ask->alive();
@endphp
@if ($waits)
    <div class="msg-step">
        @if ($manager)
            <a href="{{ \App\Chats\Chat::carHref($deal->offer, $user, $deal->href().'#reprice') }}" class="btn btn-accent btn-block msg-step-out" {!! \App\Chats\Chat::sheetAttrs($deal->offer) !!}>Ответить</a>
        @else
            <div class="msg-step-off"><span>Ждём ответа менеджера</span></div>
        @endif
    </div>
@endif
