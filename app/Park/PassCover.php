<?php

namespace App\Park;


/**
 * Обложка письма с QR-кодом — картинкой (21.12.2026, владелец: «почему разнобой, где-то название на фото, где-то в блоке»):
 * почтовики (Outlook, часть Яндекса и Mail.ru) текст поверх картинки не показывают, поэтому то же, что на странице, —
 * кадр ТС по центру, затемнение сверху и снизу, белый знак XCAR сверху, «Марка Модель, год» белым внизу — собираем JPEG сами.
 * Шрифт — Onest (письма наружу, правило CLAUDE.md). Кадра нет или файл не читается — null: письмо без обложки.
 */
final class PassCover
{
    private const W = 880;

    private const H = 440;

    public static function jpeg(Vehicle $vehicle): ?string
    {
        return self::render($vehicle, self::file($vehicle));
    }

    /** Обложка из данного файла кадра (`jpeg` берёт кадр ТС; отдельно — для проверки вида без медиатеки). */
    public static function render(Vehicle $vehicle, ?string $file): ?string
    {
        $photo = $file ? @imagecreatefromstring((string) file_get_contents($file)) : false;
        if (! $photo) {
            return null;
        }
        $canvas = imagecreatetruecolor(self::W, self::H);
        // Обрез по центру до 2:1 — середина кадра видна, как на странице (`background-position: center`).
        [$sw, $sh] = [imagesx($photo), imagesy($photo)];
        $scale = max(self::W / $sw, self::H / $sh);
        [$cw, $ch] = [(int) round(self::W / $scale), (int) round(self::H / $scale)];
        imagecopyresampled($canvas, $photo, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), self::W, self::H, $cw, $ch);
        // Затемнение: сверху под знаком, снизу под названием — те же доли, что у `.pickup-hero::after`.
        for ($y = 0; $y < self::H; $y++) {
            $t = $y / self::H;
            $alpha = $t < .32 ? .45 * (1 - $t / .32) : ($t > .42 ? .72 * (($t - .42) / .58) : 0);
            if ($alpha > 0) {
                imageline($canvas, 0, $y, self::W, $y, imagecolorallocatealpha($canvas, 0, 0, 0, (int) round(127 * (1 - $alpha))));
            }
        }
        $logo = @imagecreatefrompng(public_path('images/xcar-white-mail.png'));
        if ($logo) {
            $lh = 52;
            $lw = (int) round(imagesx($logo) * $lh / imagesy($logo));
            imagecopyresampled($canvas, $logo, (int) ((self::W - $lw) / 2), 36, 0, 0, $lw, $lh, imagesx($logo), imagesy($logo));
        }
        $font = resource_path('fonts/pdf/Onest-SemiBold.ttf');
        $name = $vehicle->titleWithYear();
        $size = 44;
        // Длинное название — мельче, чтобы влезло в строку с полями 40.
        while ($size > 28 && (imagettfbbox($size, 0, $font, $name)[2] ?? 0) > self::W - 80) {
            $size -= 2;
        }
        imagettftext($canvas, $size, 0, 40, self::H - 48, imagecolorallocate($canvas, 255, 255, 255), $font, $name);
        ob_start();
        imagejpeg($canvas, null, 86);

        return (string) ob_get_clean();
    }

    /** Файл того же кадра, что на странице (`PickupController::photo`): конверсия w960, иначе оригинал. */
    private static function file(Vehicle $vehicle): ?string
    {
        $media = $vehicle->offer?->mainPhoto() ?? $vehicle->mainPhoto();
        if (! $media) {
            return null;
        }
        $paths = array_filter([$media->hasGeneratedConversion('w960') ? $media->getPath('w960') : null, $media->getPath()]);
        foreach ($paths as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}
