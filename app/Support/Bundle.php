<?php

namespace App\Support;

use App\Billing\PayView;
use App\Chats\Chat;
use App\Notifications\TasksView;

/**
 * Какую сборку стилей и скриптов получает страница: у каждого приложения своя (`resources/{css,js}/entries`, `scripts/build.mjs`).
 * Не вошёл — гостевая: в ней нет ни кабинета, ни CRM. Вошёл — сборка хоста; у приложений одного раздела (чат, почта, оплаты,
 * задачи) — та, чьи экраны в них видит этот человек. Хосты разные, общего кэша браузера у них нет — сборка каждого цельная.
 */
final class Bundle
{
    /** Контроллер редактора и Trix: воркер качает их впрок там, где пишут письма (04.12.2026, поле письма пустовало 16 с). */
    private const EDITOR = '#/editor_controller\.js$|/trix/|lib/trix\.js$#';

    public static function current(): string
    {
        return request()->attributes->get('bundle') ?? (auth()->check() ? self::skin() : 'guest');
    }

    /** Экрану нужна другая сборка: гостю с перепиской — сайта (`x-chat.box`), чужому вошедшему — гостевая (`auth.foreign`). Звать до шапки страницы: слот рисуется раньше неё. */
    public static function use(string $app): void
    {
        request()->attributes->set('bundle', $app);
    }

    /** Чьи экраны у этого хоста: класс `surface-…` на `<body>` и сборка вошедшему. */
    public static function skin(): string
    {
        $user = auth()->user();

        return match ($surface = Surface::current()) {
            // Чаты, сделки и избранное сайта открыты на любом хосте (`ResolveSurface::SHARED`): ссылок туда у парковки и логистики нет,
            // но по адресу страница откроется, а её стилей в их сборках нет.
            Surface::Park, Surface::Logistics => request()->is('chats', 'chats/*', 'deals', 'deals/*', 'account/interests', 'account/favorites') ? 'site' : $surface->value,
            Surface::Mail => 'crm',
            Surface::Chat => Chat::staffView($user) ? 'crm' : 'site',
            Surface::Pay => PayView::staff() ? 'crm' : 'site',
            Surface::Tasks => TasksView::staff() ? 'crm' : 'site',
            default => $surface->value,
        };
    }

    /** Точки входа для `@vite`. */
    public static function entries(): array
    {
        $app = self::current();

        return ["resources/css/entries/{$app}.css", "resources/js/entries/{$app}.js"];
    }

    /**
     * Метка сборки: воркер и страница по ней узнают, что вышла новая. Только по файлам своего приложения — выкладка с правкой CRM
     * не перезагружает окна менеджеров. Сборка меняется с новым контейнером, память процесса её не переживёт.
     */
    public static function build(?string $app = null): string
    {
        static $known = [];

        return $known[$app ??= self::current()] ??= ($files = self::files($app)) ? 'b'.substr(md5(implode($files)), 0, 8) : 'dev';
    }

    /**
     * Метка воркера — по хосту, а не по человеку: иначе вход и выход меняли бы воркера и перезагружали окна. В ней все сборки,
     * что бывают на хосте.
     */
    public static function hostBuild(): string
    {
        $apps = match ($surface = Surface::current()) {
            Surface::Mail => ['crm'],
            Surface::Chat, Surface::Pay, Surface::Tasks => ['site', 'crm'],
            default => [$surface->value],
        };

        return implode('', array_map(self::build(...), ['guest', ...$apps]));
    }

    /** Что воркеру держать в кэше впрок: точки входа этой сборки и редактор письма. */
    public static function ahead(): array
    {
        $app = self::current();
        $staff = in_array($app, ['crm', 'park', 'logistics'], true);
        $files = [];
        foreach (self::chunks($app) as $key => $chunk) {
            if (! empty($chunk['isEntry']) || str_contains($key, ':_vendor') || ($staff && preg_match(self::EDITOR, $key))) {
                array_push($files, $chunk['file'], ...($chunk['css'] ?? []));
            }
        }

        return array_values(array_unique(array_map(fn (string $file) => '/build/'.$file, $files)));
    }

    /** Все файлы сборки приложения. */
    private static function files(string $app): array
    {
        $files = array_column(self::chunks($app), 'file');
        sort($files);

        return $files;
    }

    /** Куски приложения из общего манифеста: точки входа — своим именем, остальное — с приставкой `crm:` (`scripts/build.mjs`). */
    private static function chunks(string $app): array
    {
        static $manifest;
        $manifest ??= is_file($path = public_path('build/manifest.json')) ? json_decode(file_get_contents($path), true) : [];

        return array_filter($manifest, fn (string $key) => str_starts_with($key, $app.':') || preg_match("#/entries/{$app}\.(css|js)$#", $key), ARRAY_FILTER_USE_KEY);
    }
}
