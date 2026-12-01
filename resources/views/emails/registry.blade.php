{{-- Письмо бухгалтеру с реестром за день (`Billing\Registry\SendRegistry`) — видом документа, как реестр ЮKassa
     (02.12.2026, владелец: «у них явно лучше», чем наше уведомление на `emails.layout`): белый лист 600 px по левому краю,
     знак и линия под ним, первая фраза — что и за какой день во вложении, «Сводная информация о реестре», «Платежи»
     строками в две колонки, по способам — если их больше одного, «Возвраты» всегда, нулями тоже. Таблицами и стилями в
     атрибутах: одинаково в Mail.ru, Gmail, Яндексе и Outlook. Знак — по Content-ID (`Sender::LOGO_CID`). --}}
@php
    use App\Billing\Registry\DailyRegistry;
    $money = fn ($v) => DailyRegistry::money((float) $v);
    $totals = $registry->totals();
    $all = $totals['Всего'];
    $methods = array_filter($totals, fn ($k) => $k !== 'Всего', ARRAY_FILTER_USE_KEY);
    $day = $registry->day->format('d.m.Y');
    $ink = '#1d1d1b'; $muted = '#808080'; $line = '#e6e6e6';
    $font = "font-family:Onest,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;";
    $sections = [['Платежи', [
        ['Сумма платежей', $money($all['sum'])],
        ['Количество платежей', $all['count']],
        ['Комиссия', $money($all['fee'])],
        ['Сумма за вычетом комиссии', $money($all['net'])],
    ]]];
    if (count($methods) > 1) {
        $sections[] = ['По способам оплаты', array_map(fn ($m, $t) => [$m, $t['count'].' на '.$money($t['sum']).', комиссия '.$money($t['fee'])], array_keys($methods), $methods)];
    }
    $sections[] = ['Возвраты', [
        ['Сумма возвратов', $money($registry->refunds->sum('amount'))],
        ['Количество возвратов', $registry->refunds->count()],
    ]];
@endphp
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>Реестр платежей и возвратов за {{ $day }}</title>
</head>
<body style="margin:0;padding:0;background:#ffffff;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">Платежей {{ $all['count'] }} на {{ $money($all['sum']) }}, зачислено {{ $money($all['net']) }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#ffffff;">
<tr><td align="center" style="padding:32px 20px;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;">
        <tr><td style="padding:0 0 24px 0;border-bottom:1px solid {{ $line }};">
            <img src="{{ 'cid:'.\App\Mail\Sender::LOGO_CID }}" width="112" height="28" alt="XCAR" style="display:block;border:0;width:112px;height:28px;">
        </td></tr>
        <tr><td style="padding:28px 0 0 0;{{ $font }}font-size:17px;line-height:26px;color:{{ $ink }};">
            Реестр платежей и возвратов ООО&nbsp;«ПРАЙМ» по ссылкам на оплату xcar.ru за&nbsp;{{ $day }} во&nbsp;вложении.
        </td></tr>
        <tr><td style="padding:32px 0 0 0;{{ $font }}font-size:22px;line-height:28px;font-weight:600;color:{{ $ink }};">Сводная информация о&nbsp;реестре</td></tr>
        @foreach ($sections as [$head, $rows])
            <tr><td style="padding:28px 0 4px 0;{{ $font }}font-size:17px;line-height:24px;font-weight:600;color:{{ $ink }};">{{ $head }}</td></tr>
            <tr><td>
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                    @foreach ($rows as $i => [$label, $value])
                        <tr>
                            <td valign="top" style="padding:14px 12px 14px 0;{{ $i ? 'border-top:1px solid '.$line.';' : '' }}{{ $font }}font-size:16px;line-height:22px;color:{{ $ink }};width:58%;">{{ $label }}</td>
                            <td valign="top" style="padding:14px 0;{{ $i ? 'border-top:1px solid '.$line.';' : '' }}{{ $font }}font-size:16px;line-height:22px;color:{{ $ink }};">{{ $value }}</td>
                        </tr>
                    @endforeach
                </table>
            </td></tr>
        @endforeach
        <tr><td style="padding:36px 0 0 0;border-bottom:1px solid {{ $line }};"></td></tr>
        <tr><td style="padding:20px 0 0 0;{{ $font }}font-size:13px;line-height:20px;color:{{ $muted }};">
            Строки каждого платежа и возврата в файле xlsx. Письмо отправлено автоматически.
        </td></tr>
    </table>
</td></tr>
</table>
</body>
</html>
