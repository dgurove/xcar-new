{{-- QR-код письмом — в одном виде со страницей (21.12.2026, владелец: «почему разнобой?»): обложка — фото ТС со знаком и
     названием, собранная картинкой (`PassCover`, по Content-ID: текст поверх картинки почтовики не показывают); билет — день
     словами крупно и «Изменить» справа (анкета `?edit=1`), «Собственник», «Водитель» / «Покупатель», перфорация, QR, под QR
     состояние только у покупателя; ниже — серая подсказка и тот же список, что на странице: адрес как в картах и «Маршрут в
     картах» строкой (открывает страницу QR-кода сразу с выбором приложения, `?maps=1`). «Скопировать» в письме не сделать:
     адрес — текстом. Вёрстка — таблицами и стилями в атрибутах: так её одинаково рисуют Gmail, Mail.ru, Яндекс и Outlook.
     `ready` — страховая подтвердила покупателя. --}}
@php
    $v = $pass->vehicle;
    $yard = $v->destination();
    $intake = $pass->isIntake();
    $ink = '#000000'; $muted = '#8a8a8e'; $lime = '#97bf0d'; $limeText = '#669709'; $line = '#e5e5ea'; $urgent = '#ff8800'; $ground = '#f2f2f7';
    $font = "font-family:Onest,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;";
    [$status, $tone] = ($ready ?? false) ? ['Можно забирать', 'open'] : $pass->status();
    $day = $pass->dayWords();
    $people = $intake
        ? array_values(array_filter([['Собственник', $pass->shortName()], $pass->driver_name ? ['Водитель', \App\Park\Pass::shorten($pass->driver_name)] : null]))
        : [['Покупатель', $pass->shortName()]];
    // Подсказка — та же, что на странице (`site/pickup/pass`).
    $tip = $intake ? 'QR-код нужно показать сотруднику стоянки на въезде'
        : (! ($ready ?? false) && ! $pass->isConfirmed() ? 'QR-код заработает после подтверждения страховой, об этом придёт письмо' : 'QR-код нужно показать сотруднику стоянки');
    $edit = $pass->isLive() && ! $pass->isDeal() ? $pageUrl.'?edit=1' : null;
@endphp
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $intake ? 'QR-код для въезда на стоянку' : 'QR-код для получения ТС' }}</title>
</head>
<body style="margin:0;padding:0;background:{{ $ground }};">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $v->titleWithYear() }}{{ $day ? ', '.$day : '' }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:{{ $ground }};">
<tr><td align="center" style="padding:24px 12px;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:440px;">
        @if (! isset($cid['cover']))
            <tr><td align="center" style="padding:0 0 18px 0;"><img src="cid:{{ $cid['logo'] }}" width="104" height="26" alt="XCAR" style="display:block;border:0;width:104px;height:26px;"></td></tr>
            <tr><td style="padding:0 4px 14px 4px;{{ $font }}font-size:24px;line-height:29px;font-weight:600;color:{{ $ink }};">{{ $v->titleWithYear() }}</td></tr>
        @else
            <tr><td style="padding:0 0 16px 0;"><img src="cid:{{ $cid['cover'] }}" width="440" alt="{{ $v->titleWithYear() }}" style="display:block;border:0;width:100%;height:auto;border-radius:24px;"></td></tr>
        @endif
        <tr><td>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#ffffff;border-radius:24px;">
                @if ($day)
                    <tr><td style="padding:18px 16px 4px 20px;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
                            <td style="{{ $font }}font-size:20px;line-height:26px;font-weight:600;color:{{ $ink }};">{{ $day }}</td>
                            @if ($edit)<td align="right" style="white-space:nowrap;"><a href="{{ $edit }}" style="display:inline-block;{{ $font }}font-size:15px;line-height:20px;color:{{ $ink }};text-decoration:none;padding:8px 16px;border-radius:20px;border:1px solid {{ $line }};">Изменить</a></td>@endif
                        </tr></table>
                    </td></tr>
                @endif
                <tr><td style="padding:6px 20px 18px 20px;">
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                        @foreach ($people as [$label, $value])
                            <tr>
                                <td style="padding:3px 0;{{ $font }}font-size:17px;line-height:22px;color:{{ $muted }};">{{ $label }}</td>
                                <td align="right" style="padding:3px 0;{{ $font }}font-size:17px;line-height:22px;color:{{ $ink }};">{{ $value }}</td>
                            </tr>
                        @endforeach
                    </table>
                </td></tr>
                <tr><td style="padding:0 24px;"><div style="border-top:2px dashed {{ $line }};height:0;line-height:0;font-size:0;">&nbsp;</div></td></tr>
                <tr><td align="center" style="padding:22px 16px {{ $intake ? '24px' : '6px' }} 16px;">
                    <img src="cid:{{ $cid['qr'] }}" width="232" height="232" alt="QR-код" style="display:block;border:0;width:232px;height:232px;">
                </td></tr>
                @unless ($intake)
                    <tr><td align="center" style="padding:10px 16px 22px 16px;{{ $font }}font-size:17px;line-height:22px;font-weight:600;color:{{ $tone === 'urgent' ? $urgent : $limeText }};">{{ $status }}</td></tr>
                @endunless
            </table>
        </td></tr>
        <tr><td style="padding:12px 16px 0 16px;{{ $font }}font-size:15px;line-height:20px;color:{{ $muted }};">{{ $tip }}</td></tr>
        @if ($yard)
            <tr><td style="padding:16px 0 0 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#ffffff;border-radius:24px;">
                    <tr><td colspan="3" style="padding:15px 16px;border-bottom:1px solid {{ $line }};{{ $font }}font-size:17px;line-height:22px;color:{{ $ink }};">{{ $yard->fullAddress() }}</td></tr>
                    <tr>
                        <td width="40" style="padding:14px 0 14px 14px;"><a href="{{ $pageUrl }}?maps=1"><img src="cid:{{ $cid['place'] }}" width="24" height="24" alt="" style="display:block;border:0;width:24px;height:24px;"></a></td>
                        <td style="padding:14px 8px;{{ $font }}font-size:17px;line-height:22px;"><a href="{{ $pageUrl }}?maps=1" style="color:{{ $ink }};text-decoration:none;">Маршрут в картах</a></td>
                        <td width="32" align="right" style="padding:14px 14px 14px 0;"><a href="{{ $pageUrl }}?maps=1"><img src="cid:{{ $cid['next'] }}" width="16" height="16" alt="" style="display:block;border:0;width:16px;height:16px;"></a></td>
                    </tr>
                </table>
            </td></tr>
        @endif
        <tr><td align="center" style="padding:24px 12px 0 12px;{{ $font }}font-size:12px;line-height:18px;color:#a7a7a7;">Письмо отправлено автоматически, отвечать на него не нужно</td></tr>
    </table>
</td></tr>
</table>
</body>
</html>
