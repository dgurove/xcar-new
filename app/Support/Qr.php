<?php

namespace App\Support;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Common\Mode;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * QR любой строки — как в Telegram (03.12.2026, владелец: «красивые, не квадратные, а скруглённые», затем крупно рядом с
 * Telegram: «углы всё ещё прямые, точки круглые, а не скруглённые квадраты»). Способ — Telegram iOS
 * (`submodules/QrCode/Sources/QrCode.swift`): у тёмного модуля скругляется наружный угол, где оба соседа по сторонам светлые,
 * радиусом 1/3 — одиночный модуль скруглённым квадратом; у светлого модуля в углу, где тёмные оба соседа по сторонам и по
 * диагонали, — тёмный наплыв (квадрат ¼ без четверти круга ¼): внутренние углы тоже скруглены. Середины модулей на месте,
 * сканеры читают как прежде. Три «глаза» — кольцо 7×7 и квадрат 3×3, скруглённые. Матрица — chillerlan, фигуры — свои.
 * SVG для экрана (`currentColor`, без поля: поле и белую плитку в тёмной теме даёт класс `.qr`), PNG — чёрное на белом с
 * полем: файл скачивания, письмо, PDF (dompdf SVG из строки не рисует).
 */
final class Qr
{
    /** Скругление наружного угла модуля и внутреннего наплыва — доли модуля, как у Telegram iOS. */
    private const OUTER = 1 / 3;

    private const INNER = .25;

    /** logo — знак поверх середины (страница оплаты): запас на ошибки H, иначе закрытая середина не прочтётся. */
    public static function svg(string $text, bool $logo = false): string
    {
        [$n, $boxes, $fillets] = self::shapes($text, $logo);
        $d = '';
        foreach ($boxes as [$x, $y, $w, $h, $r]) {
            $d .= self::path($x, $y, $w, $h, $r);
        }
        foreach ($fillets as [$cx, $cy, $dx, $dy]) {
            $d .= self::fillet($cx, $cy, $dx, $dy);
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$n.' '.$n.'" aria-hidden="true">'
            .'<path fill="currentColor" fill-rule="evenodd" d="'.$d.'"/></svg>';
    }

    /** PNG байтами: scale — пикселей на модуль, quiet — белое поле в модулях (в счёте 0: края кода вровень с банковским блоком). */
    public static function png(string $text, int $scale = 12, int $quiet = 3, bool $logo = false): string
    {
        [$n, $boxes, $fillets] = self::shapes($text, $logo);
        // Прямые края модулей ложатся ровно на пиксели (масштаб целый), сглаживать нужно только углы — их рисуют штампы.
        $s = $scale;
        $size = ($n + 2 * $quiet) * $s;
        $out = imagecreatetruecolor($size, $size);
        $white = 0xFFFFFF;
        $black = 0x000000;
        imagefilledrectangle($out, 0, 0, $size - 1, $size - 1, $white);
        // Кольцо глаза — фигура, дырка — фон, точка — снова фигура: первые девять фигур — глаза (ровно как evenodd в SVG).
        foreach ($boxes as $i => [$x, $y, $w, $h, $r]) {
            $fill = $i < 9 && $i % 3 === 1 ? $white : $black;
            self::box($out, ($x + $quiet) * $s, ($y + $quiet) * $s, $w * $s, $h * $s, array_map(fn ($v) => $v * $s, $r),
                $fill, $fill === $black ? $white : $black);
        }
        // Наплыв: квадрат ¼ в углу светлого модуля чёрный, кроме круга ¼ с серединой внутри модуля — вогнутый край.
        $f = self::INNER * $s;
        foreach ($fillets as [$cx, $cy, $dx, $dy]) {
            self::quarter($out, ($cx + $quiet) * $s, ($cy + $quiet) * $s, $dx, $dy, $f, $white, $black);
        }
        ob_start();
        imagepng($out, null, 9);

        return (string) ob_get_clean();
    }

    public static function pngDataUri(string $text, int $scale = 5, int $quiet = 2): string
    {
        return 'data:image/png;base64,'.base64_encode(self::png($text, $scale, $quiet));
    }

    /**
     * Фигуры в модулях. Прямоугольники: [x, y, ширина, высота, [радиусы углов: лв, пв, пн, лн]] — сначала три глаза
     * (кольцо 7, дырка 5, точка 3: для SVG их разводит evenodd), потом модули данных. Наплывы: [x, y угла светлого
     * модуля, dx, dy — внутрь модуля].
     *
     * @return array{0: int, 1: list<array{0: float, 1: float, 2: float, 3: float, 4: list<float>}>, 2: list<array{0: int, 1: int, 2: int, 3: int}>}
     */
    private static function shapes(string $text, bool $logo): array
    {
        $qr = new QRCode(new QROptions(['eccLevel' => $logo ? EccLevel::H : EccLevel::M, 'addQuietzone' => false]));
        // Режим данных — как у `QRCode::render`: первый, что примет строку (цифры, буквы, байты…).
        foreach (Mode::INTERFACES as $mode) {
            if ($mode::validateString($text)) {
                $qr->addSegment(new $mode($text));
                break;
            }
        }
        $dark = $qr->getQRMatrix()->getMatrix(true);
        $n = count($dark);
        $inEye = fn (int $x, int $y) => ($x < 7 && $y < 7) || ($x >= $n - 7 && $y < 7) || ($x < 7 && $y >= $n - 7);
        $on = fn (int $x, int $y) => $x >= 0 && $y >= 0 && $x < $n && $y < $n && $dark[$y][$x] && ! $inEye($x, $y);

        $boxes = [];
        // Кольцо — как обводка толщиной в модуль: снаружи 2,3, внутри 1,3 (толщина ровная), точка 0,9.
        foreach ([[0, 0], [$n - 7, 0], [0, $n - 7]] as [$ex, $ey]) {
            $boxes[] = [(float) $ex, (float) $ey, 7.0, 7.0, array_fill(0, 4, 2.3)];
            $boxes[] = [$ex + 1.0, $ey + 1.0, 5.0, 5.0, array_fill(0, 4, 1.3)];
            $boxes[] = [$ex + 2.0, $ey + 2.0, 3.0, 3.0, array_fill(0, 4, .9)];
        }
        $fillets = [];
        $o = self::OUTER;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($inEye($x, $y)) {
                    continue;
                }
                if ($on($x, $y)) {
                    [$u, $r, $d, $l] = [$on($x, $y - 1), $on($x + 1, $y), $on($x, $y + 1), $on($x - 1, $y)];
                    $boxes[] = [(float) $x, (float) $y, 1.0, 1.0, [
                        ! $u && ! $l ? $o : 0.0, ! $u && ! $r ? $o : 0.0, ! $d && ! $r ? $o : 0.0, ! $d && ! $l ? $o : 0.0,
                    ]];

                    continue;
                }
                // Углы светлого модуля: лв, пв, пн, лн — смещение к соседу и направление внутрь модуля.
                foreach ([[-1, -1], [1, -1], [1, 1], [-1, 1]] as [$sx, $sy]) {
                    if ($on($x + $sx, $y) && $on($x, $y + $sy) && $on($x + $sx, $y + $sy)) {
                        $fillets[] = [$x + ($sx > 0 ? 1 : 0), $y + ($sy > 0 ? 1 : 0), -$sx, -$sy];
                    }
                }
            }
        }

        return [$n, $boxes, $fillets];
    }

    /** Прямоугольник со своими радиусами углов — подпуть SVG. */
    private static function path(float $x, float $y, float $w, float $h, array $r): string
    {
        [$a, $b, $c, $e] = $r;
        $arc = fn (float $rad, float $tx, float $ty) => $rad > 0 ? 'A'.self::num($rad).' '.self::num($rad).' 0 0 1 '.self::num($tx).' '.self::num($ty) : '';

        return 'M'.self::num($x + $a).' '.self::num($y)
            .'H'.self::num($x + $w - $b).$arc($b, $x + $w, $y + $b)
            .'V'.self::num($y + $h - $c).$arc($c, $x + $w - $c, $y + $h)
            .'H'.self::num($x + $e).$arc($e, $x, $y + $h - $e)
            .'V'.self::num($y + $a).$arc($a, $x + $a, $y).'Z';
    }

    /** Наплыв во внутреннем углу — подпуть SVG: от угла вдоль стороны ¼, дугой с серединой внутри модуля к другой стороне. */
    private static function fillet(int $cx, int $cy, int $dx, int $dy): string
    {
        $f = self::INNER;
        $sweep = $dx * $dy > 0 ? 0 : 1;

        return 'M'.$cx.' '.$cy.'H'.self::num($cx + $dx * $f)
            .'A'.$f.' '.$f.' 0 0 '.$sweep.' '.$cx.' '.self::num($cy + $dy * $f).'Z';
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    }

    /** Тот же прямоугольник на GD: залить целиком, у скруглённого угла — четверть круга цветом фигуры, вне её — фон. */
    private static function box(\GdImage $im, float $x, float $y, float $w, float $h, array $r, int $fill, int $back): void
    {
        imagefilledrectangle($im, (int) round($x), (int) round($y), (int) round($x + $w) - 1, (int) round($y + $h) - 1, $fill);
        $corners = [[$x, $y, 1, 1], [$x + $w, $y, -1, 1], [$x + $w, $y + $h, -1, -1], [$x, $y + $h, 1, -1]];
        foreach ($corners as $i => [$cx, $cy, $dx, $dy]) {
            $rad = $r[$i];
            if ($rad <= 0) {
                continue;
            }
            self::quarter($im, $cx, $cy, $dx, $dy, $rad, $fill, $back);
        }
    }

    /**
     * Угол rad × rad у точки (cx, cy), уходящий внутрь по (dx, dy): ближе rad к середине круга (угол + rad внутрь) — `$in`,
     * дальше — `$out`, на границе — смесь по доле пикселя (4×4 пробы): сглаженная дуга без рисования всей картинки крупнее.
     * Готовым штампом: угол одного вида повторяется сотни раз.
     */
    private static function quarter(\GdImage $im, float $cx, float $cy, int $dx, int $dy, float $rad, int $in, int $out): void
    {
        static $stamps = [];
        $w = (int) ceil($rad - 1e-9);
        if ($w < 1) {
            return;
        }
        $key = "$rad|$dx|$dy|$in|$out";
        if (! isset($stamps[$key])) {
            $stamp = imagecreatetruecolor($w, $w);
            // Угол и середина круга — в координатах штампа; дальше rad от угла по любой оси — уже тело фигуры (`$in`).
            $ax = $dx > 0 ? 0 : $w;
            $ay = $dy > 0 ? 0 : $w;
            $ox = $ax + $dx * $rad;
            $oy = $ay + $dy * $rad;
            $r2 = $rad * $rad;
            $mix = fn (int $a, int $b, float $t) => (int) round($a + ($b - $a) * $t);
            for ($y = 0; $y < $w; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $hit = 0;
                    for ($j = 0; $j < 4; $j++) {
                        $py = $y + ($j + .5) / 4;
                        for ($i = 0; $i < 4; $i++) {
                            $px = $x + ($i + .5) / 4;
                            $inside = abs($px - $ax) > $rad || abs($py - $ay) > $rad || ($px - $ox) ** 2 + ($py - $oy) ** 2 <= $r2;
                            $hit += $inside ? 1 : 0;
                        }
                    }
                    $t = $hit / 16;
                    $c = 0;
                    foreach ([16, 8, 0] as $sh) {
                        $c |= $mix(($out >> $sh) & 255, ($in >> $sh) & 255, $t) << $sh;
                    }
                    imagesetpixel($stamp, $x, $y, $c);
                }
            }
            $stamps[$key] = $stamp;
        }
        imagecopy($im, $stamps[$key], (int) round($dx > 0 ? $cx : $cx - $w), (int) round($dy > 0 ? $cy : $cy - $w), 0, 0, $w, $w);
    }
}
