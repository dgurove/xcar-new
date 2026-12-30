{{-- Письмо в списке неразобранных (30.12.2026): вид ленты писем (`x-mail.letter`, классы `.letter*`) без действий и меню — окно стоит и на
     сайте, а кода почты CRM там нет. Нажатие раскрывает текст и файлы на месте; прочитанным письмо это не делает. --}}
@props(['message', 'base'])
@php
    $m = $message;
    $files = $m->files();
    $text = trim($m->shownText());
@endphp
<div class="letter">
    <span class="letter-face"><x-mail.sender-avatar :message="$m" :size="24"/></span>
    <details class="letter-body">
        <summary class="letter-head">
            <span class="letter-who">{{ \App\Mail\Chains\NodeTitle::who($m) }}</span>
            <span class="letter-title">{{ \App\Mail\Chains\NodeTitle::words($m, 160) ?: ($files->isNotEmpty() ? 'Только вложения' : 'Без своих слов') }}</span>
            @if ($files->isNotEmpty())<span class="letter-clip nums"><x-ui.icon name="attach" class="size-[1.2em]"/>{{ $files->count() }}</span>@endif
            <span class="letter-when nums">{{ \App\Support\Ago::at($m->date_at, true) }}</span>
        </summary>
        <div class="letter-text">
            <div class="text-sm text-ink-muted">{{ \App\Mail\Chains\NodeTitle::email($m) }}</div>
            @if ($text !== '')<div class="mt-2 whitespace-pre-line break-words">{{ $text }}</div>@endif
            @foreach ($files as $file)<x-ui.file class="mt-2" :name="$file->filename" :href="$base.'/attachments/'.$file->id" :mime="$file->mime" :bytes="$file->size"/>@endforeach
        </div>
    </details>
</div>
