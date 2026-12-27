{{-- Стили листа счёта и акта об оказании услуг (`billing.docs.invoice`, `billing.docs.fee-act`). Вход: $pdf, $fonts. --}}
        @if ($pdf)
        @font-face { font-family: "Onest"; font-weight: 400; src: url("file://{{ $fonts }}/Onest-Regular.ttf"); }
        @font-face { font-family: "Onest"; font-weight: 500; src: url("file://{{ $fonts }}/Onest-Medium.ttf"); }
        @font-face { font-family: "Onest"; font-weight: 600; src: url("file://{{ $fonts }}/Onest-SemiBold.ttf"); }
        @font-face { font-family: "Onest"; font-weight: 700; src: url("file://{{ $fonts }}/Onest-SemiBold.ttf"); }
        @page { size: A4; margin: 14mm 14mm 14mm 18mm; }
        body { margin: 0; }
        /* dompdf ставит строку Onest ниже середины ячейки (19.11.2026, владелец: «всё по вертикали ниже центра») — поднимаем
           текст на 0,5 мм: сверху меньше, снизу больше на столько же. Браузер центрирует сам. */
        .bank td { padding-top: .4mm !important; padding-bottom: 1.4mm !important; }
        .items th { padding-top: .7mm !important; padding-bottom: 1.7mm !important; }
        .items td { padding-top: 1.1mm !important; padding-bottom: 2.1mm !important; }
        @else
        @font-face { font-family: "Onest"; font-weight: 100 900; font-display: swap; src: url("/fonts/onest-var.woff2") format("woff2"); }
        body { margin: 0 auto; padding: 14mm 14mm 14mm 18mm; max-width: 210mm; box-sizing: border-box; background: #fff; }
        @endif
        body { font-family: "Onest", -apple-system, sans-serif; font-size: 9pt; line-height: 1.2; color: #1d1d1b; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; text-align: left; font-weight: 400; padding: 0; }
        b { font-weight: 600; }
        .muted { color: #808080; }
        .r { text-align: right; white-space: nowrap; }
        .logo { height: 7mm; width: auto; display: block; margin-bottom: 4mm; }
        .bank td { border: 1px solid #d0d0d0; padding: .9mm 2mm; }
        .bank .k { width: 21mm; white-space: nowrap; }
        .bank .v { width: 44mm; }
        .bank small { display: block; font-size: 7.5pt; line-height: 1.1; color: #808080; margin-top: .2mm; }
        .qr { width: 34mm; padding-left: 4mm; }
        .qr img { width: 34mm; height: 34mm; display: block; }
        h1 { font-size: 14pt; font-weight: 500; margin: 6mm 0 0; padding-bottom: 2.5mm; border-bottom: 1.5px solid #1d1d1b; }
        .parties { margin-top: 3mm; }
        .parties td { padding: .8mm 0; }
        .parties td.l { width: 28mm; color: #808080; }
        .items { margin-top: 5mm; }
        .items th { font-size: 7.5pt; color: #808080; padding: 1.2mm 2mm; border-top: 1px solid #d0d0d0; border-bottom: 1px solid #d0d0d0; }
        .items td { padding: 1.6mm 2mm; border-bottom: 1px solid #d0d0d0; }
        .items .n { width: 7mm; }
        .total { margin-top: 3mm; }
        .total td { padding: .4mm 0; text-align: right; }
        .total td.s { width: 38mm; white-space: nowrap; }
        .total .main td { font-weight: 600; }
        .words { margin-top: 3mm; }
        .terms { margin: 3mm 0 0; padding: 0 0 4mm 4.5mm; border-bottom: 1.5px solid #1d1d1b; }
        .terms li { padding-left: .5mm; }
        .sign { margin-top: 10mm; width: auto; }
        .sign td { vertical-align: bottom; padding-right: 3mm; }
        .sign .line { width: 55mm; border-bottom: 1px solid #1d1d1b; height: 6mm; }
        .print { position: fixed; top: 12px; right: 12px; }
        @media print { .print { display: none; } body { padding: 0; } }
