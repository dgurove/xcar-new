{{-- Письмо поставщика в «Ходе сделки» (22.12.2026, владелец выбрал «своим шагом»; плашку 03.12 сняли, и в окне из «Задач» письмо негде
     было закрыть): кто и когда, его слова (нажатие — окно писем), файлы, что с ним сделать (`Workflow\Now::action`) — главное лаймовым,
     остальное серыми. `inside` — ответ на письмо самого шага: главные там исходы шага, здесь всё серым. --}}
@props(['now', 'offer', 'deal' => null, 'inside' => false])
@php
    use App\Offers\InsurerReplies;
    $m = $now->letter();
    $n = $offer->number;
    $pickup = $now->aboutPickup();
    $mail = auth()->user()?->canCrmMail();
    $at = '/offers/'.$n.'/letters?at='.$m->id;
    $words = InsurerReplies::words($m) ?: ($m->files()->isNotEmpty() ? 'Письмо без текста, с файлами' : 'Письмо без текста');
    $review = $pickup || ! $deal ? null : \App\Offers\ReplyReview::leadOf($deal);
    $more = $review ? $review['letters']->count() - 1 : 0;
    // Что сделать — темой письма (27.12.2026, `LetterTopic`): просят — «Ответить», есть что дать менеджеру — «Показать», к сведению — «Прочитано».
    $action = $now->action();
    $main = $inside ? null : $action;
    $also = $review['also'] ?? [];
    $files = $now->topic() === \App\Offers\LetterTopic::Files ? \App\Offers\LetterTopic::filesNote($m) : null;
    $canShow = $review && $deal->buyer_id && $deal->isActive();
    $button = $now->task->action ?? [];
    // «Реквизиты» — выбор, чьи (`ChooseRequisites`), или сразу письмо с нашими: та же дверь, что у письма и шага реквизитов.
    $requisites = ! $pickup && $action === 'answer' && ($button['label'] ?? null) === 'Реквизиты' ? ($button['letters'] ?? $deal?->requisitesSendUrl()) : null;
    // Готовый ответ (27.12.2026, `LetterAnswer`): факт или документ — текстом и «Отправить»; нет — чего не хватает. Реквизиты — своей кнопкой.
    $sending = $mail && \App\Offers\LetterAnswer::sending($m);
    $answer = $mail && ! $requisites && ! $sending && $action === 'answer' && auth()->user()?->canEditDeals() ? \App\Offers\LetterAnswer::for($offer, $m, $now->topic()) : null;
    $prepared = $answer && ($answer->text !== null || $answer->ask);
    // Вопрос вернулся от менеджера: его слова — рядом с письмом.
    $asked = ($review['review'] ?? null)?->asked_at ? $review['review'] : null;
    $done = $pickup ? '/offers/'.$n.'/pickup-letter-done' : '/work/deals/'.$deal?->id.'/reviews/done?read=1&message='.$m->id;
    $tone = fn (string $key) => $main === $key ? 'btn-accent step-main' : 'btn-quiet';
@endphp
<div {{ $attributes->class('step-letter') }}>
    <p class="text-sm text-ink-muted">{{ $m->from_name ?: ($offer->vendor?->name ?? $m->from_email) }}, <span class="nums">{!! \App\Support\Ago::html($m->date_at, true, words: false) !!}</span></p>
    @if ($mail)
        <button type="button" class="step-letter-words" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $at }}">{{ $words }}</button>
        <x-mail.letter-files :message="$m" base="/work/mail"/>
    @else
        <p class="step-letter-words">{{ $words }}</p>
    @endif
    @if ($files)<p class="mt-1 text-sm text-ink-muted">В файлах: {{ $files }}</p>@endif
    @if ($also)<p class="mt-1 text-sm">Ещё просят: {{ collect($also)->map(fn ($t) => mb_lcfirst($t->short()))->implode(', ') }}</p>@endif
    @if ($more > 0 && $mail)
        <button type="button" class="mt-1 block text-sm text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $at }}">Ещё {{ $more }} {{ \App\Support\Plural::of($more, ['письмо', 'письма', 'писем']) }}</button>
    @endif
    @if ($asked)<x-route.manager-said :review="$asked"/>@endif
    @if ($sending)<p class="mt-2 text-sm text-ink-muted">Ответ отправляется</p>@endif
    @if ($answer)<x-route.letter-answer :answer="$answer" :offer="$offer" :letter="$m" :accent="! $inside"/>@endif
    {{-- От трёх кнопок главная — своей строкой во всю ширину (`.step-acts--lead`), как у кнопок шага. --}}
    <div @class(['step-acts mt-3', 'step-acts--lead' => $main !== null && ! $prepared && ($canShow || $action === 'declined')])>
        @if ($action === 'declined' && $deal)
            <button type="button" class="btn btn-s btn-danger step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="declined:open">Закрыть сделку: поставщик отказал</button>
        @elseif ($action === 'invoice' && $deal && ! $deal->paysSupplierSelf())
            <form method="post" action="/work/deals/{{ $deal->id }}/reviews/invoice" @class(['step-main' => $main])>@csrf<button class="btn btn-s {{ $main ? 'btn-accent' : 'btn-quiet' }}">Счёт получен</button></form>
        @endif
        @if ($requisites)
            <x-deal.requisites-choice :deal="$deal" :url="$requisites" class="btn-s {{ $tone('answer') }}"/>
        @elseif ($mail)
            <button type="button" class="btn btn-s {{ $prepared || $sending ? 'btn-quiet' : $tone('answer') }}" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $at }}&reply=1">{{ $answer?->text !== null ? 'Другой ответ' : 'Ответить' }}</button>
        @endif
        <form method="post" action="{{ $done }}" @class(['step-main' => $main === 'read'])>@csrf<button class="btn btn-s {{ $main === 'read' ? 'btn-accent' : 'btn-quiet' }}">{{ $action === 'answer' ? 'Ответ не нужен' : 'Прочитано' }}</button></form>
        @if ($canShow)
            <button type="button" class="btn btn-s {{ in_array($main, ['show', 'invoice'], true) && ! ($action === 'invoice' && ! $deal->paysSupplierSelf()) ? 'btn-accent step-main' : 'btn-quiet' }}" data-controller="emit" data-action="emit#send" data-emit-event-param="disclose-{{ $deal->id }}:open">{{ $action === 'invoice' && $deal->paysSupplierSelf() ? 'Показать счёт менеджеру' : 'Показать менеджеру' }}</button>
        @endif
    </div>
    @if ($deal && ! $pickup && auth()->user()?->canEditDeals())<x-deal.letter-topic :deal="$deal" :message="$m" :topic="$now->topic()"/>@endif
</div>
