{{-- Кнопки шага под сообщением площадки в чате сделки (10.11.2026, владелец: «сообщение с кнопками, как в Telegram»;
     `Chats\StepAsk`). Менеджеру, пока просьба открыта, — те же ответы, что на шаге (`x-deal.ask-action`); дело уже другое
     (сначала цена, шаг сменился) — «Открыть сделку». Сотруднику — те же кнопки без нажатия, видом клавиатуры
     Telegram (03.12.2026, владелец: серые пилюли «некрасиво и непонятно»). Ответили кнопкой — ответ отдельным сообщением с цитатой
     вопроса (`StepAsk::answer`), под вопросом ничего; ответы до 03.12.2026 и закрытые системой — строкой с галкой. Просьба удалена
     (вывоз взяла логистика) — ничего. --}}
@props(['message', 'chat', 'user' => null, 'readonly' => false])
@php
    use App\Chats\StepAsk;
    use App\Offers\Handover;
    use App\Offers\ManagerAsk;
    $r = $message->requirement;
    // Напомнили («Напомнить через…», `RemindAsks`, 19.11.2026) — тот же вопрос новым сообщением ниже: кнопки только у последнего.
    $later = $r && $r->isOpen() && \App\Chats\Message::where('requirement_id', $r->id)->where('chat_id', $message->chat_id)->where('id', '>', $message->id)->exists();
    $deal = $r?->deal;
    $manager = $user && $r && $r->user_id === $user->id && ! $readonly;
    $ask = $r && $deal && $r->isOpen() && $manager ? ManagerAsk::for($deal) : null;
    $here = $ask && $ask->requirement?->id === $r->id;
    $labels = $r && $deal && $r->isOpen() && ! $manager && $r->stage ? $deal->managerExits($r->stage)->map(fn ($e) => $e->label) : collect();
    $replied = $r && ! $r->isOpen() && StepAsk::answerOf($message);
@endphp
@if ($r && $deal && ! $later && ! $replied)
    <div class="msg-step">
        @if ($r->isOpen())
            @if ($here)
                <x-deal.ask-action :ask="$ask" variant="keys" :back="\App\Chats\Chat::path($chat->id)"/>
            @elseif ($manager)
                <a href="{{ \App\Chats\Chat::carHref($deal->offer, $user, $deal->href().'#step') }}" class="btn btn-quiet btn-block" {!! \App\Chats\Chat::sheetAttrs($deal->offer) !!}>Открыть сделку</a>
            @elseif ($labels->isNotEmpty())
                <div class="msg-step-off" aria-label="Кнопки менеджера, ждём ответа">@foreach ($labels as $label)<span aria-disabled="true">{{ $label }}</span>@endforeach</div>
            @endif
        @else
            <p class="msg-step-done"><x-ui.icon name="check" class="size-4 shrink-0"/><span class="min-w-0">{{ StepAsk::answered($r, ! $manager) }}</span>@if ($r->done_at)<span class="nums text-ink-dim">{{ \App\Support\Ago::html($r->done_at, words: false) }}</span>@endif</p>
        @endif
    </div>
@endif
