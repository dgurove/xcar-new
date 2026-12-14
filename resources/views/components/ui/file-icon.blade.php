{{-- Значок файла — листок с загнутым углом, тон по типу, тип мелко внизу (14.12.2026, владелец выбрал из макетов вариант А, «как в
     iOS»). Веса в значке больше нет (с 13.11 по 14.12 был): он второй строкой под именем (`x-ui.file`). bytes принимается и не
     рисуется — старые вызовы не ломаются. Маленький (`file-icon-s`, чипы) и в чате — плитками (CSS). --}}
@props(['name', 'mime' => null, 'bytes' => null])
@php
    // Имя без расширения с точкой в дате («Счёт поставщика от 10.11.2026») — тип по mime, а не «2026».
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    // Без расширения — по mime; вложения письма «text/plain» и «message/rfc822» — «txt» и «eml», а не «plai» и «rfc8» (12.11.2026).
    $ext = $ext !== '' && ! ctype_digit($ext) ? $ext : match ((string) $mime) {
        'text/plain' => 'txt',
        'message/rfc822' => 'eml',
        'text/html' => 'html',
        default => explode('/', (string) $mime)[1] ?? '',
    };
    $kind = match (true) {
        $ext === 'pdf' => 'pdf',
        in_array($ext, ['xls', 'xlsx', 'csv', 'ods']) => 'sheet',
        in_array($ext, ['doc', 'docx', 'rtf', 'odt', 'txt']) => 'doc',
        in_array($ext, ['zip', 'rar', '7z', 'gz', 'tar']) => 'zip',
        str_starts_with((string) $mime, 'image/') || in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif', 'gif']) => 'image',
        default => 'other',
    };
@endphp
<span {{ $attributes->merge(['class' => 'file-icon'.($kind !== 'other' ? " file-icon-$kind" : '')]) }}>
    <span class="file-icon-ext">{{ mb_substr($ext === 'jpeg' ? 'jpg' : $ext, 0, 4) ?: '?' }}</span>
</span>
