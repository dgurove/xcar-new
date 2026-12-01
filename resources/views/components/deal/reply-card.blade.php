{{-- Письмо поставщика первым в ходе сделки (30.11.2026, владелец по Hongqi H5 2610162212: «явно же письмо о том, что неактуально, —
     почему в ходе сделки „Спросить менеджера“, а не две кнопки „Поставщик отказал / Поставщик ошибся“», «нам поставщик ответил —
     это самое приоритетное»). Пока по сделке письмо на разборе (`ReplyReview::leadOf`), текущий шаг начинается с этой плашки:
     что за письмо (`ReplyKind`), слова поставщика, две кнопки по делу (`ReplyKind::action`); кнопки самого шага до разбора не
     рисуются (`x-route.path`). Шторка разбора — событием `disclose-{deal}` (её рисует `x-deal.reply-review line` рядом), отказ —
     `declined:open` (`x-deal.declined-sheet`), остальное — `POST /work/deals/{deal}/reviews/done` (`Disclose::dismiss`). --}}
@props(['deal'])
@php
    use App\Offers\InsurerReplies;
    use App\Offers\ReplyKind;
    use App\Support\Ago;
    $lead = $deal->isActive() && $deal->buyer_id && auth()->user()?->canEditDeals() ? \App\Offers\ReplyReview::leadOf($deal) : null;
@endphp
@if ($lead)
    @php
        $letter = $lead['letter'];
        $kind = $lead['kind'];
        $action = $kind->action();
        $number = $deal->offer->number;
        $more = $lead['letters']->count() - 1;
        $words = InsurerReplies::words($letter) ?: $letter->files()->pluck('filename')->implode(', ');
        $title = $kind === ReplyKind::Other ? 'Поставщик ответил' : $kind->title();
        // Шторка разбора: письмо проходит шаг (счёт, согласие, просьба реквизитов) — с отмеченным шагом.
        $disclose = 'disclose-'.$deal->id.(\App\Offers\Actions\Disclose::stepExit($deal, $lead['letters']) ? ':step' : ':open');
        $done = '/work/deals/'.$deal->id.'/reviews/done';
        $letters = '/offers/'.$number.'/letters?at='.$letter->id;
    @endphp
    <div {{ $attributes->class('reply-card mt-3 rounded-(--radius-m) bg-surface-2 p-3') }}>
        <div class="flex flex-wrap items-baseline gap-x-2">
            <span @class(['text-sm', 'text-danger' => $action === 'declined', 'text-ink-muted' => $action !== 'declined'])>{{ $title }}</span>
            <span class="nums text-sm text-ink-dim">{!! Ago::html($letter->date_at, true, words: false) !!}</span>
        </div>
        @php
            // Письмо со счётом (01.12.2026, владелец: «лучше не текст письма, а сам счёт — они одно и то же пишут, когда счёт отправляют»):
            // вместо слов — файлы письма строками, нажатие открывает документ.
            $billFiles = $kind === ReplyKind::Invoice ? $letter->files()->reject(fn ($f) => $f->isImage()) : collect();
        @endphp
        @if ($billFiles->isNotEmpty())
            <div class="mt-2 flex flex-col gap-2">
                @foreach ($billFiles as $f)
                    <x-ui.file :name="$f->filename" :href="'/work/mail/attachments/'.$f->id" :mime="$f->mime" :bytes="$letter->filesFrozen() ? null : $f->size"/>
                @endforeach
            </div>
        @elseif ($words !== '')
            <button type="button" class="mt-1 block w-full text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $letters }}">
                <span class="line-clamp-3 break-words">{{ $words }}</span>
            </button>
        @endif
        @if ($more > 0)
            <button type="button" class="mt-1 text-sm text-ink-muted" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $letters }}">ещё {{ $more }} {{ \App\Support\Plural::of($more, ['письмо', 'письма', 'писем']) }} ›</button>
        @endif
        {{-- Кнопки — рядом, длинная не влезла — каждая своей строкой (`.step-acts`, как кнопки шага). --}}
        @php
            // Ответ на запись на подписание (01.12.2026): «записали» — «Запись подтверждена…», другое время — «Поставщик предложил другое
            // время…» той же шторкой, что у шага, с тем, что разобрал `SigningReply` (разобралось целиком — шаг прошёл сам).
            $signStage = $kind === ReplyKind::Booking ? $deal->offer->position()?->stage?->loadMissing('exits') : null;
            $signing = $signStage && \App\Offers\Signing::confirmable($signStage);
            $signReply = $signing ? \App\Offers\SigningReply::of($deal) : null;
            $signExits = $signing ? $signStage->loadedExits() : collect();
            $slotsExit = $signExits->first(fn ($e) => \App\Offers\Signing::slotsExit($e));
            $confirmExit = $signExits->first(fn ($e) => \App\Offers\Signing::confirmExit($e));
        @endphp
        <div class="step-acts mt-3">
            @if ($slotsExit && $confirmExit)
                @php $booked = $signReply?->kind === 'booked'; @endphp
                <div data-controller="sheet" @class(['step-main' => ! $booked])>
                    <button type="button" @class(['btn btn-s', 'btn-accent' => ! $booked, 'btn-quiet' => $booked]) data-action="sheet#open" aria-controls="reply-slots-{{ $deal->id }}">Поставщик предложил другое время…</button>
                    <x-deal.signing-slots-sheet :id="'reply-slots-'.$deal->id" :deal="$deal" :exit="$slotsExit" :reply="$signReply"/>
                </div>
                <div data-controller="sheet" @class(['step-main order-first' => $booked])>
                    <button type="button" @class(['btn btn-s', 'btn-accent' => $booked, 'btn-quiet' => ! $booked]) data-action="sheet#open" aria-controls="reply-confirm-{{ $deal->id }}">Запись подтверждена…</button>
                    <x-deal.signing-confirm-sheet :id="'reply-confirm-'.$deal->id" :deal="$deal" :exit="$confirmExit" :reply="$signReply"/>
                </div>
            @else
            @switch($action)
                @case('declined')
                    <button type="button" class="btn btn-s btn-accent step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="declined:open">Поставщик отказал…</button>
                    <form method="post" action="{{ $done }}?why=mistake">@csrf<button class="btn btn-s btn-quiet">Поставщик ошибся</button></form>
                    @break
                @case('invoice')
                    @if ($deal->paysSupplierSelf())
                        <button type="button" class="btn btn-s btn-accent step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $disclose }}">Показать счёт менеджеру</button>
                        <form method="post" action="{{ $done }}">@csrf<button class="btn btn-s btn-quiet">Не показывать</button></form>
                    @else
                        {{-- Поставщику платим мы («Через Р.О.С.», 01.12.2026): счёт выставлен на нас, менеджеру он не нужен — он платит по нашему. --}}
                        <form method="post" action="/work/deals/{{ $deal->id }}/reviews/invoice" class="step-main">@csrf<button class="btn btn-s btn-accent w-full">Счёт получен</button></form>
                        <form method="post" action="{{ $done }}">@csrf<button class="btn btn-s btn-quiet">Это не счёт</button></form>
                    @endif
                    @break
                @case('answer')
                    <x-mail.window-button :url="'/offers/'.$number.'/letters?'.http_build_query(['reply' => 1, 'at' => $letter->id])" label="Ответить" icon="reply" class="btn-s btn-accent step-main"/>
                    <form method="post" action="{{ $done }}?read=1">@csrf<button class="btn btn-s btn-quiet">Ответ не нужен</button></form>
                    @break
                @case('show')
                    <button type="button" class="btn btn-s btn-accent step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $disclose }}">Показать менеджеру…</button>
                    <form method="post" action="{{ $done }}">@csrf<button class="btn btn-s btn-quiet">Не показывать</button></form>
                    @break
                @default
                    <form method="post" action="{{ $done }}?read=1" class="step-main">@csrf<button class="btn btn-s btn-accent">Прочитано</button></form>
                    <button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $disclose }}">Показать менеджеру…</button>
            @endswitch
            @endif
        </div>
    </div>
@endif
