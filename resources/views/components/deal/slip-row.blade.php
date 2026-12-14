{{-- Документ об оплате заявки строкой файла (04.12.2026, владелец: «прикладывание и удаление, как договор»): нажатие открывает, «⋯» —
     «Приложить ещё» (тот же документ одним PDF; выбор файлов скрытого `x-deal.slip-attach` через `<label for>` — кнопкой в ряд с
     «Поступила» на телефоне не влезало) и «Убрать» красным с «Вы уверены?» (`PaymentSlipController::destroy`), пока заявку не
     проверили и смотрит сотрудник; иначе — просто файл. `href` — адрес файла, `prefix` — своё имя, когда та же заявка ещё раз на странице. --}}
@props(['payment', 'href', 'prefix' => '', 'note' => null, 'noteTone' => 'muted'])
@php
    $file = $payment->slip();
    $remove = $file && auth()->user()?->canEditDeals() && \App\Billing\Actions\AttachPaymentSlip::open($payment);
    $key = $prefix.'slip-'.$payment->id.'-'.substr(md5($href), 0, 4);
    $text = 'Документ об оплате уберётся'.($payment->invoice?->seller === \App\Billing\Seller::Ros ? ', и оплату будет нечем проверить, пока не приложат снова' : '');
@endphp
@if ($file)
    <x-ui.file name="Документ об оплате" :mime="$file->mime_type" :bytes="$file->size" :size="\App\Support\Ago::at($file->created_at, true, words: false)" :href="$href" :note="$note" :note-tone="$noteTone" {{ $attributes }}>
        @if ($remove)
            <x-ui.more :id="$key.'-more'" label="Действия с файлом" class="more-pill--bare">
                <label for="{{ $key }}-pick" class="menu-item w-full cursor-pointer" role="menuitem"><x-ui.icon name="attach" class="size-5"/>Приложить ещё</label>
                <form method="post" action="/work/payments/{{ $payment->id }}/slip" @foreach (\App\Offers\Warnings::attrs($text, 'Да, убрать', danger: true) as $k => $v) @if ($v !== null) {{ $k }}="{{ $v }}" @endif @endforeach>@csrf @method('delete')
                    <button class="menu-item w-full text-danger" role="menuitem"><x-ui.icon name="delete" class="size-5"/>Убрать</button>
                </form>
            </x-ui.more>
        @endif
    </x-ui.file>
    @if ($remove)<x-deal.slip-attach :invoice="$payment->invoice" :payment="$payment" :prefix="$key.'-'" :input-id="$key.'-pick'" button="sr-only"/>@endif
@endif
