{{-- Вопрос поставщика у менеджера (27.12.2026, `ReplyReview::ASKED`): задачи нет, письмо не закрыто. Менеджер ответил в чате или прошло
     4 рабочих часа — письмо снова своим шагом (`x-route.reply-step`). Закрывает ответ поставщику или «Ответ не нужен». --}}
@props(['review', 'offer', 'deal', 'more' => 0])
@php $m = $review->message; $at = '/offers/'.$offer->number.'/letters?at='.$m->id; @endphp
<div class="step step--open">
    <span class="step-dot"></span>
    <div class="step-body">
        <div class="step-head step-head--plain"><span class="step-title">Ждём ответа менеджера</span></div>
        <div class="step-letter">
            <p class="text-sm text-ink-muted">Поставщик спросил <span class="nums">{!! \App\Support\Ago::html($m->date_at, true, words: false) !!}</span>, менеджеру показали <span class="nums">{!! \App\Support\Ago::html($review->asked_at, true, words: false) !!}</span></p>
            <p class="step-letter-words">{{ \App\Offers\InsurerReplies::words($m) ?: 'Письмо без текста' }}</p>
            @if ($more > 0)
                <button type="button" class="mt-1 block text-sm text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $at }}">Ещё {{ $more }} {{ \App\Support\Plural::of($more, ['письмо', 'письма', 'писем']) }}</button>
            @endif
            <div class="step-acts mt-3">
                @if (auth()->user()->canCrmMail())
                    <button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $at }}&reply=1">Ответить</button>
                @endif
                <form method="post" action="/work/deals/{{ $deal->id }}/reviews/done?read=1&message={{ $m->id }}">@csrf<button class="btn btn-s btn-quiet">Ответ не нужен</button></form>
            </div>
        </div>
    </div>
</div>
