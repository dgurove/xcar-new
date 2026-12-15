<?php

namespace App\Http\Middleware;

use App\Offers\Offer;
use App\Support\LinkPreview\Subject;
use App\Support\Surface;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Превью ссылок в мессенджерах (15.12.2026, владелец: «ссылки на сделки присылаются так — „Вход | XCAR“, непонятно, что за
 * ведро»). WhatsApp, Telegram, iMessage открывают ссылку без входа, и закрытый сайт уводил их на `/login`. Сборщику превью
 * (по User-Agent; войти он не может, сессия ему не нужна) — маленькая страница с OG-тегами машины (`Subject`), людям — как было.
 * Картинка — `/og/{offer}-{подпись}.jpg`: главный видимый кадр JPEG 1200×630 (webp конверсий WhatsApp показывает не везде);
 * подпись — чтобы номера не перебирали.
 */
final class LinkPreview
{
    private const BOTS = '~WhatsApp|TelegramBot|facebookexternalhit|Facebot|Twitterbot|Slackbot|vkShare|Viber|Discordbot|SkypeUriPreview|LinkedInBot|redditbot|Iframely|Embedly|Applebot~i';

    public const W = 1200;

    public const H = 630;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET')) {
            return $next($request);
        }
        if (preg_match('~^og/(\d+)-([0-9a-f]{16})\.jpg$~', $request->path(), $m)) {
            return $this->image((int) $m[1], $m[2]);
        }
        if (! preg_match(self::BOTS, (string) $request->userAgent()) || $request->hasHeader('Turbo-Frame')) {
            return $next($request);
        }
        $surface = Surface::fromHost($request->getHost());
        $subject = Subject::from($request, $surface);
        $photo = $subject->offer?->mainPhoto();
        $image = $photo ? $request->getSchemeAndHttpHost().('/og/'.$subject->offer->id.'-'.self::sign($subject->offer->id).'.jpg?v='.$photo->updated_at?->timestamp) : null;

        return response()->view('link-preview', [
            'subject' => $subject,
            'surface' => $surface,
            'url' => $request->fullUrl(),
            'image' => $image ?? $request->getSchemeAndHttpHost().'/pwa/'.$surface->value.'/apple-touch-icon.png',
            'large' => $image !== null,
        ])->header('Cache-Control', 'public, max-age=600');
    }

    public static function sign(int $offerId): string
    {
        return substr(hash_hmac('sha256', 'og:'.$offerId, (string) config('app.key')), 0, 16);
    }

    private function image(int $offerId, string $sig): Response
    {
        abort_unless(hash_equals(self::sign($offerId), $sig), 403);
        $media = Offer::find($offerId)?->mainPhoto();
        abort_unless($media && is_file($media->getPath()), 404);
        $name = 'og/'.$media->id.'-'.($media->updated_at?->timestamp ?? 0).'.jpg';
        $disk = Storage::disk('cache');
        if (! $disk->exists($name)) {
            @mkdir(dirname($disk->path($name)), 0775, true);
            try {
                Image::load($media->getPath())->fit(Fit::Crop, self::W, self::H)->format('jpg')->quality(82)->save($disk->path($name));
            } catch (Throwable $e) {
                report($e);
                abort(404);
            }
        }

        return response()->file($disk->path($name), ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=86400']);
    }
}
