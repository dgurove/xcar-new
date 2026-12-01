<?php

namespace App\Mail;

use App\Users\User;

/**
 * Подпись письма — одна дверь (30.11.2026, владелец: «все письма должны идти с подписью, как в нормальных почтовых клиентах»;
 * до того она была вписана текстом в часть шаблонов). Шаблоны подписи не содержат: её дописывает `Composer::create`, в окне
 * письма — галочкой «Подпись» (по умолчанию стоит). Вид (30.11.2026, владелец: телефон, почту, сайт и «XCAR | должность»
 * убрать, логотип квадратный): «С уважением,», имя жирным фирменным зелёным, квадратный знак XCAR ссылкой на b2b.xcar.ru (до 01.12.2026 — partner.xcar.ru, старые ссылки уводит 301).
 * CRM — всегда Андрей Кузнецов (владелец), парковка — тот, кто отправил. Логотип — частью письма по Content-ID
 * (`Sender::build`), у нас в ленте — картинкой с сайта (`BodyRenderer`).
 */
final class Signoff
{
    public const LOGO_CID = 'sign-logo@xcar.ru';

    /** Квадратный знак XCAR (значок приложения сайта), 128 px — вдвое для экранов Retina, в письме 64. */
    public const LOGO = '/images/xcar-mail-square.png';

    public const SITE = 'b2b.xcar.ru';

    private const GREEN = '#97bf0d';

    private const CRM_NAME = 'Андрей Кузнецов';

    public static function name(Account $account, ?User $by = null): ?string
    {
        $name = $account->scope === Scope::Park ? ($by ?? auth()->user())?->name : self::CRM_NAME;

        return $name ? trim($name) : null;
    }

    /** @param  string|null  $logo  адрес картинки вместо cid — для показа в окне письма */
    public static function html(Account $account, ?User $by = null, ?string $logo = null): string
    {
        $name = self::name($account, $by);
        $src = $logo ?? 'cid:'.self::LOGO_CID;

        // Пустая строка над подписью — строкой, а не отступом: в текстовой части письма отступа нет. Превью окна — без неё.
        // Цвет текста не задан — берётся почтовика (тёмная тема).
        return ($logo ? '' : '<div><br></div>')
            .'<div class="signature" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.45">'
            .'<div>С уважением,</div>'
            .($name ? '<div><span style="color:'.self::GREEN.';font-weight:700">'.e($name).'</span></div>' : '')
            .'<div style="margin-top:10px"><a href="https://'.self::SITE.'"><img src="'.e($src).'" alt="XCAR" width="64" height="64" style="display:block;width:64px;height:64px;border:0"></a></div>'
            .'</div>';
    }

    public static function text(Account $account, ?User $by = null): string
    {
        return implode("\n", array_filter(['С уважением,', self::name($account, $by)]));
    }
}
