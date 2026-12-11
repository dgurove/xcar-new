{{-- Кнопки шага под сообщением площадки в чате сделки (10.11.2026, владелец: «сообщение с кнопками, как в Telegram»;
     `Chats\StepAsk`). Менеджеру, пока просьба открыта, — те же ответы, что на шаге (`x-deal.ask-action`); дело уже другое
     (сначала цена, шаг сменился) — «Открыть сделку». Сотруднику — те же кнопки видом клавиатуры Telegram (03.12.2026, владелец:
     серые пилюли «некрасиво и непонятно»), с 05.12.2026 — нажимаются за менеджера через «Вы уверены?», если ответ без вложения; иначе и в чужом чате — «Ждём ответа менеджера». Ответили кнопкой — ответ отдельным сообщением с цитатой
     вопроса (`StepAsk::answer`), под вопросом ничего; ответы до 03.12.2026 и закрытые системой — строкой с галкой. Просьба удалена
     (вывоз взяла логистика) — ничего. --}}
@props(['message', 'chat', 'user' => null, 'readonly' => false])
@php
    use App\Chats\StepAsk;
    use App\Offers\Handover;
    use App\Offers\ManagerAsk;
    $r = $message->requirement;
    // Напомнили («Напомнить через…», `RemindAsks`, 19.11.2026) — тот же вопрос новым сообщением ниже: кнопки только у последнего.
    $later = $r && $r->isOpen() && \App\Chats\Message::where('requirement_id', $r->id)->whereNull('deleted_at')->where('chat_id', $message->chat_id)->where('id', '>', $message->id)->exists();
    $deal = $r?->deal;
    $manager = $user && $r && $r->user_id === $user->id && ! $readonly;
    $ask = $r && $deal && $r->isOpen() && $manager ? ManagerAsk::for($deal) : null;
    $here = $ask && $ask->requirement?->id === $r->id;
    $exits = $r && $deal && $r->isOpen() && ! $manager && $r->stage ? $deal->managerExits($r->stage) : collect();
    // Сотрудник жмёт за менеджера (05.12.2026, владелец: серые кнопки без нажатия — «кнопка без кнопки», «нажимать за менеджера только
    // с подтверждением»): та же дверь, что «За менеджера» в «⋯» шага CRM (`RouteController::exit`, `for=manager`); в XCAR Chat — свой путь.
    $surface = \App\Support\Surface::current();
    // Только ответ без вложения (`Asks::Nothing`: «Связался с владельцем», «Беру в работу»): документ или данные кнопкой за менеджера
    // не приложить — «Оплатил, документ приложен» прошёл бы без документа; для них «Приложить за менеджера» под файлами и в CRM.
    $press = $exits->isNotEmpty() && ! $readonly && $r->asks === \App\Workflow\Asks::Nothing && $user?->canEditDeals()
        && in_array($surface, [\App\Support\Surface::Crm, \App\Support\Surface::Chat], true);
    $exitUrl = fn ($e) => ($surface === \App\Support\Surface::Chat ? '/chats' : '').'/offers/'.$deal->offer->number.'/exit/'.$e->id;
    $replied = $r && ! $r->isOpen() && StepAsk::answerOf($message);
@endphp
@if ($r && $deal && ! $later && ! $replied)
    <div class="msg-step">
        @if ($r->isOpen())
            @if ($here)
                <x-deal.ask-action :ask="$ask" variant="keys" :back="\App\Chats\Chat::path($chat->id)"/>
            @elseif ($manager)
                <a href="{{ \App\Chats\Chat::carHref($deal->offer, $user, $deal->href().'#step') }}" class="btn btn-quiet btn-block msg-step-out" {!! \App\Chats\Chat::sheetAttrs($deal->offer) !!}>Открыть сделку</a>
            @elseif ($press)
                {{-- Два коротких ответа — в один ряд, как в Telegram («Беру в работу | Отказываюсь»). --}}
                <div @class(['msg-step-keys', 'is-pair' => $exits->count() === 2 && $exits->every(fn ($e) => mb_strlen($e->label) <= 16)]) aria-label="Ответить за менеджера">
                    @foreach ($exits as $e)
                        @php
                            $retreat = $e->isRetreat();
                            // «Беру в работу» за менеджера модератор не жмёт, а просит согласовать (`TakeApprovals`, 07.12.2026) — так и пишем
                            // (10.12.2026: окно обещало «Шаг сделки пойдёт дальше», а сделка вставала ждать админа).
                            $approve = ! $retreat && $e->takes() && ! $user->takesForManager($deal->buyer);
                        @endphp
                        <form method="post" action="{{ $exitUrl($e) }}" data-turbo-confirm="Вы уверены?"
                            data-turbo-confirm-text="{{ $approve ? 'За менеджера: «'.$e->label.'». Сначала согласует '.(($w = \App\Offers\TakeApprovals::whom()) === 'админа' ? 'админ' : $w).', до ответа сделка подождёт' : 'Ответить за менеджера: «'.$e->label.'». '.($retreat ? 'Сделка отменится, ТС вернётся в продажу' : 'Шаг сделки пойдёт дальше') }}"
                            data-turbo-confirm-label="{{ $retreat ? 'Да, отказаться за менеджера' : ($approve ? 'Да, попросить согласовать' : 'Да, ответить за менеджера') }}" data-turbo-confirm-cancel="Отмена">
                            @csrf<input type="hidden" name="for" value="manager">
                            <button class="msg-step-key" @if ($retreat) data-turbo-confirm-danger @endif>{{ $e->label }}</button>
                        </form>
                    @endforeach
                </div>
            @elseif ($exits->isNotEmpty())
                {{-- Шаг оплаты ссылкой — сотруднику «Копировать ссылку» (11.12.2026): переслать покупателю могут и сами. --}}
                @if (! $readonly && ($payLink = \App\Billing\PayOffer::stepLink($deal, $r->stage)))
                    <x-chat.pay-keys :link="$payLink" staff/>
                @endif
                <div class="msg-step-off"><span>Ждём ответа менеджера</span></div>
            @endif
        @else
            <p class="msg-step-done"><x-ui.icon name="check" class="size-4 shrink-0"/><span class="min-w-0">{{ StepAsk::answered($r, ! $manager) }}</span>@if ($r->done_at)<span class="nums text-ink-dim">{{ \App\Support\Ago::html($r->done_at, words: false) }}</span>@endif</p>
        @endif
    </div>
@endif
