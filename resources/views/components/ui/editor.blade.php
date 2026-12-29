{{-- Редактор письма на Trix: значение в скрытом поле, форматирование минимальное. focus — курсор сразу в начало (ответ на письмо).
     bare — поле письма в почтовом редакторе (`compose-fields`): без рамки и заливки, панель форматирования снизу и спрятана,
     её показывает «Aa» (`.compose[data-format]`).
     Запасное поле (04.12.2026, владелец: «нажал „Ответить“ — текст не написать, постоянно»): Trix приходит двумя ленивыми кусками
     (`editor_controller` → `lib/trix.js`), и пока их нет, `<trix-editor>` — пустая полоса нулевой высоты. Поэтому сразу стоит
     обычный `textarea[data-editor-plain]` без имени: ввод пишет в скрытое поле строками (`core/editor.js` `plainEditor`), Trix встаёт
     вместо него, только если в нём ещё не писали (`editor-wait` → `editor_controller`, `html.trix-ready`); начали — оно до конца письма. --}}
@props(['name', 'label' => null, 'value' => null, 'focus' => false, 'bare' => false])
@php
    $id = 'ed-'.$name;
    $error = $errors->first($name);
    $html = (string) old($name, $value);
    // Текст значения без разметки — для запасного поля: строки и абзацы как в Trix (`<div>`, `<br>`).
    $plain = preg_replace(['/<br\s*\/?>/i', '/<\/(div|p|li|h\d|blockquote)>/i'], "\n", $html);
    $plain = trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5)));
@endphp
<div class="{{ $bare ? 'editor-bare' : 'field' }} editor-wait {{ $error ? 'field-invalid' : '' }}" data-controller="editor" @if ($focus) data-editor-focus-value="true" @endif>
    @if ($label)<label for="{{ $id }}" class="field-label">{{ $label }}</label>@endif
    <input id="{{ $id }}" type="hidden" name="{{ $name }}" value="{{ $html }}">
    <textarea class="editor-plain {{ $bare ? '' : 'field-input min-h-48' }}" data-editor-plain rows="{{ $bare ? 5 : 8 }}" @if ($bare) placeholder="Текст письма" @endif @if ($label) aria-label="{{ $label }}" @endif>{{ $plain }}</textarea>
    @if ($bare)
        <trix-editor input="{{ $id }}" toolbar="tb-{{ $id }}" class="trix-content" placeholder="Текст письма" data-editor-target="editor"></trix-editor>
        <trix-toolbar id="tb-{{ $id }}"></trix-toolbar>
    @else
        <trix-editor input="{{ $id }}" class="field-input trix-content min-h-48" data-editor-target="editor"></trix-editor>
    @endif
    @if ($error)<p class="field-error">{{ $error }}</p>@endif
</div>
