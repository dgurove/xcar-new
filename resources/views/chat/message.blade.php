{{-- Один пузырь: цитата ответа, текст со ссылками (Linkify), фото сеткой, время, «изменено»,
     галочки на своих (одна — ушло, две — прочитано). Удалённое — «Сообщение удалено»; сотруднику
     виден и сам текст. data-* — для склейки, дней, галочек и меню на клиенте. --}}
@php
    use App\Chats\AuthorKind;
    $deleted = $m->isDeleted();
    $own = !$readonly && !$deleted && $m->ownedBy($user);
    // Удалить: своё — автору, любое в чате площадки — админу (17.11.2026, `Message::deletableBy`).
    $del = !$readonly && !$deleted && !$system && $m->deletableBy($user, $chat);
    $reply = $m->reply_to && !$deleted ? $m->replied() : null;
    $images = $deleted ? collect() : $m->files->filter->isImage();
    // Удалённое видят только сотрудники — файлы строками, без миниатюр.
    $docs = $deleted ? $m->files : $m->files->reject->isImage();
    // Мета (время, галочки) сидит на последней строке текста; в пузыре из одних фото — поверх фото.
    $photoOnly = !$deleted && !$m->text && $images->isNotEmpty() && $docs->isEmpty();
    // Под пузырём — кнопки шага (сообщение площадки с просьбой) или «Это чек об оплате» (файлы менеджера, шаг ждёт документ).
    // `ask` — вопрос площадки без просьбы шага (11.11.2026: «Когда покупатель сможет подписать?» — `x-chat.signing-keys`).
    // Ход сделки сообщением менеджера (`ask` answer/act, `ManagerSays`) — обычный пузырь, кнопок под ним нет.
    // Напоминание площадки (`ask` need:…, `Chats\Needs`) — обычный пузырь: на него отвечают сообщением «… сами».
    $stepKeys = !$deleted && !$system && ($m->requirement_id || ($m->ask && $m->ask !== \App\Offers\PriceTalk::ASK && !\App\Chats\ManagerSays::is($m) && !\App\Chats\Needs::is($m->ask)));
    // Просьба нового документа об оплате (`Needs::PROOF`, 18.12.2026) — пузырь площадки с «Приложить» в сделку, пока не приложили.
    $proofKeys = !$deleted && !$system && $m->ask === \App\Chats\Needs::PROOF && !$m->need_done_at;
    // Новая цена сделки (28.12.2026, `Offers\PriceTalk`) — кнопки только под последним словом о ней: нашим (`ask = price`) или ответом менеджера.
    $priceTalk = !$deleted && !$system && ($m->ask === \App\Offers\PriceTalk::ASK || ($m->ask === 'answer' && $m->reply_to)) ? \App\Offers\PriceTalk::inChat($chat) : null;
    $priceTalk = $priceTalk?->keyMessage($chat)?->id === $m->id ? $priceTalk : null;
    // Цену менеджера ниже закупочной видят наши, ему об этом не говорим.
    $priceLow = $priceTalk && $priceTalk->state === \App\Offers\PriceTalk::PROPOSED && !$priceTalk->acceptable() && \App\Chats\Chat::staffView($user);
    $docPick = !$deleted && !$stepKeys && ($docAsk ?? null) && $m->author_kind === AuthorKind::Participant && $m->files->isNotEmpty()
        && $m->created_at->gte($docAsk->created_at->copy()->subDays(2));
    // «Это…» в просмотре файла — файл в сделку (10.12.2026, `FileToDeal`): идущая сделка чата, сотруднику — любой, менеджеру — свой.
    $toDeal = !$deleted && !$system && ($toDealDeal ?? null) && \App\Chats\Actions\FileToDeal::allows($chat, $m, $user);
    // Фото легло в сделку — строкой под фото «✓ Паспорт в сделке», как у файлов (14.12.2026, владелец: плашка на фото «жалко
    // выглядит», и «Паспорт» подписью ниже — то же второй раз). Подпись, что только слово вида (пустой текст при отправке из окна
    // «Это паспорт» — `FileToDeal::KINDS`), не рисуется: строка её и есть. Свой текст менеджера остаётся, строка — под ним.
    $dealKinds = $images->pluck('deal_as')->filter()->unique()->values();
    $dealWords = $dealKinds->map(fn ($k, $i) => ($w = \App\Chats\Actions\FileToDeal::MARKS[$k] ?? $k) && $i ? mb_strtolower(mb_substr($w, 0, 1)).mb_substr($w, 1) : $w);
    $photoDeal = $deleted || $dealWords->isEmpty() ? null
        : ($dealWords->count() === 2 ? $dealWords->join(' и ') : $dealWords->join(', ')).' в сделке';
    $echo = $photoDeal && $m->text !== null && $dealKinds->contains(fn ($k) => in_array(mb_strtolower(trim($m->text)),
        [mb_strtolower(\App\Chats\Actions\FileToDeal::KINDS[$k] ?? ''), mb_strtolower(\App\Chats\Actions\FileToDeal::MARKS[$k] ?? '')], true));
    if ($photoDeal) {
        $photoOnly = false;
    }
    $author = $system || $cont ? null : $m->authorName($chat, $user);
    $authorShown = $author !== null && ($readonly || (!$mine && !$chat->isBuyerChat() && $author !== $chat->counterpartName($user)));
    // Фото — как в мессенджерах (11.12.2026, владелец: «почти без рамок, чип времени в углу фото — база»): пузырь шириной фото,
    // окантовка 3 px; первое в пузыре (нет имени и цитаты) — от верхнего края (`photo-top`).
    // Размеры известны у всех (`chat_files.width`) — иначе прежний вид: пузырь по подписи, фото внутри.
    $photoSized = $images->isNotEmpty() && $images->every(fn ($f) => $f->width && $f->height);
    $photoTop = $images->isNotEmpty() && !$authorShown && !$reply;
@endphp
<div class="msg {{ $system ? 'is-system' : ($mine ? 'is-mine' : 'is-their') }} {{ $cont ? 'is-cont' : '' }} {{ ($end ?? true) ? 'is-end' : '' }} {{ $mine && !$system && $m->seq <= $readSeq ? 'is-read' : '' }} {{ $m->edited_at && !$deleted ? 'is-edited' : '' }} {{ $photoOnly ? 'is-photo' : '' }} {{ $photoSized ? 'has-photo' : '' }} {{ $photoTop ? 'photo-top' : '' }} {{ $docs->isNotEmpty() ? 'has-file' : '' }} {{ $stepKeys || $docPick || $proofKeys || $priceTalk ? 'has-step' : '' }}" data-seq="{{ $m->seq }}" data-day="{{ $day }}" data-author="{{ $m->author_id ?? $m->author_kind->value }}" @if ($own) data-own @endif @if ($del) data-del @endif @if ($deleted) data-deleted @endif @if (!$system && !$readonly && !$deleted) data-action="contextmenu->chat#menu:prevent pointerdown->chat#press pointerup->chat#release pointercancel->chat#release pointermove->chat#drag" @endif>
    @if ($system)
        <div class="msg-system">{{ $m->text }}</div>
    @else
        <div class="msg-bubble {{ !$readonly && !$deleted ? 'has-more' : '' }}" @if ($m->text && !$deleted) data-text="{{ $m->text }}" @endif>
            {{-- Меню пузыря — кружок «⌄» в углу (17.11.2026, владелец: удаление «красиво, удобно, ненавязчиво»; правую кнопку
                 никто не знал): на ПК при наведении, на телефоне всегда и ещё долгим нажатием (11.12.2026, владелец). --}}
            @if (!$readonly && !$deleted)<button type="button" class="msg-more" data-action="chat#more" aria-label="Действия с сообщением"><x-ui.icon name="unfold" class="size-4"/></button>@endif
            {{-- Имя над чужим пузырём — где на той стороне могут быть разные люди (площадка) или читает сотрудник; покупателю и его менеджеру имя говорит полоса сверху. --}}
            {{-- То же имя, что в шапке чата, не повторяем (20.11.2026, владелец: «зачем имя писать, если сверху имя написано»): у
                 пузыря оно — только когда на той стороне пишет не тот, кто в шапке. --}}
            @if ($authorShown)<div class="msg-author">{{ $author }}</div>@endif
            @if ($reply)
                <button type="button" class="msg-quote" data-action="chat#jump" data-seq="{{ $reply->seq }}"><span class="msg-quote-name">{{ $reply->authorName($chat, $user) }}</span>{{ $reply->preview(80) }}</button>
            @endif
            @if ($images->isNotEmpty())
                <div class="msg-photos {{ $images->count() > 1 ? 'is-grid' : '' }} {{ $images->count() % 2 === 1 && $images->count() > 1 ? 'is-odd' : '' }}">
                    @foreach ($images as $f)<a href="/chats/{{ $m->chat_id }}/files/{{ $f->id }}" data-action="chat#view:prevent" data-file="{{ $f->id }}" @if ($toDeal) data-deal @endif @if ($f->deal_as) data-deal-as="{{ $f->deal_as }}" @endif><img src="/chats/{{ $m->chat_id }}/files/{{ $f->id }}?feed=1" @if ($size = $f->sizeStyle()) style="{{ $size }}" @endif data-thumb="/chats/{{ $m->chat_id }}/files/{{ $f->id }}?thumb=1" alt="" loading="lazy" decoding="async"></a>@endforeach
                </div>
            @endif
            {{-- Файл — как в Telegram (25.11.2026, владелец прислал снимок): значок слева, имя, под ним «вес - Скачать» (дефис — как у Telegram, исключение владельца); значок и имя
                 открывают шторку документов, «Скачать» (`download`, шторка такие не ловит) — сам файл, и PDF тоже. --}}
            @foreach ($docs as $f)
                @php $href = '/chats/'.$m->chat_id.'/files/'.$f->id; @endphp
                <div class="msg-file">
                    <a href="{{ $href }}" target="_blank" data-doc="{{ \App\Support\Docs::type($f->mime, $f->name) }}" data-doc-name="{{ \App\Support\Docs::label($f->name) }}" title="{{ $f->name }}" class="msg-file-open" @if ($toDeal) data-doc-deal="{{ $href }}/deal" @endif @if ($f->deal_as) data-deal-as="{{ $f->deal_as }}" @endif>
                        <x-ui.file-icon :name="$f->name" :mime="$f->mime"/>
                        <span class="msg-file-name"><x-ui.file-name :name="$f->name"/></span>
                    </a>
                    <div class="msg-file-sub"><span class="nums">{{ \App\Support\FileSize::short($f->size) }}</span>@if (!$deleted)<span aria-hidden="true">-</span><a href="{{ $href }}" download="{{ $f->name }}" class="msg-file-get" data-controller="file" data-action="file#share" data-file-name="{{ $f->name }}">Скачать</a>@endif</div>
                    @if ($f->deal_as && !$deleted)<div class="msg-file-deal"><x-ui.icon name="done" class="size-3.5"/>{{ \App\Chats\Actions\FileToDeal::MARKS[$f->deal_as] ?? '' }} в сделке</div>@endif
                </div>
            @endforeach
            @if ($deleted)
                {{-- Сюда доходят только сотрудники (собеседнику удалённого нет, `Message::hiddenFor`): что было — серым, кто и когда удалил. --}}
                @if ($m->text)<div class="msg-text">{!! \App\Support\Linkify::html($m->text) !!}</div>@endif
                <div class="msg-deleted">Удалено@if ($m->deletedBy): {{ $m->deletedBy->is($user) ? 'вами' : $m->deletedBy->shortName() }}@endif, <span class="nums">{!! \App\Support\Ago::html($m->deleted_at, true, words: false) !!}</span></div>
            @elseif ($m->text && ! $echo)
                <div @class(['msg-text', 'no-meta' => $photoDeal])>{!! \App\Support\Linkify::html($m->text) !!}@if ($priceLow)<br><span class="text-danger">Ниже закупочной</span>@endif</div>
            @endif
            @if ($photoDeal)
                <div class="msg-text msg-photo-deal"><x-ui.icon name="done" class="size-3.5"/>{{ $photoDeal }}</div>
            @endif
            <div class="msg-meta">@if ($m->edited_at && !$deleted)<span>изменено</span>@endif<span class="nums">{{ $m->created_at->format('H:i') }}</span>@if ($mine)@include('chat.ticks')@endif</div>
        </div>
        {{-- Кнопки шага под сообщением площадки (`x-chat.step-keys`) и «Это чек об оплате» под файлами менеджера. --}}
        @if ($stepKeys)
            @if ($m->ask === 'signing')
                <x-chat.signing-keys :message="$m" :chat="$chat" :user="$user" :readonly="$readonly"/>
            @elseif ($m->ask === 'reprice')
                <x-chat.reprice-keys :message="$m" :chat="$chat" :user="$user" :readonly="$readonly"/>
            @else
                <x-chat.step-keys :message="$m" :chat="$chat" :user="$user" :readonly="$readonly"/>
            @endif
        @elseif ($priceTalk)
            <x-chat.price-keys :talk="$priceTalk" :chat="$chat" :user="$user" :readonly="$readonly"/>
        @elseif ($proofKeys)
            <x-chat.proof-keys :message="$m" :chat="$chat" :user="$user"/>
        @elseif ($docPick)
            <x-chat.doc-pick :message="$m" :ask="$docAsk" :user="$user" :chat="$chat"/>
        @endif
    @endif
</div>
