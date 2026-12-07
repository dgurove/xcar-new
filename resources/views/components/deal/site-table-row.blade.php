{{-- Строка таблицы «Сделок» сайта (18.11.2026, владелец: «сделки и гараж — по умолчанию вид табличный», как в CRM). Одна линия:
     значок типа ТС и название; «Что сейчас» — один факт (правило строк CRM, 17.11.2026): дело менеджера его словами зелёным,
     просрочено — оно же красным, без слова «просрочено»; чужой ход — этап серым (кого ждём, говорит раздел); срок — числом
     своим столбцом (сколько осталось, просрочено или ждём); справа сумма. На телефоне: название с суммой концом строки, под
     ним факт со сроком. Кнопки дела в строке нет (18.11.2026, владелец: «убери кнопки эти зелёные, статуса достаточно — будут
     нажимать и внутри уже работать»): отвечают на странице сделки, там шаг со своими кнопками.
     Админу — чья сделка, строка ведёт в CRM: там он её ведёт. Гаражная — словом «гараж» у названия, ведёт в машину гаража.
     Столбцы — `Cabinet\DealController::table`; `task` — `Deal::managerTask()`, посчитан контроллером один раз. --}}
@props(['deal', 'table', 'task' => null, 'turn' => null, 'staff' => false, 'inGarage' => false, 'freeze' => null])
@php
    use App\Support\Ago; use App\Support\Money; use App\Users\Wording;
    $offer = $deal->offer;
    $position = $offer->position();
    $garage = $deal->isGarage();
    $href = $staff ? $deal->crmUrl() : ($garage ? $deal->href() : '/deals/'.$deal->id);
    // Покупателю с гаражом — цена продажи, а не закупочная (26.11.2026: `cost` гаражной сделки — закуп, ему не видно нигде).
    // Единый счёт ПРАЙМ — без закупочной (07.12.2026, `Deal::managerListPrice`).
    $amount = ($p = $deal->forGarageBuyer() ? $deal->amount : $deal->managerListPrice()) !== null ? Money::rub((int) $p) : '';
    $req = $deal->openRequirement;
    $paidUp = $req && $position?->stage->isPayStep() && $deal->fullyPaid();
    $late = $task ? (bool) $task['due']?->isPast() : false;
    // Менеджеру — чей ход его глазами (`Offers\Turn`, 18.11.2026, владелец: «им должно быть всё равно, что мы там внутри делаем»):
    // его дело зелёным (вышел срок — красным) и сколько осталось, наш ход — «На согласовании» / «В обработке» и сколько идёт;
    // гаражная в «В гараже» — этап машины. Имён этапов маршрута менеджеру нет.
    $car = ! $staff && $inGarage ? $deal->garageCar : null;
    // Что сейчас — словом и цветом.
    [$fact, $tone] = match (true) {
        // Из-за неё заморожен аккаунт (01.12.2026): что сделать — красным.
        $freeze !== null => [\App\Offers\Debts\Freezes::checking($freeze) ? 'Оплата на проверке' : Wording::mine($freeze->task), 'text-danger'],
        $deal->declinedBySupplier() => ['Поставщик отказал в продаже', 'text-danger'],
        $car !== null => [$car->state->label(), 'text-ink-muted'],
        // Наш ход в своём разделе — слово говорит заголовок группы, в строке только сколько идёт (без дубля).
        ! $staff && $turn !== null && ! $turn->mine => ['', 'text-ink-muted'],
        $task !== null => [$turn?->mine ? $turn->title : Wording::mine($task['title']), $late ? 'text-danger' : 'text-accent-text'],
        $paidUp => ['Оплата получена', 'text-ink-muted'],
        $position !== null => [Wording::mine($position->stage->block?->name ?? $position->stage->name), 'text-ink-muted'],
        default => ['Идёт работа', 'text-ink-muted'],
    };
    // Срок числом: у дела — сколько осталось (вышел — сколько просрочено, красным), у чужого хода — сколько ждём. Числа —
    // готовым текстом, без таймера на строку: шаг у них — час, а два контроллера на каждую из сотни строк возврат в раздел
    // из снимка делали вдвое дольше (сторож `nav-audit`: 474 мс); список и так перечитывается при возврате и по событию.
    $term = match (true) {
        $freeze !== null && ($freeze->waiting_since ?? $freeze->frozen_at) => '<span class="nums whitespace-nowrap text-danger" title="Ждём">ждём '.e(Ago::since($freeze->waiting_since ?? $freeze->frozen_at, hours: true)).'</span>',
        $task !== null && $late => '<span class="nums whitespace-nowrap text-danger" title="Просрочено на">'.e(Ago::since($task['due'], hours: true)).'</span>',
        $task !== null && $task['due'] !== null => '<span class="nums whitespace-nowrap text-ink-muted" title="Осталось">'.e(Ago::left($task['due'], '')).'</span>',
        $car !== null => '',
        ! $staff && $turn !== null && ! $turn->mine => $turn->since ? '<span class="nums whitespace-nowrap text-ink-muted">'.e(Ago::since($turn->since, hours: true)).'</span>' : '',
        $task === null && ! $paidUp && $position?->block_entered_at !== null => '<span class="nums whitespace-nowrap text-ink-muted" title="На этапе">'.e(Ago::since($position->block_entered_at, hours: true)).'</span>',
        default => '',
    };
@endphp
<tr id="deal-{{ $deal->id }}" data-detail-key="{{ $deal->id }}" data-search-row>
    @foreach ($table->columns as $key => $col)
        @switch($key)
        @case('title')
    <td class="{{ $col->classes() }}{{ $freeze ? ' stripe' : '' }}" @if ($freeze) style="--stripe: var(--color-danger)" @endif>
        <a href="{{ $href }}" class="row-link" @if ($staff) data-turbo="false" @endif><span class="cell-title"><x-ui.cat-icon :category="$offer->category()"/><span class="cell-name">{{ $offer->title() }}@if ($year = $offer->carRecord()->year)<span class="cell-year"> {{ $year }}</span>@endif</span>@if ($garage && ! $inGarage)<span class="ms-1.5 whitespace-nowrap text-sm text-ink-muted">гараж</span>@endif<span class="line-end sm:hidden">{{ $amount }}</span></span></a>
        <span class="cell-sub cell-sub--wrap sm:hidden"><span class="{{ $tone }}">{{ $fact }}</span>@if ($term !== '')<span class="line-end">{!! $term !!}</span>@endif{{ "" }}@if ($staff && $deal->buyer)<span class="md:hidden">{{ $deal->buyer->shortName() }}</span>@endif</span>
    </td>
        @break
        @case('state')
    <td class="{{ $col->classes() }}"><span class="{{ $tone }} whitespace-normal">{{ $fact }}</span></td>
        @break
        @case('manager')
    <td class="{{ $col->classes() }}"><x-cell.person :user="$deal->buyer" from="lg"/></td>
        @break
        @case('amount')
    <td class="{{ $col->classes() }}">{{ $amount }}</td>
        @break
        @case('term')
    <td class="{{ $col->classes() }}">{!! $term !!}</td>
        @break
        @endswitch
    @endforeach
</tr>
