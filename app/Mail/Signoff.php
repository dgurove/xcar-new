<?php

namespace App\Mail;

use App\Users\User;

/**
 * Подпись письма — одна дверь (30.11.2026, владелец: «все письма должны идти с подписью, как в нормальных почтовых клиентах»;
 * до того она была вписана текстом в часть шаблонов). Шаблоны подписи не содержат: её дописывает `Composer::create`, в окне
 * письма — галочкой «Подпись» (по умолчанию стоит). CRM — всегда Андрей Кузнецов, генеральный директор (владелец); парковка —
 * тот, кто отправил, «Оператор». Имя, XCAR и почта — жирным фирменным зелёным; логотип — частью письма по Content-ID
 * (`Sender::build`), у нас в ленте — картинкой с сайта (`BodyRenderer`).
 */
final class Signoff
{
    public const LOGO_CID = 'sign-logo@xcar.ru';

    public const PHONE = '+7 495 669-11-11';

    public const SITE = 'partner.xcar.ru';

    private const GREEN = '#97bf0d';

    /** Тёмно-зелёный строки сайта и чуть темнее — ссылки: на белом и на тёмном фоне контраст не ниже ~3,5. Цвет текста подписи не задан — берётся почтовика (тёмная тема). */
    private const SITE_GREEN = '#669709';

    private const LINK_GREEN = '#5e8a09';

    private const CRM_NAME = 'Андрей Кузнецов';

    /** @return array{name: ?string, title: string, email: string} */
    public static function parts(Account $account, ?User $by = null): array
    {
        $park = $account->scope === Scope::Park;
        $name = $park ? ($by ?? auth()->user())?->name : self::CRM_NAME;

        return [
            'name' => $name ? trim($name) : null,
            'title' => $park ? 'Оператор' : 'Генеральный директор',
            'email' => mb_strtolower((string) $account->email),
        ];
    }

    /** @param  string|null  $logo  адрес картинки вместо cid — для показа в окне письма */
    public static function html(Account $account, ?User $by = null, ?string $logo = null): string
    {
        $p = self::parts($account, $by);
        $green = 'color:'.self::GREEN.';font-weight:700';
        $line = fn (string $html) => '<div>'.$html.'</div>';
        $site = 'https://'.self::SITE;
        $src = $logo ?? 'cid:'.self::LOGO_CID;

        // Пустая строка над подписью — строкой, а не отступом: в текстовой части письма отступа нет. Превью окна — без неё.
        return ($logo ? '' : '<div><br></div>')
            .'<div class="signature" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.45">'
            .$line('С уважением,')
            .($p['name'] ? $line('<span style="'.$green.'">'.e($p['name']).'</span>') : '')
            .$line('<span style="'.$green.'">XCAR</span> | '.e($p['title']))
            .$line('Тел: <a href="tel:'.preg_replace('/[^\d+]/', '', self::PHONE).'" style="color:inherit;text-decoration:none">'.e(self::PHONE).'</a> | '
                .'<a href="mailto:'.e($p['email']).'" style="'.$green.';text-decoration:none">'.e($p['email']).'</a>')
            .'<div><br></div>'
            // Строка сайта — курсивом тёмно-зелёным, ссылка подчёркнута и темнее; оба тона читаются и на тёмном фоне почтовика (30.11.2026, владелец).
            .'<div style="font-style:italic;color:'.self::SITE_GREEN.'">Наш сайт для партнеров — <a href="'.$site.'" style="color:'.self::LINK_GREEN.';text-decoration:underline">'.self::SITE.'</a></div>'
            // Логотип — на белой подложке шире себя: «[XCAR      ]» (владелец), на тёмной теме письма не теряется.
            .'<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:10px;border-collapse:separate"><tr>'
            .'<td width="260" style="width:260px;background:#ffffff;border-radius:6px;padding:8px 12px">'
            .'<a href="'.$site.'"><img src="'.e($src).'" alt="XCAR" width="120" height="30" style="display:block;width:120px;height:30px;border:0"></a>'
            .'</td></tr></table>'
            .'</div>';
    }

    public static function text(Account $account, ?User $by = null): string
    {
        $p = self::parts($account, $by);

        return implode("\n", array_filter([
            'С уважением,', $p['name'], 'XCAR | '.$p['title'], 'Тел: '.self::PHONE.' | '.$p['email'], '', 'Наш сайт для партнеров — '.self::SITE,
        ], fn ($l) => $l !== null));
    }
}
