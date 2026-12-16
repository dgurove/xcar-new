{{-- Превью ссылки для мессенджера (`Http\Middleware\LinkPreview`): только OG-теги, без шапки, скриптов и Turbo. --}}
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>{{ $subject->title }}</title>
    <meta name="robots" content="noindex, nofollow">
    @if ($subject->line)
    <meta name="description" content="{{ $subject->line }}">
    @endif
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $surface->label() }}">
    <meta property="og:title" content="{{ $subject->title }}">
    @if ($subject->line)
    <meta property="og:description" content="{{ $subject->line }}">
    @endif
    <meta property="og:url" content="{{ $url }}">
    <meta property="og:image" content="{{ $image }}">
    @if ($large)
    <meta property="og:image:type" content="image/jpeg">
    <meta property="og:image:width" content="{{ \App\Http\Middleware\LinkPreview::W }}">
    <meta property="og:image:height" content="{{ \App\Http\Middleware\LinkPreview::H }}">
    @endif
    <meta name="twitter:card" content="{{ $large ? 'summary_large_image' : 'summary' }}">
    <meta name="twitter:title" content="{{ $subject->title }}">
    @if ($subject->line)
    <meta name="twitter:description" content="{{ $subject->line }}">
    @endif
    <meta name="twitter:image" content="{{ $image }}">
</head>
<body>
    <h1>{{ $subject->title }}</h1>
    @if ($subject->line)
    <p>{{ $subject->line }}</p>
    @endif
</body>
</html>
