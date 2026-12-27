{{-- Счёт файлом — строкой списка под строкой счёта на странице сделки менеджера (15.11.2026, владелец: «счёт должен быть не
     страницей, а кнопкой „Скачать PDF“»; выбрал вид «файлом, как документ», тот же, что у счёта в «Деньгах» CRM): значок PDF с
     весом, «Счёт № 184 от 13.11», нажатие — PDF в шторке документов, справа — «Скачать» (на ПК файлом, на телефоне — системный
     лист, `file_controller`). Нет файла или счёт аннулирован — не рисуется. --}}
@props(['invoice', 'url'])
{{-- PDF рисуется при открытии из текущих данных (17.11.2026, `InvoicePdf`): веса до открытия нет. --}}
@if ($invoice->hasPdf() && $invoice->state !== \App\Billing\InvoiceState::Void)
    {{-- Строкой документа сделки (`x-deal.doc-row`, 05.12.2026: была её копия руками). --}}
    <x-deal.doc-row :href="$url" :title="($invoice->isFeeContract() ? 'Счёт-договор ' : 'Счёт ').$invoice->label()" :date="$invoice->isFeeContract() ? null : \App\Support\Ago::day($invoice->issued_at)" name="schet.pdf" :file="'Счёт '.$invoice->label().'.pdf'" {{ $attributes }}/>
@endif
