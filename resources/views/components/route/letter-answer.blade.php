{{-- Готовый ответ поставщику под его письмом (27.12.2026, `Offers\LetterAnswer`; владелец: «готовый ответ, одна кнопка», само ничего не уходит):
     текст можно поправить, документы — галками, «Отправить» — ответом в ветку. Чего нет — серой фразой, где можно — просьба менеджеру. --}}
@props(['answer', 'offer', 'letter', 'accent' => true])
@php
    // Своё имя поля и метка письма: `text` — у «Сообщения менеджеру» той же машины, после его ошибки оно вставало сюда (27.12.2026).
    $mine = (int) old('letter') === $letter->id;
    $tone = $accent ? 'btn-accent step-main' : 'btn-quiet';
@endphp
@if ($answer->missing)<p class="mt-2 text-sm text-ink-muted">{{ $answer->missing }}</p>@endif
@if ($answer->text !== null)
    <form method="post" action="/offers/{{ $offer->number }}/letters/{{ $letter->id }}/answer" class="letter-answer">
        @csrf
        <input type="hidden" name="letter" value="{{ $letter->id }}">
        <textarea name="reply_text" class="field-input" rows="{{ max(2, substr_count($answer->text, "\n") + 1 + intdiv(mb_strlen($answer->text), 60)) }}" aria-label="Ответ поставщику">{{ $mine ? old('reply_text', $answer->text) : $answer->text }}</textarea>
        @foreach ($answer->files as $key => $file)
            <label class="row row-check">
                <span class="min-w-0 flex-1 truncate">{{ $file['label'] }}</span>
                <span class="check"><input type="checkbox" name="files[]" value="{{ $key }}" @checked(! $mine || in_array($key, (array) old('files', []), true))></span>
            </label>
        @endforeach
        <button class="btn btn-s {{ $tone }}">Отправить</button>
    </form>
@elseif ($answer->ask)
    <form method="post" action="/offers/{{ $offer->number }}/letters/{{ $letter->id }}/ask" class="mt-3">@csrf<button class="btn btn-s w-full {{ $tone }}">Запросить у менеджера</button></form>
@endif
@error('answer')<p class="mt-2 text-sm text-danger">{{ $message }}</p>@enderror
