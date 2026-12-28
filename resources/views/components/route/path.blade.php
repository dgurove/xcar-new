{{-- Путь ветки маршрута в CRM — как таймлайн дела ТС на парковке (.steps): пройденные блоки галочкой с датой (раскрываются —
     этапы по журналу, ответы менеджера с файлами и «Вернуть на этот шаг»), текущий раскрыт — этап, чей ход и часы словами,
     просьба к менеджеру, действия: главный выход лаймовый, остальные серые, письмо вендору; срывы в тупик («Отказ
     поставщика») — в «···» с подтверждением. Впереди — серым, пока путь однозначен (Workflow\Path).
     Деньги в шаге, а не рядом: на оплате, пока счёта нет, главное действие — «Выставить счёт»; менеджер сообщил об
     оплате — его заявка тут же с «Поступило» / «Не поступила» (подтверждение само двигает путь, AdvanceOnPayment),
     и выходов «Оплата получена / не поступила» рядом нет — одно действие, а не два несвязанных. Слот — шаги после
     маршрута тем же видом (продажа гаражной машины).
     07.10.2026: поля строками (.fields), кнопка .sheet-foot.
     04.11.2026: текущий шаг — подпунктами этапов блока (`Workflow\Substeps`, вид — как у «Переоценки»), у подпункта «сейчас» —
     кто действует строкой (`x-route.who`), под ней кнопки шага.
     10.11.2026: заголовок текущего шага — сам этап («Согласие менеджера»), блок — мелкой строкой над ним; пройденное в блоке —
     строками под заголовком, ждущее в блоке — серым в конце; ждущее письмо поставщика — строкой в шаге (`x-deal.reply-line`). --}}
{{-- compact — окно машины: менеджер сделки — словом «Менеджер» (имя и телефон — в сведениях шапки окна). Путь — целиком: свёрнутый
     до текущего шага с «Весь путь» (12.11.2026) не прижился (16.11.2026, владелец: «непонятно, на каком этапе»). --}}
@props(['offer', 'position', 'compact' => false])
@php
    use App\Billing\InvoiceState;
    use App\Support\Money;
    use App\Workflow\{Actor, Path, WaitsFor};
    $n = $offer->number;
    $stage = $position->stage;
    $path = Path::for($offer, $position->track);
    // Кто решал в пройденных блоках — одним запросом на путь (`x-route.done-row`).
    $pathPeople = \App\Users\User::whereIn('id', $path->flatMap(fn ($st) => $st['left']->map(fn ($l) => $l['next']['user_id'] ?? null))->filter()->unique()->values())->get()->keyBy('id');
    // «Подтверждение принято» — не кнопка: в сделку ведёт только «Принять» у подтверждения.
    // Деньги сделки на этапах оплаты; её же ветка решает, какие кнопки видны (гараж «платим мы» — гаражные).
    $deal = $offer->deal?->isActive() ? $offer->deal : null;
    // Задачи сотрудников по машине (14.12.2026, владелец выбрал макет: блока задач над ходом нет): кто делает и сколько висит —
    // справа у текущего шага (`x-task.owner`), «Передать задачу…», «Задача сотруднику» — в «⋯» шага. Дела менеджера — строкой
    // «Ждём менеджера», вывоза — у шага «Вывоза».
    $taskStaff = auth()->user()?->canEditDeals() ?? false;
    $stepTasks = $taskStaff ? \App\Tasks\Task::openOnCar($offer->id) : collect();
    // Что сделать сейчас (22.12.2026, `Workflow\Now`): задача и шаг говорят одно — заголовком, сроком, лаймовой кнопкой. Письмо
    // поставщика — своим шагом (`x-route.reply-step`), ответ на письмо самого шага — в шаге над исходами.
    $now = $position->track === \App\Workflow\Track::Sale ? \App\Workflow\Now::of($offer) : null;
    $letterStep = $now?->separate($position) ?? false;
    $letterInside = $now?->letter() && ! $letterStep;
    $askedLetters = $taskStaff && $deal && $position->track === \App\Workflow\Track::Sale ? \App\Offers\ReplyReview::askedOf($deal) : collect();
    // Письмо о вывозе — своей строкой в блоке получения (`x-route.pickup-letter`): заголовок и срок шага — не о нём.
    $nowElse = $now && str_starts_with($now->todo, 'letter-pickup:');
    // Срок счёта поставщика вышел (`Tasks\Sources\SupplierPay`) — спросить менеджера в его чате: главная кнопка шага.
    $askPaid = $now?->todo === 'supplier-pay' && ($askChat = $offer->deal?->buyer ? \App\Chats\Chat::where('offer_id', $offer->id)->where('user_id', $offer->deal->buyer_id)->value('id') : null)
        ? '/work/chats/'.$askChat : null;
    $nowTasks = $now && ! $nowElse ? [$now->task] : [];
    // Менеджер сообщил об оплате по закрытой сделке (`Tasks\Sources\Money` `claimed`) — текущего шага у неё нет, заявка — шагом в конце.
    $lateClaim = $now?->todo === 'claimed' && ! $deal ? \App\Billing\Payment::with('invoice')->find((int) explode(':', $now->task->key)[1]) : null;
    // Письмо поставщику о вывозе (Совкомбанк, `Logistics\PickupLetters`; 24.11.2026, владелец: «вкладка кричит, что мы должны
    // поставщику отправить акт, захожу — а там ждём оплату», «пока акт не отправлен, „Получение автомобиля“ не закрыт»): дело —
    // в блоке получения пути (блок с шагом «Забрать автомобиль», `Stage::handsStep`). Пройден — он без галки, с делом; текущий
    // или впереди — дело в текущем шаге. Дорожка «Вывоз» его тогда не повторяет (`x-logistics.lane`).
    $pickupLetter = $deal && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals() ? \App\Logistics\PickupLetters::due($offer) : null;
    $receiptBlock = $pickupLetter ? ($path->first(fn ($st) => $st['block']->stages->contains(fn ($s) => $s->handsStep()))['block'] ?? null)?->id : null;
    $letterInBlock = $pickupLetter && $receiptBlock && $path->firstWhere('block.id', $receiptBlock)['state'] === Path::DONE;
    // Исход, что ведёт на согласие менеджера (Альфа), — «Спросить менеджера» (27.10.2026, владелец: «Поставщик согласовал»
    // читали как «сразу в работу», а это только вопрос менеджеру). Подпись исхода в маршруте не меняется — по ней узнают шаг.
    // Менеджера нет (гараж «Себе», 13.12.2026, `Deal::noManager`) — спрашивать некого: исход своими словами, согласие пройдёт само.
    $asks = fn ($x) => $x->actor === Actor::Staff && $x->to?->asksConsent() && ! $deal?->noManager();
    // «Поставщик просит реквизиты» — всегда этими словами (18.11.2026, владелец: «кнопка „Отправить реквизиты“ вводит в
    // заблуждение»): отправка — уже в шаге «Письмо с реквизитами», там и покупатель.
    // «Оплата получена» на «Проверке оплаты подбора» — только у принимающего оплату подбора (08.12.2026, `FeeTakers`); у остальных
    // кнопки нет, в строке — кто проверяет. Мимо неоплаченного подбора сделка не закрывается (25.12.2026, `FeeGate`).
    $feeCheck = $stage->name === \App\Billing\FeeTakers::CHECK_STAGE && \App\Billing\FeeGate::holds($deal);
    $feeBlind = $feeCheck && ! \App\Billing\FeeTakers::allows(auth()->user());
    $label = fn ($x) => $asks($x) ? 'Спросить менеджера' : $x->setRelation('from', $stage)->shownLabel($deal);
    $exits = $stage->exitsFor(Actor::Staff, $deal)->reject(fn ($x) => $x->acceptsBid() || ($feeBlind && $x->label === \App\Billing\FeeTakers::PAID_EXIT));
    // «За менеджера» (28.10.2026, владелец: «он мне уже устно подтвердил»): его ответы шага — пунктами «···», нажимает
    // админ (`RouteController::forManager`, в «Истории» — «за менеджера»).
    $forManager = $deal?->buyer_id && auth()->user()?->canEditDeals() ? $stage->exitsFor(Actor::Manager, $deal) : collect();
    // «Беру в работу» за менеджера (07.12.2026, `Offers\TakeApprovals`): админ — сразу (`direct`); модератор у менеджера с
    // `staff_takes` (Сахиб) — сразу, но с «Вы уверены?» (`warn`, `Warnings::takeFor`); остальным модераторам — шторка «Согласовать
    // с Андреем» (`ask`). Ждём согласования — кнопок «Беру в работу» за него нет, в шаге «Ждём согласования».
    $approvalOpen = $deal ? \App\Offers\TakeApprovals::open($deal) : null;
    $takeMode = $deal?->buyer_id && auth()->user()?->canEditDeals()
        ? (auth()->user()->takesForManager($deal->buyer) ? (auth()->user()->takesForWarned($deal->buyer) ? 'warn' : 'direct') : 'ask') : null;
    $takeEvent = $deal ? 'take-approval-'.$deal->id.':open' : null;
    $forManager = $approvalOpen ? $forManager->reject(fn ($x) => $x->takes()) : $forManager;
    $takeFor = $stage->asksConsent() ? $forManager->first(fn ($x) => $x->takes()) : null;
    // Имена блоков как есть: кто вывозит, видно строкой над путём («Стоит у Сергей К.» имя не склоняет).
    $blockName = fn ($block) => $block->name;
    [$breaks, $moves] = $exits->partition(fn ($x) => $x->to?->block && $x->to->block_id !== $stage->block_id && $x->to->block->isDeadEnd())->all();
    // «Новая цена продажи» (20.12.2026) — решают кнопками плашки сверху («Новая цена…», «Отказаться…»), выходов в шаге нет.
    if ($stage->name === \App\Workflow\Stage::NEW_PRICE) {
        [$breaks, $moves] = [collect(), collect()];
    }
    // Модератор ведёт сделку целиком (24.11.2026, владелец: «всё по сделке»), выставить в продажу — нет (`Outcome::publishes`),
    // тупик до сделки («Подтверждений нет») — тоже: это решение по продаже (`RouteController::exit`).
    if (! auth()->user()?->canManageCrm()) {
        $moves = $moves->reject(fn ($x) => $x->publishes())->values();
        $breaks = $deal ? $breaks : collect();
    }
    // Сделка аукциона или поставщика ждёт покупателя (01.12.2026, `SellToOutsideBuyer::open`): одна кнопка — «Указать покупателя»
    // (обычная шторка данных покупателя, сохранили — шаг сам дальше); «Покупатель не найден» не здесь — срыв: «Вернуть в продажу».
    $askDeal = $deal?->viaSupplier() && \App\Offers\Actions\SellToOutsideBuyer::isAskStage($stage);
    if ($askDeal) {
        $breaks = collect();
        $moves = $moves->filter(fn ($x) => $x->label === \App\Workflow\Presets\Sovcombank::SUPPLIER_NAMED)->values();
    }
    // Исход сотрудника «… за менеджера» (Альфа: «Договор подписан за менеджера») — тот же ответ, что «За менеджера: «Договор
    // подписан»» в «⋯» шага: второй раз не даём (19.11.2026, владелец: «не должно быть двух плашек действий»).
    $forManager = $forManager->reject(fn ($x) => $moves->contains(fn ($m) => mb_strtolower($m->label) === mb_strtolower($x->label).' за менеджера'))->values();
    // Шаг просит подписанный договор, а наш договор менеджеру не отправлен (27.11.2026, владелец: «как он может быть получен, если мы
    // его ещё не отправили»): ни «Договор получен», ни «За менеджера: Договор приложен» — в шаге сам договор (`x-deal.contract-step`),
    // «Приложить подписанный» в нём проходит шаг сам.
    $contractStep = $deal && $position->track === \App\Workflow\Track::Sale && $deal->contractStepNow();
    if ($contractStep && $deal->awaitsOurContract($stage)) {
        $moves = $moves->reject(fn ($x) => mb_stripos($x->label, 'договор') !== false)->values();
        $forManager = $forManager->reject(fn ($x) => mb_stripos($x->label, 'договор') !== false)->values();
    }
    // «Заявка отправлена» (Каркаде) — не кнопка: её жмёт само письмо заявки по всем сделкам вендора разом.
    $requestExit = $deal ? $moves->first(fn ($x) => mb_strtolower($x->label) === 'заявка отправлена') : null;
    $requests = $requestExit ? \App\Offers\Deal::awaitingRequest($offer->vendor_id)->count() : 0;
    if ($requestExit) {
        $moves = $moves->reject(fn ($x) => $x->is($requestExit));
    }
    // Переоценка в сделке — свой шаг «Переоценка» перед этапом маршрута (04.11.2026, владелец: «почему согласование с
    // поставщиком, если идёт переоценка — мы ещё ничего не приняли»): пока он не пройден, этап ждёт впереди без кнопок.
    // Этап держится и у модератора: иначе его кнопки жались мимо переоценки.
    $repricing = $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals() ? \App\Offers\RepriceFlow::for($offer) : null;
    // С 07.12.2026 решения шага и у модератора (владелец по 653253/2026: «модераторам тоже, с дисклеймером»; `x-offer.reprice`).
    $reflow = $repricing;
    // Доп. просьба поставщику держит ход сделки (18.11.2026, `Offers\ExtraAsk`): свой шаг на месте этапа, этап ждёт следом без кнопок.
    $extra = $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals() ? \App\Offers\ExtraAsk::holding($deal) : null;
    // Ответы — только идущей сделки (06.11.2026, владелец: Макаров «передумал» в сделке № 83, машину отдали Трофимову, а в шаге
    // его сделки № 307 висело «Менеджер ответил «Я передумал»» — начальник решил, что передумал и Трофимов). Прежние сделки —
    // в «Истории» с именем.
    $requirements = $deal ? $deal->requirements()->with(['media', 'stage'])->get() : collect();
    // Кто отвечал — по имени, и за него («(за него …)») — одним запросом на путь, а не на каждый ответ.
    $answeredBy = \App\Users\User::whereIn('id', $requirements->flatMap(fn ($r) => [$r->user_id, $r->answer['by'] ?? null])->filter()->unique())->get()->keyBy('id');
    $answerer = fn ($r) => $answeredBy->get($r->user_id)?->shortName() ?? 'Менеджер';
    $menu = 'route-more-'.$position->id;
    $invoices = $deal ? $deal->shownInvoices()->reject(fn ($i) => $i->isOwed() || $i->state === InvoiceState::Void) : collect();
    // Этап оплаты без счёта — ход наш (`Position::awaitsInvoice`): «Выставить счёт» первой кнопкой.
    $wantsInvoice = $deal && $position->awaitsInvoice();
    $paidExit = fn ($x) => preg_match('/^оплата (получена|не поступила)/u', mb_strtolower($x->label)) === 1;
    // «Поступило / Не поступила» по сообщению менеджера — только где оплату проверяем мы. На «Подтверждении оплаты» страховой
    // (ждём поставщика) — нет (16.11.2026, владелец: «мы этого не знаем: сначала платёжку отправляем в Альфу, они отвечают,
    // что оплачено»): там «Отправить страховой», после письма — её ответ кнопками шага.
    $claims = $moves->contains($paidExit) && $stage->waits_for !== WaitsFor::Supplier && auth()->user()?->canEditDeals() ? $invoices->flatMap(fn ($i) => $i->claims->map(fn ($p) => [$i, $p])) : collect();
    // Заявка менеджера об оплате — «Поступила / Не поступила» у неё, кнопок шага тогда нет. Заявку проверяем не мы (ПРАЙМ ждёт
    // выписку, у Р.О.С. нет документа, `Payment::staffChecks`) — исходы шага остаются.
    if ($claims->contains(fn ($c) => $c[1]->staffChecks())) {
        $moves = $moves->reject($paidExit);
    }
    // «Деньги пришли» в шаге больше нет (16.11.2026, владелец: «непонятно, зачем кнопка, что она делает»; на «Оплате счёта»
    // страховой она отмечала наш счёт подбора, а шаг — про оплату поставщику): отметка нашей оплаты — строкой «Деньги пришли?»
    // под счётом в блоке «ООО «ПРАЙМ»» «Продажи» (`x-deal.money`); оплата по-прежнему сама проходит шаг (`AdvanceOnPayment`).
    $payNow = collect();
    // Шаг нашей оплаты поставщику (`Stage::paysOut`) без кнопки «Поставщику оплачено» (03.12.2026, владелец: «оплата поставщику не
    // вручную проставляется, а автоматически из выписки Сбера»): выписка ставит `supplier_paid_at` и проходит шаг сама
    // (`AdvanceOnPayment`, `SetDealDate::passPaid`); не узнала платёж — дата «Оплачено» во «Все сделки». Срывы — в «⋯», как были.
    if ($deal && $stage->paysOut()) {
        $moves = collect();
    }
    // Менеджер сообщил об оплате, проверяем мы (07.12.2026, `Offers\PaymentCheck`, владелец выбрал вариант Б): шаг — «Проверить оплату»
    // с заявкой, документом и «Поступила / Не поступила» (`x-route.payment-check`); исходов шага, счетов и города чипами тогда нет.
    $checking = $deal && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals() ? \App\Offers\PaymentCheck::of($deal) : null;
    if ($checking) {
        $moves = collect();
    }
    // Выдана с нашей парковки, а поставщику никто не платил (28.12.2026, `Offers\ParkHanded`): шаг говорит это первым, исходы остаются.
    $handed = $deal?->isActive() && ! $checking && auth()->user()?->canEditDeals() ? $position->handedUnpaid() : null;
    // Гаражная ещё не продана, а шаг уже «Проверка оплаты» (22.12.2026) — проверять нечего (`Position::todo`), кнопок нет.
    $unsold = $deal && $stage->isOurPayCheck() && $deal->sellsFromGarage($stage);
    if ($unsold) {
        $moves = collect();
    }
    // Поставщику ещё не писали (24.12.2026, `SupplierLetters::contacted`, сервер держит то же — `TakeExit`): сначала письмо или «сообщили
    // сами», исходы шага — после. Доп. запрос до согласия (`needsPrecheck`) — тоже письмо, он остаётся.
    $uncontacted = $position->track === \App\Workflow\Track::Sale && $moves->contains(fn ($x) => $x->setRelation('from', $stage)->needsSupplierContact())
        && ! \App\Offers\SupplierLetters::contacted($offer);
    if ($uncontacted) {
        $moves = $moves->reject(fn ($x) => $x->needsSupplierContact() && ! ($asks($x) && $deal?->needsPrecheck($stage)))->values();
    }
    $byHand = in_array($position->letterStatus(), ['unsent', 'failed', 'bounced'], true);
    // Менеджер согласился на нашу цену (`Tasks\Sources\AgreedBids`) — главное дело шага «Принять…» его подтверждения.
    $agreedBid = $now?->todo === 'accept_agreed' && auth()->user()?->canManageCrm() ? $offer->activeBids->first(fn ($b) => $b->agreed()) : null;
    // На «Забрать автомобиль» исполнителя ещё нет (22.12.2026, владелец: всё нужное — в шаге): главное — назначить, той же шторкой
    // дорожки «Вывоз»; «Менеджер забрал» — серой следом.
    // Открыли из стопки вывоза — дорожка «Вывоз» стоит первой (`admin.offers.lanes`), кнопка — в ней.
    $laneFirst = $compact && in_array(request('open'), ['pickup_assign', 'cdek'], true);
    $noTrip = $deal && $stage->handsStep() && auth()->user()?->canEditDeals() && ($trip = $offer->pickup()) && $trip->state === \App\Logistics\TransportState::New && ! $trip->undecided ? $trip : null;
    $assign = $laneFirst ? null : $noTrip;
    $assign && request()->attributes->set('assign-lead', true);
    // «Назначить вознаграждение» — делом в ходе сделки (03.12.2026, владелец: «в ходе сделки у админа должно быть „Назначить
    // вознаграждение“, а не оплата поставщику»): сделка во вкладке вознаграждения (`DealTabs::rewardIds`: цена есть или деньги
    // пришли), правит деньги — кнопка шторки «Цена и вознаграждение» на любом шаге. Шаг оплаты без счёта и так ведёт туда же
    // (`gap` `share` / `commission` ниже) — тогда второй не ставим.
    // Не правятся из-за счёта (заявка ждёт ответа, платили банком) — та же кнопка открывает шторку «Деньги сделки» (`x-deal.money-lock`,
    // 04.12.2026): там ответ на заявку или вознаграждение сверху.
    $rewardEvent = ! $deal || $position->track !== \App\Workflow\Track::Sale ? null : match (true) {
        $deal->moneyEditableBy(auth()->user()) => 'deal-money-'.$deal->id,
        auth()->user()?->canEditDeals() && $deal->moneyOpen() && $deal->moneyLock() !== null => 'money-lock-'.$deal->id,
        default => null,
    };
    $rewardHere = $rewardEvent !== null
        && ! ($wantsInvoice && in_array($position->gap(), ['share', 'commission'], true))
        && in_array($offer->id, \App\Offers\DealTabs::rewardIds(), true);
    $undo = \App\Workflow\Actions\StepBack::undoable($offer, $position->track);
    // «Продлить срок» (19.01.2027, начальник): шагу с часами — +1 день, +3 дня, до даты (`ExtendDeadline`).
    // На приёме подтверждений нет: его срок — срок приёма машины (`ExtendDeadline::allows`, 21.12.2026).
    $extend = \App\Workflow\Actions\ExtendDeadline::allows($position) && auth()->user()?->canEditDeals();
    // «Сделать срочным…» / «Снять срочность» у машины в продаже (15.12.2026, владелец: «в доп меню „сделать срочным“»,
    // `MakeUrgent`) — в «⋯» шага «Продажи», в группе продления; шторка «Срочно» — `admin.car.sheets`.
    $urgentMenu = $position->track === \App\Workflow\Track::Sale && auth()->user()?->isAdmin() && $offer->state === \App\Offers\OfferState::Open && ! $offer->refused_at
        ? (\App\Offers\Actions\MakeUrgent::allows($offer) ? 'make' : ($offer->isUrgent() ? 'calm' : null)) : null;
    // Черновик без цены продажи (владелец 04.10.2026): первый шаг продажи — назначить цену, а не «Выставить в продажу». Шаг не
    // из маршрута — он стоит перед ним текущим с «Оценить» (`/offers/{n}/rate`), а этап маршрута ждёт впереди серым.
    // «Неразобранное» (14.12.2026) — цену не назначают, пока не решили, предложение ли это (`now-block`).
    $pricing = $position->track === \App\Workflow\Track::Sale && $offer->state === \App\Offers\OfferState::Draft && ! $offer->asking_price && ! $offer->isScheduled() && ! $offer->unsorted_at && auth()->user()?->canManageCrm();
@endphp
<div class="steps">
    {{-- «Заявка поступила» (18.11.2026, владелец: «перед „Приём подтверждений“ не хватает»): дата — первое событие «Истории»
         машины, какой бы источник ни был (письмо, Мигторг, рукой). --}}
    @if ($received = $offer->events()->reorder()->min('created_at') ?? $offer->created_at)
        <div class="step step--{{ Path::DONE }}">
            <span class="step-dot"><x-ui.icon name="done" class="size-3"/></span>
            <div class="step-body">
                <div class="step-head" style="padding-inline-end: 1.5rem"><span class="step-title flex-1">Заявка поступила</span><span class="nums shrink-0 text-sm text-ink-muted">{{ \App\Support\Ago::html(\Illuminate\Support\Carbon::parse($received), words: false) }}</span></div>
            </div>
        </div>
    @endif
    @if ($pricing)
        <div class="step step--{{ Path::CURRENT }}">
            <span class="step-dot"></span>
            <div class="step-body">
                <div class="step-head step-head--plain !flex-nowrap">
                    <span class="step-title min-w-0 flex-1">Назначение цены</span>
                    {{-- Задача сотруднику и у черновика — здесь, а не в «⋯» машины (28.12.2026, владелец). --}}
                    @if ($taskStaff)<x-ui.more :id="'price-more-'.$position->id" class="ml-auto shrink-0"><x-task.menu :tasks="$stepTasks" :offer="$offer"/></x-ui.more>@endif
                </div>
                <p class="step-hint text-ink-muted">Ждём нас</p>
                <form method="post" action="/offers/{{ $n }}/rate" class="mt-3 flex max-w-sm gap-2" data-controller="bid" data-bid-asking-value="0" data-price-guard="edit" data-price-guard-offer="{{ $n }}">
                    @csrf @if ($errors->has('price_check'))<input type="hidden" name="price_ok" value="1">@endif
                    <input type="hidden" name="asking_price" data-bid-target="amount" value="">
                    <input type="text" inputmode="decimal" autocomplete="off" enterkeyhint="go" class="field-input field-s nums min-w-0 flex-1" placeholder="Цена продажи, ₽" aria-label="Цена продажи, ₽" data-bid-target="display" data-action="input->bid#input" data-save-into="offer-form" data-save-name="asking_price">
                    <x-ui.button size="sm" class="shrink-0">Оценить</x-ui.button>
                </form>
            </div>
        </div>
    @endif
    @foreach ($path as $step)
        {{-- Переоценка встаёт на место текущего этапа: пройденные — выше, этап — следом за ней. --}}
        @if ($reflow && $step['state'] === Path::CURRENT)<x-route.reprice-step :flow="$reflow" :now="$now" :tasks="$stepTasks"/>@endif
        @if ($letterStep && $step['state'] === Path::CURRENT)<x-route.reply-step :now="$now" :offer="$offer" :deal="$deal" :tasks="$stepTasks"/>@endif
        {{-- Вопрос поставщика у менеджера — своей строкой рядом с текущим шагом (27.12.2026, `ReplyReview::ASKED`). --}}
        @if ($step['state'] === Path::CURRENT && $askedLetters->isNotEmpty())<x-route.asked-step :review="$askedLetters->first()" :more="$askedLetters->count() - 1" :offer="$offer" :deal="$deal"/>@endif
        @if ($extra && $step['state'] === Path::CURRENT)<x-route.extra-step :ask="$extra" :deal="$deal" :now="$now" :tasks="$stepTasks"/>@endif
        {{-- Этап ждёт впереди (назначение цены, переоценка, доп. просьба), а письмо о вывозе — нет: своим шагом рядом с ними,
             иначе дело пропало бы и из пути, и из дорожки «Вывоз» (24.11.2026). --}}
        @if ($pickupLetter && ! $letterInBlock && $step['state'] === Path::CURRENT && ($pricing || $repricing || $extra || $letterStep))
            <div class="step step--open">
                <span class="step-dot"></span>
                <div class="step-body"><div class="step-head"><span class="step-title">{{ $pickupLetter['kind'] === 'act' ? 'Акт вывоза' : 'Дата вывоза' }}</span></div><x-route.pickup-letter :offer="$offer" :due="$pickupLetter" :now="$now"/></div>
            </div>
        @endif
        @php
            // Пока цена не назначена, идёт переоценка, доп. просьба держит сделку или ждёт письмо поставщика, этап маршрута — впереди, без кнопок.
            if (($pricing || $repricing || $extra || $letterStep) && $step['state'] === Path::CURRENT) $step['state'] = Path::NEXT;
            $block = $step['block'];
            // Только то, что менеджер ответил сам (есть выход): просьбу, закрытую сменой этапа, отменой или оплатой мимо него
            // (`closed_by`), «Менеджер: …» не подписываем.
            // Вопрос об оплате, закрытый сменой покупателя (`BuyerChangedForSupplier`, `reissue`), — ответ площадки в чат, не менеджера.
            $answers = $requirements->filter(fn ($r) => $r->done_at && ! empty($r->answer['exit']) && empty($r->answer['reissue']) && $r->stage?->block_id === $block->id)
                // Вернулись на этап («Оплата не поступила») — прежний ответ на нём уже не в силе, в текущем шаге его нет.
                ->reject(fn ($r) => $step['state'] === Path::CURRENT && $r->stage_id === $position->stage_id && $r->done_at < $position->entered_at)
                ->sortBy('done_at');
        @endphp
        @php $unfinished = $letterInBlock && $block->id === $receiptBlock && $step['state'] === Path::DONE; @endphp
        <div @class(['step', 'step--'.$step['state'], 'step--open' => $unfinished]) @if ($step['state'] === Path::CURRENT && $now && ! $nowElse) data-now="{{ $now->todo }}" @endif>
            <span class="step-dot">@if ($step['state'] === Path::DONE && ! $unfinished)<x-ui.icon name="done" class="size-3"/>@endif</span>
            <div class="step-body">
                @if ($step['state'] === Path::DONE)
                    <details class="step-details">
                        <summary class="step-head">
                            <span class="step-title flex-1">{{ $blockName($block) }}</span>
                            {{-- Стрелка — прямым ребёнком: `.step-details > summary > .step-chevron` ставит её к правому краю, дата — перед ней
                                 (19.11.2026, владелец: в обёртке она стояла на 1,5rem левее края, где «···» текущего шага). --}}
                            @if ($step['at'])<span class="nums shrink-0 text-sm text-ink-muted">{{ \App\Support\Ago::html($step['at'], words: false) }}</span>@endif
                            <x-ui.icon name="unfold" class="step-chevron size-4 text-ink-dim"/>
                        </summary>
                        <div class="mt-1 flex flex-col gap-1">
                            {{-- Этапы блока — исходом, которым из них ушли, что решили, кто и когда (24.11.2026, `Path::for` `left`, вид
                                 подпунктов `x-route.done-row`); не ушли (конец пути) — именем этапа и временем входа. --}}
                            <ol class="substeps substeps--done !mt-0">
                                @foreach ($step['left'] as $l)
                                    @php
                                        $s = $l['entry'];
                                        $nx = $l['next'];
                                        $stageName = $block->stages->firstWhere('id', $s['stage_id'])?->name ?? $s['stage'];
                                    @endphp
                                    <x-route.done-row :name="$nx['exit'] ?? $stageName" :what="$nx ? \App\Workflow\Substeps::what($nx, $block->stages->firstWhere('id', $s['stage_id']), $deal ?? $offer->lastDeal) : []"
                                        :at="$nx['at'] ?? $s['at']" :by="$nx ? $pathPeople->get($nx['user_id'])?->shortName() : null" :for="$nx['for'] ?? null"/>
                                @endforeach
                            </ol>
                            @php $leftNames = $step['left']->map(fn ($l) => mb_strtolower((string) ($l['next']['exit'] ?? '')))->filter(); @endphp
                            @foreach ($answers as $r)
                                {{-- Ответ, что уже стоит строкой решения выше, второй раз не пишем — только его поля и файлы. --}}
                                @unless ($leftNames->contains(mb_strtolower($r->answer['label'] ?? $r->answer['exit'] ?? '')))
                                <div class="text-sm"><span class="text-ink-muted">{{ $answerer($r) }}:</span> {{ $r->answer['label'] ?? $r->answer['exit'] ?? $r->title }}@if (($r->answer['closed_by'] ?? null) === 'staff') <span class="text-ink-muted">(за него {{ $answeredBy->get($r->answer['by'] ?? 0)?->shortName() ?? 'сотрудник' }})</span>@endif <span class="nums text-ink-muted">{{ \App\Support\Ago::html($r->done_at, true, words: false) }}</span></div>
                                @endunless
                                @foreach ($r->answer['fields'] ?? [] as $k => $v)<div class="text-sm"><span class="text-ink-muted">{{ collect($r->fields)->firstWhere('key', $k)['label'] ?? $k }}:</span> {{ $r->shown($k, $v) }}</div>@endforeach
                                {{-- Платёжка шага оплаты и подписанный договор — файлом в «Продаже» (одним PDF), в ходе сделки второй раз не показываем
                             (16.11.2026, договор — 17.11.2026). --}}
                                @foreach ((in_array($r->answer['exit'] ?? null, \App\Offers\Documents\PaymentProofPdf::EXITS, true) || ($r->asks === \App\Workflow\Asks::Document && $r->stage?->aboutContract())) ? [] : $r->getMedia('files') as $f)<x-ui.file :name="\App\Media\DocName::of($f)" :mime="$f->mime_type" :bytes="$f->size" href="/files/{{ $f->id }}" class="py-1"/>@endforeach
                            @endforeach
                            {{-- Назад — на последний этап блока, где предложение было, а не на первый. --}}
                            @php $lastIn = $step['stages']->last(); $target = $lastIn ? ($block->stages->firstWhere('id', $lastIn['stage_id']) ?? $block->stages->firstWhere('name', $lastIn['stage'])) : null; $target ??= $block->stages->first(); @endphp
                            @if ($target && $block->id !== $stage->block_id && ! \App\Workflow\Stage::dealLocked($offer, $target))
                                <form method="post" action="/offers/{{ $n }}/stage" class="mt-1" data-turbo-confirm="Вернуть на «{{ $target->name }}»?">
                                    @csrf<input type="hidden" name="stage_id" value="{{ $target->id }}">
                                    <x-ui.button size="sm" variant="secondary">Вернуть на этот шаг</x-ui.button>
                                </form>
                            @endif
                        </div>
                    </details>
                    @if ($unfinished)
                        <x-route.pickup-letter :offer="$offer" :due="$pickupLetter" :now="$now"/>
                    @endif
                @elseif ($step['state'] === Path::CURRENT)
                    @php
                        // Подпункты блока (`Workflow\Substeps`, 04.11.2026, владелец: «как переоценку — так и остальные этапы»):
                        // пройденные — исходом, кто и когда; сейчас — кто действует (`x-route.who`) и кнопки шага; впереди — серым
                        // с тем, чей там ход. В блоке из одного этапа подпунктов нет — шаг и есть он. Фраз «Ждём от менеджера
                        // «…»», «Менеджер ответит …» и строки с именем этапа больше нет: их говорят подпункт и строка «кто».
                        $subs = \App\Workflow\Substeps::for($position, $step['stages'], $deal);
                        // Запись подтверждена — карточка встречи (`x-deal.appointment`) одна говорит, когда и где (14.12.2026, владелец:
                        // «куча всего навалено», вариант Б): пройденные «Поставщик предложил другое время», «Время согласовано», «Запись
                        // подтверждена» с той же датой и адресом в шаге не повторяются (они в «Истории»), менеджер — строкой «ждём …».
                        $appt = $deal && $position->track === \App\Workflow\Track::Sale && \App\Offers\Signing::booked($deal)
                            && ! (\App\Offers\Signing::picks($position->stage) && auth()->user()?->canEditDeals());
                        $signingExit = fn ($s) => ($s['state'] ?? null) === \App\Workflow\Substeps::DONE && ($s['stage'] ?? null)
                            ? $s['stage']->loadedExits()->first(fn ($e) => mb_strtolower(trim($e->label)) === mb_strtolower(trim((string) $s['name']))
                                && (\App\Offers\Signing::slotsExit($e) || \App\Offers\Signing::pickExit($e) || \App\Offers\Signing::confirmExit($e)))
                            : null;
                        $apptAt = null;
                        $many = $subs->count() > 1; // до снятия пройденного записи: блок остаётся блоком
                        if ($appt) {
                            $apptAt = $subs->filter(fn ($s) => \App\Offers\Signing::confirmExit($signingExit($s)))->last()['at'] ?? null;
                            $subs = $subs->reject(fn ($s) => $signingExit($s) !== null)->values();
                        }
                        // 10.11.2026 (начальник по Volvo 01527: «почему согласование с поставщиком, если ждём Макарова»): в CRM
                        // заголовок — сам этап, блок — мелкой строкой над ним; блоки — язык менеджера.
                        $doneBy = $many ? \App\Users\User::whereIn('id', $subs->pluck('user_id')->filter()->unique())->get()->keyBy('id') : collect();
                        $whoOf = fn ($s) => match ($s?->waits_for) {
                            WaitsFor::Manager => $compact ? 'менеджер' : $deal?->buyer?->shortName(),
                            WaitsFor::Supplier => $offer->vendor?->name,
                            default => null,
                        };
                        $req = ! $wantsInvoice && $stage->awaitsManager($deal) ? $requirements->first(fn ($r) => ! $r->done_at && $r->stage_id === $stage->id) : null;
                        // Шаг из четырёх частей (01.12.2026, владелец: «лютейшее месиво»; вариант В): редкое — в «···» шага. Заморозка доступа
                        // (`x-deal.freeze`) и «Что видит менеджер» (`x-deal.manager-view`) — пунктами меню, а не кнопкой и строкой в шаге.
                        $saleDeal = $deal && $position->track === \App\Workflow\Track::Sale;
                        $freezeDebts = $saleDeal && auth()->user()?->isAdmin() && $deal->buyer && ! $deal->buyer->isStaff() && ! $deal->buyer->isAdmin()
                            ? \App\Offers\Debts\ManagerDebts::ofDeal($deal->loadMissing(\App\Offers\Debts\ManagerDebts::WITH))
                                ->reject(fn ($d) => \App\Offers\Debts\Freezes::ofDeal($deal->id)->contains(fn ($f) => $f->key === $d->key))->values()
                            : collect();
                        $viewLive = $saleDeal && $deal->buyer_id && auth()->user()?->canEditDeals();
                        $viewNews = $viewLive && ! $deal->isGarage() && \App\Offers\ContactDue::due($deal);
                        $viewSummary = $viewLive && ! $viewNews ? \App\Offers\ManagerView::summary($deal) : null;
                        $viewMenu = $viewLive && ! $viewNews;
                        // Данные покупателя для счёта поставщика (03.11.2026): их вносит и админ — «Заполнить» ведёт к карточке.
                        $buyerData = $req?->asks === \App\Workflow\Asks::Buyer;
                    @endphp
                    {{-- «···» — справа от названия и в узкой колонке: длинное название переносится, а не выталкивает кнопку. --}}
                    {{-- Блок над этапом — словом, без «1 из 2» (16.11.2026, владелец: «достаточно просто „Оплата“»). У «Новой цены продажи» блока
                         нет: «Приём подтверждений» над ней читался как идущий приём (20.12.2026). Без него заголовок одной строкой — по середине
                         строки шага, исполнитель и срок — рядом с ним, а не под ним (`step-head--plain`). --}}
                    @php
                        // Наш ход — заголовком дело глаголом (22.12.2026, `Now::heading`: «Отправить договор»), имя этапа — мелкой строкой над ним.
                        $nowHead = $now?->heading();
                        $kicker = $nowHead && mb_strtolower($nowHead) !== mb_strtolower($stage->name) ? $stage->name
                            : ($many && $blockName($block) !== $stage->name && $stage->name !== \App\Workflow\Stage::NEW_PRICE ? $blockName($block) : null);
                    @endphp
                    <div @class(['step-head !flex-nowrap', '!items-start' => $kicker, 'step-head--plain' => ! $kicker])>
                        <span class="min-w-0 flex-1">
                            @if ($kicker)<span class="step-kicker">{{ $kicker }}</span>@endif
                            <span class="step-title block">{{ $nowHead ?? $stage->name }}</span>
                        </span>
                        <x-task.owner :tasks="$nowTasks"/>
                        @if ($taskStaff || $breaks->isNotEmpty() || $undo || $extend || $urgentMenu || $forManager->isNotEmpty() || $freezeDebts->isNotEmpty() || $viewMenu || ($byHand && ! $uncontacted))
                            {{-- «⋯» шага — общей пилюлей со шторкой действий (`x-ui.more`, 12.11.2026). --}}
                            @php $stepGroup = $undo || $extend || $urgentMenu || ($byHand && ! $uncontacted); @endphp
                            <x-ui.more :id="$menu" class="ml-auto mt-0.5 shrink-0">
                                    {{-- Задачи машины: передать, отложить, поручить, поручение сделано или отменить (шторки — `admin.car.task-plate`). --}}
                                    <x-task.menu :tasks="$stepTasks" :offer="$offer"/>
                                    @if ($stepGroup)<div class="menu-group">@endif
                                    @if ($urgentMenu === 'make')
                                        <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="urgent:open"><x-ui.icon name="urgent" fill class="size-5 menu-fire"/>Сделать срочным</button>
                                    @elseif ($urgentMenu === 'calm')
                                        <form method="post" action="/offers/{{ $n }}/urgent" class="contents" data-turbo-confirm="Снять срочность?" data-turbo-confirm-text="Огонёк погаснет, кому машина уже открыта, у того она останется" data-turbo-confirm-label="Снять">@csrf @method('delete')<button class="menu-item w-full" role="menuitem"><x-ui.icon name="urgent" class="size-5"/>Снять срочность</button></form>
                                    @endif
                                    {{-- Отмена шага, которым сюда пришли (StepBack); сразу после нажатия она же — «Отменить» в тосте. --}}
                                    @if ($undo)
                                        @php $undoText = $undo['label'] ? 'Отменить «'.$undo['label'].'»' : 'Вернуть на «'.$undo['to']->name.'»'; @endphp
                                        <x-ui.step-back close="" :action="'/offers/'.$n.'/back'" :label="$undoText" :track="$position->track->value" :text="'Вернётся «'.$undo['to']->name.'»'"/>
                                    @endif
                                    @if ($extend)
                                        @foreach ([1 => 'Продлить на день', 3 => 'Продлить на 3 дня'] as $days => $extendLabel)
                                            <form method="post" action="/offers/{{ $n }}/deadline" class="contents">@csrf<input type="hidden" name="track" value="{{ $position->track->value }}"><input type="hidden" name="days" value="{{ $days }}"><button class="menu-item w-full" role="menuitem"><x-ui.icon name="deadline" class="size-5"/>{{ $extendLabel }}</button></form>
                                        @endforeach
                                        <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="deadline-{{ $position->id }}:open"><x-ui.icon name="date" class="size-5"/>Срок до даты</button>
                                    @endif
                                    {{-- Письмо шага — без письма: сообщили сами (`SkipLetter`, 10.11.2026). --}}
                                    @if ($byHand && ! $uncontacted)
                                        <form method="post" action="/offers/{{ $n }}/letter-skip" class="contents" data-turbo-confirm="Поставщику сообщили не письмом?" data-turbo-confirm-text="Шаг будет ждать ответа поставщика" data-turbo-confirm-label="Сообщили сами">@csrf<button class="menu-item w-full" role="menuitem"><x-ui.icon name="phone" class="size-5"/>Без письма, сообщили сами</button></form>
                                    @endif
                                    @if ($stepGroup)</div>@endif
                                    @if ($forManager->isNotEmpty())<div class="menu-group">@endif
                                    @foreach ($forManager as $exit)
                                        {{-- Уход в продажу («Я передумал») отменяет сделку — переспрашиваем; остальное — сразу. «Беру в работу» модератора — шторкой
                                             согласования или с «Вы уверены?» (`$takeMode`). --}}
                                        @php $retreat = $exit->isRetreat(); @endphp
                                        @if ($exit->takes() && $takeMode === 'ask')
                                            <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $takeEvent }}" data-emit-url-param="/offers/{{ $n }}/exit/{{ $exit->id }}" data-emit-label-param="{{ $exit->label }}" data-emit-fields-param="for=manager"><x-ui.icon name="person" class="size-5"/>За менеджера: «{{ $exit->label }}»</button>
                                            @continue
                                        @endif
                                        <form method="post" action="/offers/{{ $n }}/exit/{{ $exit->id }}" class="contents" @if ($retreat) data-turbo-confirm="За менеджера: «{{ $exit->label }}»?" data-turbo-confirm-text="Сделка отменится, ТС вернётся в продажу" data-turbo-confirm-label="Отменить сделку" @elseif ($exit->takes() && $takeMode === 'warn') {{ \App\Offers\Warnings::html(\App\Offers\Warnings::takeFor($deal->buyer), 'Да, беру в работу') }} @endif>
                                            @csrf<input type="hidden" name="for" value="manager">
                                            <button class="menu-item w-full {{ $retreat ? 'text-danger' : '' }}" role="menuitem"><x-ui.icon name="person" class="size-5"/>За менеджера: «{{ $exit->label }}»</button>
                                        </form>
                                    @endforeach
                                    @if ($forManager->isNotEmpty())</div>@endif
                                    {{-- «Что видит менеджер» и «Заморозить доступ…» — про менеджера, одной группой (в меню iOS групп не больше трёх). --}}
                                    @if ($viewMenu || $freezeDebts->isNotEmpty())<div class="menu-group">@endif
                                    @if ($viewMenu)
                                            <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="manager-view-{{ $deal->id }}:open"><x-ui.icon :name="$viewSummary !== '' ? 'show' : 'hide'" class="size-5"/><span class="min-w-0 flex-1 text-left">Что видит менеджер<span class="menu-sub truncate">{{ $viewSummary !== '' ? $viewSummary : 'ничего' }}</span></span></button>
                                    @endif
                                    @if ($freezeDebts->isNotEmpty())
                                            <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="freeze-{{ $deal->id }}:open"><x-ice.flake class="size-5 menu-tint text-ice-deep"/>Заморозить доступ</button>
                                    @endif
                                    @if ($viewMenu || $freezeDebts->isNotEmpty())</div>@endif
                                    @if ($breaks->isNotEmpty())<div class="menu-group">@endif
                                    @foreach ($breaks as $exit)
                                        <form method="post" action="/offers/{{ $n }}/exit/{{ $exit->id }}" class="contents" data-turbo-confirm="{{ $exit->confirm ?: $exit->label.'?' }}">@csrf<button class="menu-item w-full text-danger" role="menuitem"><x-ui.icon name="cancel" class="size-5"/>{{ $label($exit) }}</button></form>
                                    @endforeach
                                    @if ($breaks->isNotEmpty())</div>@endif
                            </x-ui.more>
                        @endif
                        @if ($extend)
                            <div class="contents" data-controller="sheet" data-action="deadline-{{ $position->id }}:open@window->sheet#open">
                                <x-ui.sheet id="deadline-{{ $position->id }}" title="Срок шага">
                                    <form method="post" action="/offers/{{ $n }}/deadline" class="flex flex-col gap-4">
                                        @csrf<input type="hidden" name="track" value="{{ $position->track->value }}">
                                        <div class="fields"><x-ui.field name="until" :id="'deadline-until-'.$position->id" label="До" type="datetime-local" :value="$position->deadline_at->format('Y-m-d\TH:i')" :min="now()->format('Y-m-d\TH:i')" required/></div>
                                        <x-ui.sheet-foot>Продлить</x-ui.sheet-foot>
                                    </form>
                                </x-ui.sheet>
                            </div>
                        @endif
                    </div>
                    @if ($subs->where('state', \App\Workflow\Substeps::DONE)->isNotEmpty())
                        <ol class="substeps substeps--done">
                            @foreach ($subs->where('state', \App\Workflow\Substeps::DONE) as $sub)
                                {{-- Что решили — под исходом (`ExitWhat`, 24.11.2026). --}}
                                <x-route.done-row :name="$sub['name']" :what="$sub['what']" :at="$sub['at']" :by="$doneBy->get($sub['user_id'])?->shortName()" :for="$sub['for']"/>
                            @endforeach
                        </ol>
                    @endif
                    {{-- Письма поставщика на разборе в ходе сделки нет (03.12.2026, владелец: плашку письма — убрать, «Вопрос поставщика» —
                         «галлюцинация»): они во вкладке «Поставщик ответил», кнопки шага — всегда. --}}
                    {{-- Ход менеджера (14.11.2026, владелец по 2611043624 «Связаться с владельцем»: «непонятно, что от нас требуется, и не можем
                         за него прокликать»): его ответы — кнопками за него, когда у нас своих нет; уход из сделки — только в «···». Данные
                         покупателя — своей кнопкой; без них ответ за него можно, только если договор уже подписан (`Deal::contractSigned`). --}}
                    @php
                        $forKeys = $stage->asks === \App\Workflow\Asks::Buyer && ! $deal?->contractSigned() ? collect() : $forManager->reject(fn ($x) => $x->isRetreat());
                        $forKeys = ! $takeFor && ! ($wantsInvoice || $moves->isNotEmpty() || $stage->template_id || $requests || $payNow->isNotEmpty()) ? $forKeys : collect();
                        $proofFor = $req && $req->asks === \App\Workflow\Asks::Document && $stage->isPayStep() && auth()->user()?->canEditDeals();
                        // Шаг платит только комиссию без счёта (18.11.2026) — ссылкой или наличными, платёжки нет: «Приложить документ за
                        // менеджера» не нужна. Где платят поставщику или по счёту — как было.
                        // Шаг пройдёт сам, когда деньги придут (`AdvanceOnPayment`): «За менеджера: Оплатил, документ приложен» тоже не нужен.
                        $feeOnly = false;
                        if ($proofFor && $deal && ! $deal->paysSupplierOn($stage)) {
                            $ours = $invoices->filter(fn ($i) => $i->direction === 'issued' && $i->state !== \App\Billing\InvoiceState::Void);
                            $feeOnly = $ours->isNotEmpty() && ! $ours->contains(fn ($i) => $i->isDocument());
                            $proofFor = ! $feeOnly;
                        }
                        // Платят наш счёт документом (Р.О.С., ПРАЙМ; 05.12.2026, Андрей по Sitrak C7H обвёл вторую «Приложить за
                        // менеджера»): документ об оплате — у заявки «Оплатил» (`x-deal.slip-attach`, «Поступила» по нему), а не в просьбе
                        // шага — та прошла бы шаг до денег, и заявка осталась бы без документа. Просьбой — только платёж поставщику самим.
                        $slipPay = $proofFor && $deal && ! $deal->paysSupplierOn($stage);
                        $reqFiles = $req ? $req->getMedia('files') : collect();
                        // Оплату с документом проходят только с платёжкой (16.11.2026, владелец: «без этого следующий шаг не продвинется»):
                        // «Приложить документ за менеджера» и есть этот ход, голого «За менеджера: Оплатил, документ приложен» нет.
                        $forKeys = $proofFor || $feeOnly ? $forKeys->reject(fn ($x) => in_array($x->label, \App\Offers\Documents\PaymentProofPdf::EXITS, true)) : $forKeys;
                        $forKeys = $checking ? collect() : $forKeys;
                    @endphp
                    {{-- Всё, что за менеджера, — под строкой «Менеджер» (16.11.2026, владелец: «„Беру в работу за менеджера“ должно быть под
                         „Менеджер“, а так они разорваны»): что он уже приложил, данные покупателя, документ об оплате, его ответы. --}}
                    {{-- Город подписания (25.11.2026, `x-deal.signing-city`): на оплате, когда впереди запись (Альфа), — всегда (без него
                         документ об оплате не пройдёт и за менеджера); на шагах подписания — до записи, поменять тоже (11.12.2026,
                         `Deal::signingCityOpen`). --}}
                    @if ($deal && ! $checking && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals() && ! $deal->contractSigned()
                        && ! \App\Billing\FeeGate::isStep($stage) && (($stage->isPayStep() && \App\Offers\Signing::routeBooks($stage)) || $deal->signingCityOpen($stage)))
                        <x-deal.signing-city :deal="$deal" :action="'/work/deals/'.$deal->id.'/signing-city'" search="/reference/settlements" :short="$deal->signsByAppointment() && \App\Offers\Signing::asksTime($stage->loadMissing('exits.to.exits'))" class="signing-city--step mt-3"/>
                    @endif
                    {{-- Шаг подписанного договора (27.11.2026, владелец: «там должен сам договор отображаться и кнопки: скорректировать,
                         отправить, покупатель, если не заполнен»): блок «Договор» из «Денег» — тем же куском. --}}
                    {{-- Оригиналы документов (26.11.2026, `x-deal.originals`): где каждый и трек СДЭК; всё на месте — шаг проходит сам. --}}
                    @if ($deal && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals() && \App\Offers\Originals::applies($stage) && $deal->isActive())
                        <x-deal.originals :deal="$deal" class="mt-3"/>
                    @endif
                    @php
                        // «Напомнить» — маленькой кнопкой справа в строке «чей ход» (01.12.2026, вариант В), а не кнопкой во всю ширину.
                        $noBuyer = $deal && auth()->user()?->canEditDeals() && \App\Offers\DealTabs::awaitsBuyer($deal, $position);
                        $awaitsSigned = $deal && auth()->user()?->canEditDeals() && \App\Offers\DealTabs::awaitsSigned($deal, $position);
                        $nudgeUrl = match (true) { $noBuyer => '/offers/'.$n.'/ask-buyer', $awaitsSigned => '/work/deals/'.$deal->id.'/signed/nudge', default => null };
                        $nudgedAt = $noBuyer ? $deal->buyer_asked_at : null;
                        // Файлы менеджера к просьбе шага — пунктом «что нужно» (не договор и не оплата: у них свои пункты).
                        $askFiles = $reqFiles->isNotEmpty() && ! $contractStep && ! $stage->isPayStep() && ! $stage->aboutContract();
                        // Ждём от менеджера подписанный договор (01.12.2026, макет «шаг одним языком»): секция хода и есть он — «Ждём
                        // подписанный договор» с менеджером и «Приложить за менеджера»; прислал — «Проверить подписанный договор» с его
                        // файлами. Пункта «Подписанный договор» в списке договора тогда нет.
                        $signedTurn = $contractStep && auth()->user()?->canEditDeals() && $position->waitsFor() === WaitsFor::Manager;
                        $signedFiles = $signedTurn ? \App\Offers\Documents\SignedContractPdf::files($deal) : collect();
                        $signedCame = $signedFiles->isNotEmpty();
                        // Ждём менеджера и напомнить можно — «Напомнить менеджеру» главной кнопкой шага, остальные серые.
                        $nudgeMain = $nudgeUrl && $position->waitsFor() === WaitsFor::Manager;
                        // «Новая цена продажи» (`AskNewPrice`, 20.12.2026): цены и решение — в самом шаге (`x-offer.new-price`), как у всех.
                        $newPrice = $stage->name === \App\Workflow\Stage::NEW_PRICE && $offer->new_price_at && auth()->user()?->canManageCrm();
                    @endphp
                    {{-- Карточка встречи — первой, над менеджером (14.12.2026, вариант Б): когда и где, ниже кто и кнопка. --}}
                    @if ($appt)
                        <x-deal.appointment :deal="$deal" :confirmed="$position->waitsFor() === \App\Workflow\WaitsFor::Manager" :confirmed-at="$apptAt" :ics="'/work/deals/'.$deal->id.'/signing.ics'" class="mb-3"/>
                    @endif
                    {{-- Отложенная задача — почему и до какого дня, вместо срока (22.12.2026, `Tasks\Actions\SnoozeTask`). --}}
                    @if ($now?->task->snoozed())
                        <p class="mb-2 text-sm text-ink-muted">Отложено до {{ \App\Support\Ago::at($now->task->snoozed_until, words: false) }}: {{ $now->task->snooze_why }}</p>
                    @endif
                    {{-- Ответ поставщика на письмо этого шага — над исходами шага: письмо и есть его исход (22.12.2026). --}}
                    @if ($letterInside)<x-route.reply-letter :now="$now" :offer="$offer" :deal="$deal" inside class="mt-2 mb-1"/>@endif
                    <x-route.who :position="$position" :offer="$offer" :deal="$deal" :named="! $compact" :one="$appt" :told="$letterInside"
                        :merged="$deal?->isActive() && $deal->buyer_id && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals()"
                        :head="$handed ? 'ТС выдана, оплаты нет' : ($unsold ? 'Ещё не продана' : ($approvalOpen ? 'Ждём согласования' : ($checking ? 'Менеджер сообщил об оплате' : ($signedTurn ? ($signedCame ? 'Подписанный договор пришёл' : 'Ждём подписанный договор') : null))))"
                        :mark="$handed ? 'check' : ($approvalOpen || $unsold ? 'wait' : ($checking || $signedCame ? 'check' : null))" :bare="$handed || $approvalOpen || $checking || $signedCame || $unsold" :calm="$handed || $approvalOpen || $checking || $unsold"
                        :state="$handed ? \App\Support\Ago::day($handed) : (($headSince = $approvalOpen?->created_at ?? $checking?->created_at) ? new \Illuminate\Support\HtmlString('<span class=\'nums\' data-controller=\'timer\' data-timer-since-value=\''.$headSince->toIso8601String().'\' data-timer-coarse-value=\'true\'></span>')
                            : ($signedCame ? \App\Support\Ago::html(\App\Offers\Documents\SignedContractPdf::at($deal), true, words: false) : null))">
                        {{-- Ждём согласования «Беру в работу» за менеджера (07.12.2026, `Offers\TakeApprovals`) — главной строкой шага. --}}
                        @if ($newPrice)
                            <x-slot:rows><x-offer.new-price :offer="$offer" part="rows"/></x-slot:rows>
                        @elseif ($approvalOpen)
                            <x-slot:rows><x-route.take-approval-row :approval="$approvalOpen" :offer="$offer"/></x-slot:rows>
                        @elseif ($checking)
                            <x-slot:rows><x-route.payment-check :payment="$checking" :deal="$deal" :position="$position"/></x-slot:rows>
                        @elseif ($deal && $stage->isOurPayCheck() && ! $unsold && ! $letterInside && ($checkSum = (int) ($feeCheck ? round(\App\Billing\FeeGate::bills($deal)->sum('left')) : $deal->salePrice())) > 0)
                            {{-- Заявки с суммой нет — сколько и от кого ждём (22.12.2026): «Оплата получена» жмут, сверив с выпиской. --}}
                            <x-slot:rows>
                                <x-route.task-row icon="person" static>
                                    {{ $deal->contract?->buyer?->name ?? $deal->buyer?->name ?? 'Покупатель' }}
                                    <x-slot:sub>{{ $feeCheck ? 'подбор ' : '' }}{{ Money::rub($checkSum) }}, {{ $feeBlind ? \App\Billing\FeeTakers::checker() : 'найти в выписке' }}</x-slot:sub>
                                </x-route.task-row>
                            </x-slot:rows>
                        @elseif ($signedTurn)
                            <x-slot:rows>
                                @foreach ($signedFiles as $f)<x-route.manager-file :media="$f" :deal="$deal"/>@endforeach
                                @if ($signedFiles->count() > 1)<a href="/work/deals/{{ $deal->id }}/signed-contract.pdf" target="_blank" class="step-check-link step-check-link--plain" data-doc="pdf" data-doc-name="Подписанный договор">Открыть одним PDF</a>@endif
                                {{-- «Приложить за менеджера» — серой кнопкой со скрепкой, как у документа об оплате (05.12.2026, владелец: лаймовый «+» «выглядит как кнопка», «со скрепкой делали»). --}}
                                <div class="claim-acts"><x-deal.attach-signed :deal="$deal" :base="'/work/deals/'.$deal->id" label="Приложить за менеджера" more="Приложить ещё за менеджера"/></div>
                            </x-slot:rows>
                        @endif
                        <x-slot:acts>
                            {{-- Наше дело вкладки, не этого шага (30.11.2026, владелец: из «Проверить реквизиты» открыли — а в окне вывоз, «куда
                                 нажимать»): одной кнопкой здесь, без своей плашки. Пока — «Проверить реквизиты» и «Заполнить из файлов». --}}
                            @php
                                // С 22.12.2026 дело — из задачи (`Now`), разбор — только когда проверка и есть дело: ради чего проверяем (`from`).
                                $tabKey = $compact && $deal?->contract?->buyer && $now ? $now->todo : '';
                                $tabFrom = $tabKey === 'verify' ? (string) (\App\Offers\DealTabs::rows(collect([$deal]))->first()['todo']['from'] ?? '') : '';
                            @endphp
                            @if ($handed)
                                <button type="button" class="btn btn-s btn-danger" data-controller="emit" data-action="emit#send" data-emit-event-param="declined:open">Закрыть сделку…</button>
                            @endif
                            @if ($tabKey === 'verify:files')
                                <x-deal.buyer-check :deal="$deal" then="" button="Заполнить реквизиты из файлов" lead class="step-main order-first"/>
                            @elseif ($tabKey === 'verify' && $tabFrom !== 'letter:requisites' && ! $contractStep)
                                {{-- Письмо с реквизитами шаг «Письмо с реквизитами» проверяет сам (ниже). --}}
                                <x-deal.buyer-check :deal="$deal" :then="str_starts_with($tabFrom, 'contract:') ? 'contract' : 'bills'" lead class="step-main order-first"/>
                            @endif
                            @if (($buyerData || $noBuyer) && auth()->user()?->canEditDeals())
                                <a href="/offers/{{ $offer->number }}?buyer=1#invoice-buyer" class="btn btn-s btn-quiet" data-turbo-frame="_top">Заполнить реквизиты за менеджера</a>
                            @endif
                            {{-- Ждём от менеджера подписанный договор не на шаге договора (там — пункт списка): приложить за него. Напомнить — в строке хода. --}}
                            @if ($awaitsSigned && ! $contractStep)
                                <x-deal.attach-signed :deal="$deal" :base="'/work/deals/'.$deal->id" label="Приложить договор за менеджера"/>
                            @endif
                            @if ($takeFor && $takeMode === 'ask')
                                <div><button type="button" class="btn btn-s btn-quiet w-full" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $takeEvent }}" data-emit-url-param="/offers/{{ $n }}/exit/{{ $takeFor->id }}" data-emit-label-param="{{ $takeFor->label }}" data-emit-fields-param="for=manager">«{{ $takeFor->label }}» за менеджера</button></div>
                            @elseif ($takeFor)
                                <form method="post" action="/offers/{{ $n }}/exit/{{ $takeFor->id }}" @if ($takeMode === 'warn') {{ \App\Offers\Warnings::html(\App\Offers\Warnings::takeFor($deal->buyer), 'Да, беру в работу') }} @endif>
                                    @csrf<input type="hidden" name="for" value="manager">
                                    <x-ui.button size="sm" variant="secondary">«{{ $takeFor->label }}» за менеджера</x-ui.button>
                                </form>
                            @endif
                            @foreach ($forKeys as $exit)
                                <form method="post" action="/offers/{{ $n }}/exit/{{ $exit->id }}">@csrf<input type="hidden" name="for" value="manager"><x-ui.button size="sm" variant="secondary">За менеджера: {{ $exit->label }}</x-ui.button></form>
                            @endforeach
                            @if ($newPrice)<x-offer.new-price :offer="$offer" part="acts"/>@endif
                        </x-slot:acts>
                    </x-route.who>
                    {{-- «Согласовать с Андреем» — модератору, пока просьбы нет (`x-route.take-approval-sheet`, его же зовёт «Берёт» доп. просьбы). --}}
                    @if ($takeMode === 'ask' && ! $approvalOpen)<x-route.take-approval-sheet :deal="$deal" :offer="$offer"/>@endif
                    {{-- Заморозка доступа (01.12.2026, `Offers\Debts`): заморожен — строкой под ходом, заморозить — пунктом «···» (шторка здесь). --}}
                    @if ($saleDeal && auth()->user()?->isAdmin())<x-deal.freeze :deal="$deal" menu/>@endif
                    @if ($viewMenu)<x-deal.manager-view :deal="$deal"/>@endif
                    {{-- Шаг договора — «что нужно» списком (01.12.2026, `x-route.contract-checks`): наш договор, подписанный, покупатель, собственник. --}}
                    @if ($contractStep && auth()->user()?->canEditDeals())
                        <x-route.contract-checks :deal="$deal" :waiting="$position->waitsFor() === WaitsFor::Manager" :signed="! $signedTurn"/>
                    @endif
                    {{-- Файлы к просьбе шага, что не договор и не оплата, — пунктом «что нужно» (01.12.2026). --}}
                    @if ($askFiles)
                        <div class="step-checks">
                            <x-route.step-check mark="check" :label="$req->title ?: 'Документ от менеджера'" state="пришёл, проверить">
                                {{-- Что просили — в состоянии первого файла: имя файла как прислали бывает «IMG_4021.jpg» (05.12.2026, ревью В3). --}}
                                @php $askNote = $req->title ? mb_lcfirst($req->title).', пришёл, проверить' : 'пришёл, проверить'; @endphp
                                @foreach ($reqFiles as $f)<x-route.manager-file :media="$f" :deal="$deal" :note="$loop->first ? $askNote : null" note-tone="ok"/>@endforeach
                            </x-route.step-check>
                        </div>
                    @endif
                    {{-- Письмо поставщику, что уйдёт само по «Беру в работу» (27.11.2026, `Offers\PlannedLetters`). --}}
                    @if ($deal?->isActive() && $stage->asksConsent() && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals() && ! $extra)
                        <x-deal.planned-letter :deal="$deal" :offer="$offer" :stage="$stage"/>
                    @endif
                    {{-- Покупатель и чего не хватает договору — строками «Продажи» (`x-deal.buyer`, `x-deal.contract-gaps`), не делами шага
                         (16.11.2026, владелец: «как будто мы эти данные от менеджера ждём»). --}}
                    {{-- Контакт владельца менеджеру, что забирает сам (не показан — дело, показан — «Менеджер видит контакт»), — в `x-route.who`. --}}
                    {{-- День и время подписания (`Signing`, 11.11.2026): пока поставщик готовит договор — что назвал менеджер, или
                         выбрать за него. --}}
                    @if ($deal && $position->track === \App\Workflow\Track::Sale && $deal->signing_at === null && auth()->user()?->canEditDeals() && $deal->signsByAppointment()
                        && \App\Offers\Signing::asksTime($position->stage->loadMissing('exits.to.exits')))
                        @if (\App\Offers\Signing::named($deal))
                            <x-deal.signing-when :deal="$deal" :action="'/work/deals/'.$deal->id.'/signing-wish'" prelim row class="mt-2"/>
                        @else
                            {{-- «День подписания не назван, указать» 13 серым (01.12.2026, вариант 2 владельца); «указать» раскрывает дни за менеджера. --}}
                            <details class="signing-edit signing-day mt-3">
                                <summary class="signing-day-row">День подписания <span class="signing-edit-open">не назван, </span><span class="signing-edit-close">за менеджера, </span><span class="signing-day-act"><span class="signing-edit-open">указать</span><span class="signing-edit-close">свернуть</span></span></summary>
                                <x-deal.signing-slots :deal="$deal" :action="'/work/deals/'.$deal->id.'/signing-wish'" submit="Сохранить" class="mt-3"/>
                            </details>
                        @endif
                    @endif
                    {{-- Запись на подписание (`Offers\Signing`): менеджер выбирает время — его варианты плитками (за него), выбрано —
                         карточка встречи. --}}
                    @if ($deal && $position->track === \App\Workflow\Track::Sale && \App\Offers\Signing::picks($position->stage) && auth()->user()?->canEditDeals())
                        @if ($deal->signing_slots)
                            <p class="mt-3 text-sm text-ink-muted">Выбрать за менеджера</p>
                            <x-deal.signing-pick :deal="$deal" :action="'/work/deals/'.$deal->id.'/signing'" :other="'/work/deals/'.$deal->id.'/signing-wish'" class="mt-2"/>
                        @else
                            <x-deal.signing-when :deal="$deal" :action="'/work/deals/'.$deal->id.'/signing-wish'" picks hint="День за менеджера" class="mt-3"/>
                        @endif
                    @elseif ($deal && $position->track === \App\Workflow\Track::Sale && ! $deal->signing_at && \App\Offers\Signing::awaitsSlots($position->stage))
                        {{-- Письмо поставщику о времени ещё не ушло — день можно поменять (11.12.2026); ушло — только строкой. --}}
                        <x-deal.signing-when :deal="$deal" :action="'/work/deals/'.$deal->id.'/signing-wish'" :readonly="in_array($position->letterStatus(), ['sent', 'replied'], true) || ! auth()->user()?->canEditDeals()" row class="mt-3"/>
                    @endif
                    {{-- Контакты филиала (`vendors.signing_office`, 11.11.2026) — кому звонить про запись, только в CRM. --}}
                    @php $officeContacts = $deal && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals()
                        && (\App\Offers\Signing::awaitsSlots($position->stage) || \App\Offers\Signing::picks($position->stage) || (\App\Offers\Signing::booked($deal) && $position->waitsFor() !== \App\Workflow\WaitsFor::Manager))
                        ? \App\Offers\Signing::office($deal)['contacts'] : []; @endphp
                    @if ($officeContacts)
                        {{-- Строками пункта, как человек шага (05.12.2026, вид В3): серая плашка с волосяной линией была отдельным видом. --}}
                        <div class="mt-3">
                            @foreach ($officeContacts as $c)
                                @php $reach = trim(($c['ext'] ? 'вн. '.$c['ext'] : '').($c['ext'] && $c['phone'] ? ', ' : '').($c['phone'] ?? '')); @endphp
                                <x-route.task-row icon="person" static>
                                    {{ $c['name'] }}
                                    @if ($reach !== '')
                                        <x-slot:sub>{{ $reach }}</x-slot:sub>
                                    @endif
                                </x-route.task-row>
                            @endforeach
                        </div>
                    @endif
                    {{-- Оплата — «что нужно» списком (01.12.2026, вариант В): счёт поставщика (видит ли менеджер), наш счёт и договор менеджеру,
                         документ об оплате — каждым пунктом с отметкой; файлы — как прислали, с «Не тот файл…». Прежде — строками дел вперемешку,
                         и «Менеджер ничего не видит» мелкой строкой (владелец: «почему он 50 дней не платит»). --}}
                    @php
                        $canDeals = (bool) auth()->user()?->canEditDeals();
                        $billOn = $deal && \App\Offers\SupplierInvoice::onPay($deal, $stage) && $canDeals;
                        $billShown = $billOn ? \App\Offers\SupplierInvoice::shown($offer)->first() : null;
                        $billShownAt = $billShown ? (($at = $billShown->getCustomProperty('shown_at')) ? \Illuminate\Support\Carbon::parse($at) : (\App\Offers\Disclosures::shown($deal)->first()?->created_at ?? $billShown->updated_at)) : null;
                        $billNeeded = $billOn && ! $billShown;
                        $ourDocs = $deal && $stage->isPayStep() && $deal->buyer_id && $canDeals;
                        // Вознаграждение не назначено — неотправленных счёта и договора в шаге нет: главная кнопка — «Назначить вознаграждение»
                        // (`Deal::invoiceGap` `commission`, 07.12.2026, владелец по 819056: «сначала вознаграждение, потом отправлять счёт»).
                        $rewardFirst = $ourDocs && $deal->rewardBlocks();
                        $ourBills = $ourDocs ? $invoices->filter(fn ($i) => $i->direction === 'issued' && ! ($rewardFirst && ! $i->isShownToManager()))->values() : collect();
                        $ourContract = $ourDocs && $deal->hasContract() && \App\Offers\DealContract::for($deal)->sendable() && ! ($rewardFirst && ! \App\Offers\DealContract::for($deal)->shownToManager()) ? \App\Offers\DealContract::for($deal) : null;
                        // На «Оплате подбора» — только её документ: чек за ТС поставщику тут не к месту (25.12.2026, `FeeGate`).
                        $feeStep = \App\Billing\FeeGate::isStep($stage);
                        $proofFiles = ! $deal || ! $canDeals ? collect() : ($feeStep ? \App\Offers\Documents\PaymentProofPdf::fee($deal) : \App\Offers\Documents\PaymentProofPdf::files($deal));
                        $proofHere = $deal && ! $stage->isSupplierDocs() && ($stage->isPayStep() || $feeStep || ($stage->waits_for === WaitsFor::Supplier && $stage->template_id && $position->letterStatus() !== 'sent'));
                        // Наш счёт документом: пункт по заявке переводом (последней), нет её — счёт, по которому её можно завести
                        // (`AttachPaymentSlip::opensFor`). Заявки уже стоят блоком «Сообщили об оплате» шага (`$claims`) — там и всё.
                        $slipBill = $slipPay && $claims->isEmpty() ? $invoices->first(fn ($i) => $i->direction === 'issued' && $i->isDocument()
                            && ($i->claims->contains('source', \App\Billing\PaymentSource::Bank) || \App\Billing\Actions\AttachPaymentSlip::opensFor($i))) : null;
                        $slipClaim = $slipBill?->claims->where('source', \App\Billing\PaymentSource::Bank)->sortByDesc('id')->first();
                        $slipFile = $slipClaim?->slip();
                        $proofItem = ($proofFor && ! $slipPay) || ($proofFiles->isNotEmpty() && $proofHere);
                        $proofMark = $proofFiles->isEmpty() ? 'wait' : ($feeStep || ($stage->isPayStep() && $position->waitsFor() === WaitsFor::Manager) ? 'check' : 'ok');
                    @endphp
                    {{-- «Что видит менеджер» — пунктом «···»; строкой в шаге — только когда нужен контакт для получения (`ContactDue`). --}}
                    @if ($viewNews)
                        <x-deal.reply-review :deal="$deal" line :manual="false"/>
                    @elseif ($viewLive)
                        <x-deal.reply-review :deal="$deal" sheet/>
                    @endif
                    {{-- Менеджера у сделки нет (через поставщика, аукцион, гараж «Себе»), а счёт не отправлен (22.12.2026, `tasks:audit`: задача
                         «Выставить счёт» была, а кнопки в шаге — нет): сам счёт и кому его отдать — поставщику письмом, покупателю своими руками. --}}
                    @php $ownBill = $deal && ! $deal->buyer_id && $now?->todo === 'gap:send' && $canDeals ? $invoices->first(fn ($i) => $i->direction === 'issued' && ! $i->isShownToManager()) : null; @endphp
                    @if ($ownBill)
                        <div class="step-checks">
                            <x-route.step-check mark="need" :label="\App\Billing\PayOffer::heading($ownBill)">
                                <x-ui.file :name="\App\Billing\PayOffer::invoiceName($ownBill).'.pdf'" :href="'/work/money/invoices/'.$ownBill->id.'/pdf'.$ownBill->pdfStamp()" mime="application/pdf">
                                    <x-slot:under><span class="nums">{{ Money::rub($ownBill->total) }}, {{ $ownBill->party?->title() }}</span></x-slot:under>
                                </x-ui.file>
                                <div class="claim-acts">
                                    @if ($deal->viaSupplier())
                                        <button type="button" class="btn btn-s btn-accent w-full gap-2" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="/work/mail/new?offer={{ $n }}&deal_docs=1"><x-ui.icon name="send" class="size-4"/>Отправить поставщику</button>
                                    @else
                                        <form method="post" action="/work/deals/{{ $deal->id }}/invoices/{{ $ownBill->id }}/show" class="contents" data-turbo-confirm="Счёт у покупателя?" data-turbo-confirm-text="Встанет номер и дата счёта, дальше ждём оплату" data-turbo-confirm-label="Да, передали">@csrf<button class="btn btn-s btn-accent w-full">Счёт передали покупателю</button></form>
                                    @endif
                                </div>
                            </x-route.step-check>
                        </div>
                    @endif
                    @if (! $checking && ($billOn || $ourBills->isNotEmpty() || $ourContract || $proofItem || $slipBill))
                        <div class="step-checks">
                            @if ($billShown && ($billUntil = \App\Offers\SupplierInvoice::payUntil($deal)))
                                {{-- Срок поставщика из его письма (22.12.2026): наш срок шага — 14 дней, а Альфа ждёт пять рабочих. --}}
                                <x-route.step-check :mark="\App\Offers\SupplierInvoice::late($billUntil) ? 'need' : 'wait'" icon="deadline" label="Поставщик ждёт оплату" :state="'до '.$billUntil->format('d.m').(\App\Offers\SupplierInvoice::late($billUntil) ? ', срок вышел' : '')"/>
                            @endif
                            @if ($billShown)
                                <x-route.step-check mark="ok" label="Счёт поставщика" :state="\App\Support\Ago::day($billShownAt)">
                                    {{-- Названием «Счёт поставщика» (05.12.2026, ревью В3: подписи над строкой нет, а имя файла бывает «doc0123.pdf»); тип — по файлу. --}}
                                    <x-ui.file :name="\App\Media\DocName::of($billShown)" title="Счёт поставщика" :href="'/files/'.$billShown->id" :mime="$billShown->mime_type" :bytes="$billShown->size">
                                        <x-slot:under><span class="paper-access is-open"><span class="flex items-center gap-1"><x-ui.icon name="show" class="size-3.5 shrink-0"/>видит {{ $deal->buyer?->name ?? 'менеджер' }}</span></span></x-slot:under>
                                    </x-ui.file>
                                </x-route.step-check>
                            @elseif ($billNeeded)
                                <div class="contents" data-controller="sheet" data-action="invoice-pay-{{ $position->id }}:open@window->sheet#open">
                                    <x-route.step-check mark="need" label="Счёт поставщика" state="менеджер не видит"/>
                                    <x-deal.supplier-invoice-sheet :id="'invoice-pay-'.$position->id" :deal="$deal"/>
                                </div>
                            @endif
                            @foreach ($ourBills as $i)
                                <x-route.step-check :mark="$i->isShownToManager() ? 'ok' : 'need'" :label="\App\Billing\PayOffer::heading($i)"><x-deal.send-task :deal="$deal" :invoice="$i" :label="\App\Billing\PayOffer::heading($i)" :calm="$now && ! str_starts_with($now->todo, 'gap:')"/></x-route.step-check>
                            @endforeach
                            @if ($ourContract)
                                <x-route.step-check :mark="$ourContract->shownToManager() ? 'ok' : 'need'" label="Договор купли-продажи"><x-deal.send-task :deal="$deal" :main="str_starts_with($now?->todo ?? '', 'contract:')"/></x-route.step-check>
                            @endif
                            @if ($proofItem)
                                <x-route.step-check :mark="$proofMark" label="Документ об оплате" :row="$proofFiles->isEmpty()" state="ждём от менеджера">
                                    {{-- Платёжка на самом деле — чек нашего счёта (16.11.2026, «Это за другое»): пока письмо страховой не ушло — пунктом «⋯»
                                         первого файла (05.12.2026, владелец: зелёное «Это оплата ООО «ПРАЙМ»» под файлом читалось утверждением, «неправда же»). --}}
                                    @php $primeBill = $proofFiles->isNotEmpty() && ! $feeStep && ! $stage->isPayStep() ? \App\Billing\Actions\SwapPaymentProof::invoiceTarget($deal) : null; @endphp
                                    @foreach ($proofFiles as $f)
                                        <x-route.manager-file :media="$f" :deal="$deal" :note="$loop->first && $proofMark === 'check' ? 'пришёл, проверить' : null" note-tone="ok">
                                            @if ($loop->first && $primeBill)
                                                @php $primeName = $primeBill->seller->config()['name'] ?? 'по счёту'; @endphp
                                                <x-slot:menu>
                                                    <form method="post" action="/work/deals/{{ $deal->id }}/payment-proof/to-invoice" data-turbo-confirm="Это чек оплаты {{ $primeName }}? Он ляжет сообщением об оплате счёта {{ $primeBill->label() }}, шаг вернётся на «Оплату» и снова будет ждать чек поставщику" data-turbo-confirm-label="Перенести">
                                                        @csrf<button class="menu-item w-full" role="menuitem"><x-ui.icon name="retry" class="size-5"/>Перенести в оплату {{ $primeName }}…</button>
                                                    </form>
                                                </x-slot:menu>
                                            @endif
                                        </x-route.manager-file>
                                    @endforeach
                                    @if ($proofFiles->isNotEmpty() && ! $feeStep)<a href="/work/deals/{{ $deal->id }}/payment-proof.pdf" target="_blank" class="step-check-link step-check-link--plain" data-doc="pdf" data-doc-name="Документ об оплате">PDF для страховой</a>@endif
                                    {{-- «Приложить за менеджера» — серой кнопкой одним видом с заявкой (05.12.2026, владелец: лаймовый «+» и скрепка рядом — «бред»). --}}
                                    @if ($proofFor && ! $slipPay)<div class="claim-acts"><x-deal.pay-doc :id="'payment-proof-'.$position->id" :url="'/work/deals/'.$deal->id.'/payment-proof/doc'" :fields="['pass' => '1']" :deal="$deal" staff :more="$proofFiles->isNotEmpty()"/></div>@endif
                                </x-route.step-check>
                            @endif
                            @if ($slipBill)
                                @php $slipState = ! $slipClaim ? 'ждём от менеджера' : (! $slipFile ? 'нет документа' : ($slipClaim->staffChecks() ? 'пришёл, проверить' : $slipClaim->staffWait())); @endphp
                                <x-route.step-check :mark="! $slipFile ? 'wait' : ($slipClaim->staffChecks() ? 'check' : 'ok')" label="Документ об оплате" :row="! $slipFile" :state="$slipState">
                                    @if ($slipFile)<x-deal.slip-row :payment="$slipClaim" :href="\App\Support\Docs::media($slipFile)['url']" :prefix="'step-'.$position->id.'-'" :note="$slipState" :note-tone="$slipClaim->staffChecks() ? 'ok' : 'muted'"/>@endif
                                    @if ($slipClaim)
                                        <x-deal.claim-acts :payment="$slipClaim" :prefix="'step-'.$position->id.'-'"/>
                                    @else
                                        <div class="claim-acts"><x-deal.slip-attach :invoice="$slipBill" :prefix="'step-'.$position->id.'-'"/></div>
                                    @endif
                                </x-route.step-check>
                            @endif
                        </div>
                    @endif
                    {{-- Оплата поставщику по договору комиссии (14.11.2026): назначенная им сумма не та, что мы переведём, — строкой дела,
                         к блоку «… по договору комиссии» в «Деньгах» (там обе суммы, назначение и реквизиты). --}}
                    @if ($deal && $stage->paysOut() && auth()->user()?->canEditDeals() && ($sp = $deal->contract?->supplier_price) !== null && ($sc = $deal->supplierCost()) !== null && $sp !== $sc)
                        <x-route.task-row icon="document" urgent href="#supplier-payment">Закупочная {{ \App\Support\Money::rub($sc) }}, в договоре {{ \App\Support\Money::rub($sp) }}</x-route.task-row>
                    {{-- Сколько платить — в самом шаге (24.11.2026, «Как работать»: Катя искала сумму в «Продаже» строкой «Закупочная»). --}}
                    @elseif ($deal && $stage->paysOut() && auth()->user()?->canEditDeals() && ($sc = $deal->supplierCost()))
                        <x-route.task-row icon="wallet" href="#money">Перевести поставщику {{ \App\Support\Money::rub($sc) }}</x-route.task-row>
                    @endif
                    {{-- Письмо о вывозе, а блок получения ещё не пройден (текущий или впереди) — делом текущего шага (24.11.2026). --}}
                    @if ($pickupLetter && ! $letterInBlock)
                        <x-route.pickup-letter :offer="$offer" :due="$pickupLetter" :now="$now"/>
                    @endif
                    @if ($position->fields())
                        <div class="mt-2 text-sm">@foreach ($position->fields() as $k => $v)<div><span class="text-ink-muted">{{ $k === 'contacts' ? 'Контакты' : (collect($stage->staff_fields)->firstWhere('key', $k)['label'] ?? $k) }}:</span> {{ is_array($v) ? collect($v)->map(fn ($c) => is_array($c) ? trim(($c['name'] ?? '').' '.($c['phone'] ?? '')) : (string) $c)->implode('; ') : $v }}</div>@endforeach</div>
                    @endif
                    @php $doneNames = $subs->where('state', \App\Workflow\Substeps::DONE)->pluck('name')->map(fn ($v) => mb_strtolower($v)); @endphp
                    @foreach ($answers as $r)
                        {{-- Ответ, что уже стоит пройденным подпунктом с именем и временем, второй строкой не повторяем (10.11.2026). --}}
                        @unless ($doneNames->contains(mb_strtolower($r->answer['label'] ?? $r->answer['exit'] ?? '')))
                        <div class="mt-2 text-sm"><span class="text-ink-muted">{{ $answerer($r) }}:</span> «{{ $r->answer['label'] ?? $r->answer['exit'] ?? $r->title }}»@if (($r->answer['closed_by'] ?? null) === 'staff') <span class="text-ink-muted">(за него {{ $answeredBy->get($r->answer['by'] ?? 0)?->shortName() ?? 'сотрудник' }})</span>@endif @if ($r->done_at)<span class="nums text-ink-muted">{{ \App\Support\Ago::html($r->done_at, true, words: false) }}</span>@endif</div>
                        @endunless
                        @foreach ($r->answer['fields'] ?? [] as $k => $v)<div class="text-sm"><span class="text-ink-muted">{{ collect($r->fields)->firstWhere('key', $k)['label'] ?? $k }}:</span> {{ $r->shown($k, $v) }}</div>@endforeach
                        {{-- Платёжка шага оплаты и подписанный договор — файлом в «Продаже» (одним PDF), в ходе сделки второй раз не показываем
                             (16.11.2026, договор — 17.11.2026). --}}
                        @foreach ((in_array($r->answer['exit'] ?? null, \App\Offers\Documents\PaymentProofPdf::EXITS, true) || ($r->asks === \App\Workflow\Asks::Document && $r->stage?->aboutContract())) ? [] : $r->getMedia('files') as $f)<x-ui.file :name="\App\Media\DocName::of($f)" :mime="$f->mime_type" :bytes="$f->size" href="/files/{{ $f->id }}" class="py-1"/>@endforeach
                    @endforeach
                    @foreach ($claims as [$invoice, $p])
                        <div class="mt-3 rounded-(--radius-m) bg-surface-2 p-3">
                            <div class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                <span class="text-sm text-ink-muted">Сообщили об оплате</span>
                                <span class="nums font-semibold">{{ Money::rub($p->amount) }}</span>
                                <span class="nums text-sm text-ink-muted">{{ \App\Support\Ago::html($p->paid_at, words: false) }}@if ($p->ref), № {{ $p->ref }}@endif</span>
                                @if ($wait = $p->staffWait())<span class="text-sm text-ink-muted">{{ $wait }}</span>@endif
                            </div>
                            @if ($slip = $p->slip())<x-deal.slip-row :payment="$p" :href="\App\Support\Docs::media($slip)['url']" class="mt-2"/>@endif
                            <x-deal.claim-acts :payment="$p" class="mt-2"/>
                        </div>
                    @endforeach
                    {{-- Услуги подбора гаражной на шаге оплаты поставщику не вписываются (20.11.2026, владелец: «услуги подбора ваще в другом
                         месте указываются») — только в «Деньгах» сделки. Главное здесь — «Показать счёт» поставщика. --}}
                    @php
                        // «Поменялся покупатель» (13.12.2026, владелец по Prado 8392/046/02875/26): поставщик выставляет счёт на покупателя, а
                        // реквизиты у него уже прежние — «Оплата счёта» и «Письмо с реквизитами» после письма. Кнопка — выбор покупателя той же
                        // шторкой, что в «Продаже»; дальше всё делает смена (`BuyerChangedForSupplier`: шаг вперёд, вопрос о письме).
                        $buyerChange = $deal?->isActive() && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals()
                            && $deal->paysSupplierSelf() && $deal->contract?->buyer_user_id && ! $deal->buyerLocked()
                            && (\App\Offers\Actions\BuyerChangedForSupplier::exitFrom($stage) || ($stage->isRequisitesStep() && ! $stage->isReissueStep() && in_array($position->letterStatus(), ['sent', 'replied'], true)));
                    @endphp
                    {{-- Сумма сделки ниже закупочной (16.12.2026, Tank 300 Дикальчука: после переоценки «Обновить» сумма осталась прежней,
                         и сотрудники с менеджером не понимали, куда вписать новую): строкой и кнопкой в шторку денег, где сумма правится. --}}
                    @php
                        $belowCost = $deal && $position->track === \App\Workflow\Track::Sale && $rewardEvent === 'deal-money-'.$deal->id && $deal->belowCost();
                        // Главная кнопка шага одна: сумма важнее напоминания, оно — серым.
                        $belowCost && $nudgeMain = false;
                    @endphp
                    @if ($belowCost)
                        <p class="mt-2 text-danger">Сумма сделки {{ Money::rub((int) $deal->salePrice()) }} ниже закупочной {{ Money::rub((int) $deal->cost) }}</p>
                        <div class="step-acts mt-2">
                            <button type="button" class="btn btn-s btn-accent step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="deal-money-{{ $deal->id }}:open">Указать сумму сделки</button>
                        </div>
                    @endif
                    @if (($wantsInvoice || $billNeeded || $moves->isNotEmpty() || $stage->template_id || $requests || $payNow->isNotEmpty() || $nudgeUrl || $rewardHere || $buyerChange || $assign || $askPaid))
                        @php
                            // Письмо с реквизитами без реквизитов — не кнопкой, а чего не хватает (03.11.2026, владелец: «почему
                            // „Написать поставщику“, если покупатель так и не заполнен»).
                            $requisitesGap = $stage->isRequisitesStep() && $deal ? $deal->requisitesGap() : null;
                            // Письмо с реквизитами ещё не ушло (18.11.2026, владелец: три случая) — покупатель в самом шаге, как в «Продаже»,
                            // кнопка по реквизитам: `ready` — «Отправить реквизиты», `partial` — она же с переспросом, `none` — «Запросить реквизиты».
                            $reqState = $stage->isRequisitesStep() && $deal && in_array($position->letterStatus(), ['unsent', 'bounced'], true) ? $deal->requisitesState() : null;
                            $buyerPays = $deal && ! $deal->schemeOf()->paysCar() && ! $deal->isGarageUs();
                            // Поставщик отвечает списком (Каркаде, `DealFormat::Wholesale`): отметить ответ по всем его сделкам разом.
                            $waiting = $deal && $offer->vendor?->deal_format === \App\Vendors\DealFormat::Wholesale && $stage->isAgreement() && $stage->waits_for === WaitsFor::Supplier
                                ? \App\Offers\Deal::awaitingSupplier($offer->vendor_id) : collect();
                            $invoiceButton = $wantsInvoice && $position->gap() !== 'send' && ! ($position->gap() === 'ros_requisites' && ! auth()->user()?->isParkAdmin());
                            // Сколько кнопок в ряду: от трёх лаймовая встаёт своей строкой во всю ширину (`.step-acts--lead`, 17.11.2026).
                            $actCount = ($askPaid ? 2 : 0) + ($assign ? 1 : 0) + ($requests ? 1 : 0) + ($invoiceButton ? 1 : 0) + ($billNeeded ? 1 : 0) + $payNow->count() + $moves->count()
                                + ($stage->template_id ? 1 : 0) + ($waiting->count() > 1 ? 1 : 0) + ($rewardHere ? 1 : 0);
                            // Вознаграждение — лаймовой, если у шага нет своей главной кнопки нашего хода (главное одно): та же проверка,
                            // что у первого исхода ниже.
                            $firstMove = $moves->first();
                            // Неотправленное письмо шага (реквизиты, письмо о покупке…) — и есть главная шага (12.12.2026, CTTM: лаймовыми
                            // стояли и «Отправить реквизиты», и «Назначить вознаграждение»).
                            $letterMain = $stage->template_id && in_array($position->letterStatus(), ['unsent', 'bounced'], true)
                                && ! \App\Offers\InterestLetter::skipped($position) && (! $stage->isRequisitesStep() || $deal?->requisitesSendUrl());
                            $ownMain = $askPaid || $assign || $letterMain || $nudgeMain || $wantsInvoice || $billNeeded || $requests || $payNow->isNotEmpty() || ($firstMove
                                && $position->letterStatus() !== 'unsent' && ! ($stage->waits_for === WaitsFor::Supplier && $position->letterStatus() === 'sent')
                                && $firstMove->label !== \App\Workflow\Presets\Route::SUPPLIER_PAID);
                        @endphp
                        {{-- `.step-acts`: кнопки делят ширину дорожки, перенеслись — каждая во всю ширину (05.11.2026, владелец про
                             три узкие дорожки редактора: «вёрстка — треш»; кнопки разной длины стояли лесенкой). Лаймовая (`step-main`) —
                             первой, от трёх кнопок — своей строкой (17.11.2026, владелец: «главное действие — „Спросить менеджера“», а
                             больше всех была серая). --}}
                        <div @class(['step-acts mt-4', 'step-acts--lead' => $actCount >= 3])>
                            @if ($askPaid)
                                <a href="{{ $askPaid }}" class="btn btn-s btn-accent step-main" data-turbo-frame="_top">Спросить менеджера</a>
                                <x-mail.window-button :url="'/offers/'.$n.'/letters'" label="Письма поставщика" class="btn-s"/>
                            @endif
                            @if ($assign)
                                <button type="button" class="btn btn-s btn-accent step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="pickup-{{ $n }}:open">Назначить исполнителя</button>
                            @endif
                            @if ($rewardHere)
                                <button type="button" @class(['btn btn-s', 'btn-accent step-main' => ! $ownMain, 'btn-quiet' => $ownMain]) data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $rewardEvent }}:open">Назначить вознаграждение</button>
                            @endif
                            {{-- «Напомнить менеджеру» — в чат (01.12.2026, макет «шаг одним языком»: кнопкой шага, а не капсулой в строке хода). --}}
                            @if ($nudgeUrl)
                                <form method="post" action="{{ $nudgeUrl }}" @class(['step-main' => $nudgeMain])>@csrf<x-ui.button size="sm" :variant="$nudgeMain ? 'primary' : 'secondary'">Напомнить менеджеру</x-ui.button></form>
                                @if ($nudgedAt)<p class="text-sm text-ink-muted">Напомнили {{ \App\Support\Ago::at($nudgedAt, true, words: false) }}</p>@endif
                            @endif
                            {{-- «Напомнить поставщику» (30.11.2026, владелец: «ждём счёт — кнопка над „Счёт получен“»; `Offers\SupplierNudge`): наше письмо
                                 шага ушло, ответа нет — просьба отправить счёт или подтвердить оплату ответом в его ветку; само — по рабочим
                                 дням в 12:00 (`offers:nudge-suppliers`). С 08.12.2026 кнопка открывает редактор (владелец: «нажатие — только
                                 редактор»), ушло — «Напомнили …» (`MailController::send`, `nudge`). Своей строкой над исходами. --}}
                            @if ($deal && auth()->user()?->canEditDeals() && ($nudgeKind = \App\Offers\SupplierNudge::kindOf($position)) && ($nudgeTpl = \App\Offers\SupplierNudge::template($nudgeKind)))
                                <x-mail.window-button :url="'/work/mail/new?offer='.$n.'&template='.$nudgeTpl->id.'&nudge='.$nudgeKind.'&then=close'" label="Напомнить поставщику" icon="notifications" class="btn-s basis-full gap-2"/>
                                @if ($nudgedAt = \App\Offers\SupplierNudge::lastAt($position))<p class="text-sm text-ink-muted">Напомнили {{ \App\Support\Ago::at($nudgedAt, true, words: false) }}</p>@endif
                            @endif
                            {{-- Заявка поставщику пачкой: окно письма со списком файлом, отправили — все её сделки дальше. --}}
                            @if ($requests)
                                <x-mail.window-button :url="'/work/mail/new?request='.$offer->vendor_id.'&then=close'" :label="'Заявка поставщику ('.$requests.')'" class="btn-s btn-accent step-main"/>
                            @endif
                            {{-- «Отправить счёт» — строкой дела выше со шторкой (`x-deal.send-task`), кнопкой здесь не дублируем. --}}
                            @if ($wantsInvoice && $position->gap() !== 'send')
                                {{-- Счета ставятся сами (`SyncDealInvoices`); гаражной не хватает нашей доли — вписать её в «Деньгах» сделки. --}}
                                @php $action = \App\Workflow\Position::gapAction($position->gap(), $deal); @endphp
                                {{-- Реквизиты Р.О.С. правятся на парковке: у кого её нет, кнопка вела бы в стену (18.10.2026). --}}
                                @if ($position->gap() === 'ros_requisites' && ! auth()->user()?->isParkAdmin())
                                    <p class="text-sm text-ink-muted">Ждём реквизиты Р.О.С.</p>
                                @elseif (in_array($position->gap(), ['share', 'commission'], true))
                                    {{-- Деньги сделки — шторкой «Деньги сделки» / «Цена и вознаграждение» тут же (`x-deal.money`, тот же пункт «⋯»):
                                         ссылка на страницу её не открывала (19.11.2026). --}}
                                    <button type="button" class="btn btn-s btn-accent step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="deal-money-{{ $deal->id }}:open">{{ $action['button'] }}</button>
                                @else
                                    <a href="{{ $action['url'] }}" class="btn btn-s btn-accent step-main" data-turbo-frame="_top">{{ $action['button'] }}</a>
                                @endif
                            @endif
                            @if ($agreedBid)
                                <button type="button" class="btn btn-s btn-accent step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="give-bid-{{ $agreedBid->id }}:open">Принять…</button>
                            @endif
                            @if ($billNeeded)
                                <button type="button" class="btn btn-s btn-accent step-main" data-controller="emit" data-action="emit#send" data-emit-event-param="invoice-pay-{{ $position->id }}:open">Показать счёт менеджеру</button>
                            @endif
                            @foreach ($payNow as $i)
                                <div data-controller="sheet">
                                    <x-ui.button type="button" size="sm" data-action="sheet#open">{{ $payNow->count() > 1 ? 'Оплата пришла, счёт '.$i->label() : 'Оплата пришла' }}</x-ui.button>
                                    <x-ui.sheet :id="'paid-'.$i->id" :title="'Оплата по счёту '.$i->label()">
                                        <x-billing.pay-form :invoice="$i" :action="'/work/money/invoices/'.$i->id.'/payments'" :sources="\App\Billing\PaymentSource::manual()" sheet/>
                                    </x-ui.sheet>
                                </div>
                            @endforeach
                            {{-- Ответ поставщика на запись (13.11.2026, `SigningReply`): «записали», «есть на 13.11 11, 12, 13», «не записан» —
                                 строкой над кнопками; шторки «Запись подтверждена» / «Поставщик предложил другое время» — уже заполнены. --}}
                            @php $signingReply = $deal && \App\Offers\Signing::confirmable($position->stage) ? \App\Offers\SigningReply::of($deal) : null; @endphp
                            @if ($signingReply)
                                <p @class(['signing-reply w-full text-sm', 'text-urgent' => $signingReply->kind === 'none'])>{{ $signingReply->line() }} <span class="text-ink-muted">письмо {{ \App\Support\Ago::at($signingReply->message->date_at) }}</span></p>
                            @endif
                            @php
                                // Ждёт разбора письмо поставщика, и этот исход — его шаг (27.11.2026, владелец: «где тут выбор, какие
                                // документы показывать»): кнопка открывает «Что видит менеджер» из письма с отмеченным шагом
                                // (`x-deal.reply-review line` ниже — то же окно), а не шторку контакта без документов.
                                $replyLetters = $deal?->isActive() && $deal->buyer_id && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals()
                                    ? \App\Offers\ReplyReview::pending()->where('deal_id', $deal->id)->with('message.attachments')->orderByDesc('id')->get()->pluck('message')->filter()->values() : collect();
                                $replyStep = $replyLetters->isNotEmpty() ? \App\Offers\Actions\Disclose::stepExit($deal, $replyLetters) : null;
                            @endphp
                            @foreach ($moves->values() as $i => $exit)
                                {{-- Письмо поставщику не ушло — главное «Написать поставщику», исходы серыми. --}}
                                {{-- Ждём ответа поставщика на ушедшее письмо (платёжка, заявка) — его исходы серыми (16.11.2026, владелец: «„Оплата
                                     получена“ нажимать нежелательно — ждём подтверждения в письме поставщика»). --}}
                                {{-- «Поставщик подтвердил оплату» — серой всегда: жмут, только когда поставщик написал (письмо проводит шаг само). --}}
                                @php $variant = $i === 0 && ! $wantsInvoice && $payNow->isEmpty() && $position->letterStatus() !== 'unsent'
                                    && ! ($stage->waits_for === WaitsFor::Supplier && $position->letterStatus() === 'sent')
                                    && $exit->label !== \App\Workflow\Presets\Route::SUPPLIER_PAID && ! $nudgeMain && ! $noTrip && ! $askPaid && ! $agreedBid ? 'primary' : 'secondary'; @endphp
                                @php $main = $variant === 'primary' ? 'step-main' : null; @endphp
                                @if ($replyStep?->is($exit))
                                    <x-ui.button type="button" size="sm" :variant="$variant" :class="$main" data-controller="emit" data-action="emit#send" :data-emit-event-param="'disclose-'.$deal->id.':step'">{{ $label($exit) }}</x-ui.button>
                                @elseif ($askDeal)
                                    {{-- Победитель торгов из письма площадки (`AuctionWinner`, 01.12.2026): ему пишем за данными покупателя. --}}
                                    @php $winner = $deal->via === 'auction' ? \App\Offers\AuctionWinner::of($offer) : null; @endphp
                                    @if ($winner)
                                        <p class="w-full text-sm">Победитель торгов <button type="button" class="text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="/work/mail/new?offer={{ $n }}&to={{ urlencode($winner->email) }}">{{ $winner->email }}</button> <span class="text-ink-muted">письмо {{ \App\Support\Ago::at($winner->at) }}</span></p>
                                    @endif
                                    <a href="/offers/{{ $n }}?buyer=1#invoice-buyer" @class(['btn btn-s', 'btn-accent' => $variant === 'primary', 'btn-quiet' => $variant !== 'primary', $main]) data-turbo-frame="_top">Указать покупателя</a>
                                @elseif (! $deal && $exit->label === \App\Workflow\Presets\Sovcombank::SUPPLIER_NAMED && \App\Offers\Actions\SellToOutsideBuyer::allows($offer, auth()->user()))
                                    {{-- «Поставщик назвал покупателя» — сделка через поставщика (30.11.2026, `SellToOutsideBuyer`): кто и за сколько, дальше
                                         обычный путь сделки, а не шаги с текстом. --}}
                                    <div data-controller="sheet" @class([$main])>
                                        <x-ui.button type="button" size="sm" :variant="$variant" data-action="sheet#open" aria-controls="outside-buyer-{{ $offer->id }}">{{ $label($exit) }}</x-ui.button>
                                        <x-offer.outside-buyer-sheet :offer="$offer" via="supplier" :id="'outside-buyer-'.$offer->id"/>
                                    </div>
                                @elseif ($exit->to?->offer_state === \App\Offers\OfferState::Open && in_array($offer->state, [\App\Offers\OfferState::Draft, \App\Offers\OfferState::Gallery], true))
                                    {{-- «Выставить в продажу» — сейчас или в слот, как кнопка редактора. --}}
                                    <div data-controller="sheet" @class([$main])>
                                        <x-ui.button type="button" size="sm" :variant="$variant" data-action="sheet#open">{{ $label($exit) }}</x-ui.button>
                                        <x-offer.publish-sheet :offer="$offer" id="exit-{{ $exit->id }}" action="/offers/{{ $n }}/exit/{{ $exit->id }}"/>
                                    </div>
                                @elseif ($deal && \App\Offers\Signing::confirmExit($exit))
                                    {{-- «Запись подтверждена» — на какое из названных менеджером времён записал поставщик (`ConfirmSigning`). --}}
                                    <div data-controller="sheet" @class([$main])>
                                        <x-ui.button type="button" size="sm" :variant="$variant" data-action="sheet#open" aria-controls="confirm-{{ $exit->id }}">{{ $label($exit) }}</x-ui.button>
                                        <x-deal.signing-confirm-sheet :id="'confirm-'.$exit->id" :deal="$deal" :exit="$exit" :reply="$signingReply"/>
                                    </div>
                                @elseif ($deal && \App\Offers\Signing::slotsExit($exit))
                                    {{-- Свободное время поставщика — шторкой: адрес и время, менеджер выберет плиткой (`Offers\Signing`). --}}
                                    <div data-controller="sheet" @class([$main])>
                                        <x-ui.button type="button" size="sm" :variant="$variant" data-action="sheet#open" aria-controls="slots-{{ $exit->id }}">{{ $label($exit) }}</x-ui.button>
                                        <x-deal.signing-slots-sheet :id="'slots-'.$exit->id" :deal="$deal" :exit="$exit" :reply="$signingReply"/>
                                    </div>
                                @elseif (\App\Offers\SupplierInvoice::needs($deal, $exit))
                                    {{-- На оплату поставщику менеджером — только со счётом: шторка выбора счёта (`SupplierInvoice`). --}}
                                    <div data-controller="sheet" @class([$main])>
                                        <x-ui.button type="button" size="sm" :variant="$variant" data-action="sheet#open" aria-controls="invoice-{{ $exit->id }}">{{ $label($exit) }}</x-ui.button>
                                        <x-deal.supplier-invoice-sheet :id="'invoice-'.$exit->id" :deal="$deal" :exit="$exit"/>
                                    </div>
                                @elseif ($exit->staffFields())
                                    <div data-controller="sheet" @class([$main])>
                                        <x-ui.button type="button" size="sm" :variant="$variant" data-action="sheet#open">{{ $label($exit) }}</x-ui.button>
                                        <x-ui.sheet id="exit-{{ $exit->id }}" :title="$exit->label">
                                            <form method="post" action="/offers/{{ $n }}/exit/{{ $exit->id }}" class="flex flex-col gap-4">
                                                @csrf
                                                {{-- Контакт и адрес из письма — уже вписаны (`Handover::prefill`), поправить можно. --}}
                                                @php
                                                    $prefill = \App\Offers\Handover::prefill($exit->to, $offer);
                                                    // Владелец и его телефон — списком контактов: их бывает несколько (17.11.2026).
                                                    $cf = \App\Offers\Handover::contactFields($exit->to);
                                                    $rest = $cf ? array_values(array_filter($exit->staffFields(), fn ($f) => ! in_array($f['key'], $cf, true))) : $exit->staffFields();
                                                @endphp
                                                @if ($cf)
                                                    @php $byKey = collect($exit->staffFields())->keyBy('key'); @endphp
                                                    <x-route.contacts :contacts="\App\Cars\OwnerContacts::of($offer)" :labels="[$byKey[$cf['name']]['label'], $byKey[$cf['phone']]['label']]" :id="'exit-'.$exit->id.'-contacts'"/>
                                                @endif
                                                @if ($rest)
                                                    <div class="fields">
                                                        @foreach ($rest as $field)
                                                            <x-route.field :field="$field" :name="'fields['.$field['key'].']'" :value="$prefill[$field['key']] ?? $field['default'] ?? null"/>
                                                        @endforeach
                                                    </div>
                                                @endif
                                                <x-ui.sheet-foot>{{ $label($exit) }}</x-ui.sheet-foot>
                                            </form>
                                        </x-ui.sheet>
                                    </div>
                                @else
                                    {{-- Закрыть сделку, пока автомобиль не забрали (18.10.2026), — только переспросив. --}}
                                    @php $confirm = \App\Offers\Deal::closes($exit) && $offer->deal?->closeBlocker() ? 'Автомобиль ещё не забрали. '.(\App\Billing\FeeGate::ahead($deal) ? 'Продолжить?' : 'Закрыть сделку?')
                                        : $exit->confirm; @endphp
                                    @if ($asks($exit) && $deal?->needsPrecheck($stage))
                                        {{-- Менеджер просит сначала ПТС и осмотр (20.11.2026, Корабельников по грузовым Альфы, `Deal::needsPrecheck`):
                                             доп. запрос с отмеченными «Запросить ПТС» и «Согласовать осмотр» — главной; пропустить — рядом. --}}
                                        <x-mail.window-button :url="'/work/mail/new?offer='.$n.'&extra=1'.\App\Offers\Deal::precheckPicks()" label="Отправить доп. запрос" icon="mail" class="btn-s btn-accent step-main"/>
                                        @if (! $uncontacted)
                                        <form method="post" action="/offers/{{ $n }}/exit/{{ $exit->id }}" data-controller="ask-consent" data-action="submit->ask-consent#ask" @if ($approvalOpen || ! $takeMode) data-ask-consent-take-value="false" @elseif ($takeMode === 'ask') data-ask-consent-approve-value="{{ $takeEvent }}" @elseif ($takeMode === 'warn') data-ask-consent-warn-value="{{ \App\Offers\Warnings::takeFor($deal->buyer) }}" @endif>
                                            @csrf<input type="hidden" name="then_take" value="" data-ask-consent-target="take"><input type="hidden" name="skip_precheck" value="1"><x-ui.button size="sm" variant="secondary">Сразу спросить менеджера</x-ui.button>
                                        </form>
                                        @endif
                                    @elseif ($asks($exit))
                                        {{-- Спросить или «Уже согласился» — одной шторкой (`ask_consent_controller`, 28.10.2026). --}}
                                        <form method="post" action="/offers/{{ $n }}/exit/{{ $exit->id }}" data-controller="ask-consent" data-action="submit->ask-consent#ask" @if ($approvalOpen || ! $takeMode) data-ask-consent-take-value="false" @elseif ($takeMode === 'ask') data-ask-consent-approve-value="{{ $takeEvent }}" @elseif ($takeMode === 'warn') data-ask-consent-warn-value="{{ \App\Offers\Warnings::takeFor($deal->buyer) }}" @endif @class([$main])>
                                            @csrf<input type="hidden" name="then_take" value="" data-ask-consent-target="take"><x-ui.button size="sm" :variant="$variant">{{ $label($exit) }}</x-ui.button>
                                        </form>
                                        {{-- «Спросить менеджера и запланировать письмо…» (27.11.2026, начальник): окно письма шага после согласия, вместо
                                             «Отправить» — «Запланировать»; уйдёт само по «Беру в работу» (`Offers\PlannedLetters`). --}}
                                        @if ($deal?->isActive() && auth()->user()?->canEditDeals() && ! \App\Offers\PlannedLetters::pending($deal)
                                            && ($planStage = \App\Offers\PlannedLetters::letterFor($exit, $deal)) && ($planUrl = $offer->vendorLetterUrl($planStage)))
                                            <x-mail.window-button :url="$planUrl.'&plan='.$exit->id" label="Спросить менеджера и запланировать письмо…" icon="mail" class="btn-s btn-quiet"/>
                                        @endif
                                    @else
                                        @php
                                            $next = $exit->consequence($deal);
                                            // Ответ поставщика, а он после нашего письма молчит — переспросить (18.11.2026, 8771/046/00635/26).
                                            $silent = ! $confirm && $offer->deal && \App\Offers\InsurerReplies::isSupplierAnswer($exit) ? \App\Offers\InsurerReplies::silentSince($offer->deal) : null;
                                            $confirm = $silent ? 'Поставщик ещё не ответил на письмо от '.\App\Support\Ago::at($silent, time: true, words: false).'. Точно «'.$exit->label.'»?' : $confirm;
                                        @endphp
                                        <form method="post" action="/offers/{{ $n }}/exit/{{ $exit->id }}" @class([$main]) @if ($confirm) data-turbo-confirm="{{ $confirm }}" @if ($next) data-turbo-confirm-text="Дальше: {{ $next }}" @endif @if (str_starts_with($confirm, 'Автомобиль')) data-turbo-confirm-label="{{ \App\Billing\FeeGate::ahead($deal) ? 'Продолжить' : 'Закрыть сделку' }}" @endif @elseif ($next) data-turbo-confirm="{{ $label($exit) }}?" data-turbo-confirm-text="Дальше: {{ $next }}" data-turbo-confirm-label="{{ $label($exit) }}" @endif>
                                            @csrf<x-ui.button size="sm" :variant="$variant">{{ $label($exit) }}</x-ui.button>
                                        </form>
                                    @endif
                                @endif
                            @endforeach
                            {{-- Приём закрыт без подтверждений — интерес поставщику без сделки (13.12.2026, `VendorInterest`). --}}
                            @if (! $deal && $position->track === \App\Workflow\Track::Sale && \App\Offers\VendorInterest::canSend($offer, auth()->user()) && ($viUrl = \App\Offers\VendorInterest::letterUrl($offer)))
                                <x-mail.window-button :url="$viUrl" icon="send" label="Выразить интерес поставщику" class="btn-s"/>
                            @endif
                            @php
                                // Чьи реквизиты — ещё не выбрали (12.12.2026, `ChooseRequisites`): главное дело шага — выбор, дальше письмо.
                                $reqChoose = $reqState && \App\Offers\Actions\ChooseRequisites::offers($deal) && ! $deal->scheme_fixed_at && auth()->user()?->canEditDeals();
                            @endphp
                            @if ($reqChoose)
                                {{-- Покупатель — в шаге и до выбора (как раньше у «Напрямую»): посмотреть, поправить, заполнить за менеджера. --}}
                                @if ($buyerPays || $deal->contract?->buyer)<div class="list order-first w-full"><x-deal.buyer :deal="$deal" key="-step"/></div>@endif
                                <x-deal.requisites-choice :deal="$deal" :url="$offer->vendorLetterUrl($stage)" :label="$position->letterStatus() === 'bounced' ? 'Отправить снова' : ($stage->isReissueStep() || $deal->reissue_at ? 'Отправить новые реквизиты' : 'Отправить реквизиты')" class="btn-accent btn-s step-main order-first"/>
                                @if ($deal->buyer_id && $deal->buyerRequisitesGap())
                                    {{-- Покупателя ещё нет — его реквизиты можно запросить у менеджера, как без выбора. --}}
                                    <form method="post" action="/offers/{{ $n }}/ask-buyer" class="contents">@csrf<button class="btn btn-quiet btn-s"><x-ui.icon name="write" class="size-4"/>Запросить реквизиты</button></form>
                                    @if ($deal->buyer_asked_at)<p class="w-full text-sm text-ink-muted">Запросили у менеджера {{ \App\Support\Ago::at($deal->buyer_asked_at, time: true) }}</p>@endif
                                @endif
                            @elseif ($reqState && $buyerPays)
                                {{-- Покупатель и его реквизиты — тем же видом, что в «Продаже»: посмотреть, поправить, заполнить за менеджера. --}}
                                <div class="list order-first w-full"><x-deal.buyer :deal="$deal" key="-step"/></div>
                            @endif
                            @if ($reqChoose)
                                {{-- Выбор реквизитов — выше. --}}
                            @elseif ($reqState === 'none' && $buyerPays && $deal->buyer_id)
                                <form method="post" action="/offers/{{ $n }}/ask-buyer" class="step-main order-first">@csrf<button class="btn btn-accent btn-s"><x-ui.icon name="write" class="size-4"/>Запросить реквизиты</button></form>
                                @if ($deal->buyer_asked_at)<p class="w-full text-sm text-ink-muted">Запросили у менеджера {{ \App\Support\Ago::at($deal->buyer_asked_at, time: true) }}</p>@endif
                            @elseif ($reqState === 'none' || ($requisitesGap && ! $buyerPays))
                                <p class="order-first w-full text-sm text-ink-muted">{{ $requisitesGap }}, письмо поставщику пока не написать {{-- Реквизиты наших юрлиц правят на стоянке — ссылка тем, кому она открыта (10.12.2026: модератора уводило на стену 403). --}}@if (auth()->user()?->canManagePark())<a href="{{ \App\Support\Surface::Park->url('/money/parties') }}" class="btn btn-s btn-quiet ml-1" data-turbo-frame="_top">Заполнить</a>@endif</p>
                            @elseif ($reqState && $buyerPays && $deal->contract?->needsBuyerCheck())
                                {{-- Реквизиты покупателя не проверены (26.11.2026, `x-deal.buyer-check`): проверка и письмо одним действием —
                                     «Всё верно, отправить реквизиты» сохраняет и открывает окно письма поставщику. --}}
                                <x-deal.buyer-check :deal="$deal" then="letter" label="Отправить реквизиты" class="step-main order-first"/>
                            @elseif ($reqState)
                                {{-- Отправить реквизиты — окно письма поставщику; не всё заполнено — сначала переспросить. --}}
                                @php $missing = $reqState === 'partial' ? ($deal->contract?->buyer?->party?->gapWord() ?? mb_lcfirst($requisitesGap)) : null; @endphp
                                @if ($deal && \App\Offers\Actions\ChooseRequisites::offers($deal))
                                    {{-- Схему уже выбрали — выбор той же шторкой: переиграть можно, текущий отмечен. --}}
                                    <x-deal.requisites-choice :deal="$deal" :url="$offer->vendorLetterUrl($stage)" :label="$position->letterStatus() === 'bounced' ? 'Отправить снова' : ($stage->isReissueStep() || $deal->reissue_at ? 'Отправить новые реквизиты' : 'Отправить реквизиты')" class="btn-accent btn-s step-main order-first"/>
                                @else
                                    <x-mail.window-button :url="$offer->vendorLetterUrl($stage)" icon="send" :label="$position->letterStatus() === 'bounced' ? 'Отправить снова' : ($stage->isReissueStep() || $deal->reissue_at ? 'Отправить новые реквизиты' : 'Отправить реквизиты')" class="btn-accent btn-s step-main order-first"
                                        :data-emit-confirm-param="$missing ? 'Заполнены не все данные: '.$missing.'. Отправить реквизиты?' : null"/>
                                @endif
                            @elseif ($stage->template_id && \App\Offers\InterestLetter::skipped($position))
                                {{-- Письмо о покупке не нужно — переписка с поставщиком была до сделки (07.12.2026, Z691/046/18227/25): кнопки письма
                                     нет, почему — строкой хода (`x-route.who`), дело шага — «Спросить менеджера». --}}
                            @elseif ($stage->template_id)
                                {{-- Письмо не ушло — это и есть дело шага: лаймовой первой; ушло — серой «Написать ещё». --}}
                                @if ($position->letterStatus() === 'failed' && ($failedId = $position->payload['letter_failed']['id'] ?? null))
                                    {{-- Не ушло с нашей стороны — то же письмо ещё раз (`MailController::resend`). --}}
                                    <form method="post" action="/work/mail/messages/{{ $failedId }}/retry" class="step-main order-first">@csrf<button class="btn btn-accent btn-s"><x-ui.icon name="send" class="size-4"/>Повторить отправку</button></form>
                                @elseif (in_array($position->letterStatus(), ['unsent', 'bounced'], true))
                                    {{-- Письмо — окном писем, как везде (28.10.2026: ссылка уводила на отдельную страницу); ушло — в окне его ветка, закрыли — шаг перечитан. --}}
                                    <x-mail.window-button :url="$offer->vendorLetterUrl($stage)" icon="send" :label="$position->letterStatus() === 'bounced' ? 'Написать снова' : ($deal && str_contains((string) $stage->template?->body, 'Документ об оплате') ? 'Отправить страховой' : (\App\Offers\InterestLetter::isTemplate($stage->template_id) ? 'Выразить интерес поставщику' : 'Написать поставщику'))" class="btn-accent btn-s step-main order-first"/>
                                @elseif ($stage->isRequisitesStep() && $deal?->requisitesSendUrl())
                                    {{-- Реквизиты ушли, а поставщик просит снова или письмо потерял — словами, что уйдёт (09.12.2026, Z691/046/02300/26:
                                         «Написать ещё» не узнали, Андрей писал руками). --}}
                                    <x-deal.requisites-choice :deal="$deal" :url="$offer->vendorLetterUrl($stage)" label="Отправить реквизиты ещё раз" class="btn-s"/>
                                @else
                                    <x-mail.window-button :url="$offer->vendorLetterUrl($stage)" icon="send" :label="$position->letterStatus() ? 'Написать ещё' : 'Письмо вендору'" class="btn-s"/>
                                @endif
                            @endif
                            {{-- Договорились звонком — рядом с письмом, а не в «⋯»: без одного из двух шаг дальше не идёт. --}}
                            @if ($uncontacted && $byHand)
                                <form method="post" action="/offers/{{ $n }}/letter-skip" class="contents" data-turbo-confirm="Поставщику сообщили не письмом?" data-turbo-confirm-text="Шаг будет ждать ответа поставщика" data-turbo-confirm-label="Сообщили сами">@csrf<button class="btn btn-quiet btn-s"><x-ui.icon name="phone" class="size-4"/>Без письма, сообщили сами</button></form>
                            @endif
                            {{-- «Реквизиты уже отправлены» (10.12.2026, владелец по Prado 8392/046/02875/26: Алина ответила Альфе руками «паспорт для
                                 счета во вложении», шаг письма не узнал): ушедшее письмо засчитывается с его временем, нет — «сообщили сами»
                                 (`SkipLetter` `credit`). --}}
                            @if ($stage->isRequisitesStep() && in_array($position->letterStatus(), ['unsent', 'bounced'], true) && $deal?->isActive() && auth()->user()?->canEditDeals())
                                @php $sentLetter = \App\Workflow\Actions\SkipLetter::sentSince($position); @endphp
                                <form method="post" action="/offers/{{ $n }}/letter-skip" class="contents"
                                    @if ($sentLetter) data-turbo-confirm="Засчитать письмо {{ \App\Support\Ago::at($sentLetter->sent_at ?? $sentLetter->date_at, time: true, words: false) }}?" data-turbo-confirm-text="{{ \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', $sentLetter->replyText())), 90) }}" data-turbo-confirm-label="Засчитать"
                                    @else data-turbo-confirm="Реквизиты отправили не письмом?" data-turbo-confirm-text="Шаг будет ждать счёт от поставщика" data-turbo-confirm-label="Отправили" @endif>
                                    @csrf<input type="hidden" name="credit" value="1"><button class="btn btn-quiet btn-s"><x-ui.icon name="done" class="size-4"/>{{ $stage->isReissueStep() || $deal->reissue_at ? 'Новые реквизиты уже отправлены' : 'Реквизиты уже отправлены' }}</button>
                                </form>
                            @endif
                            @if ($buyerChange)
                                <button type="button" class="btn btn-quiet btn-s" data-controller="emit" data-action="emit#send" data-emit-event-param="deal-buyer-choose-{{ $deal->id }}:open"><x-ui.icon name="person" class="size-4"/>Поменялся покупатель</button>
                            @endif
                            {{-- Поставщик отвечает списком (Каркаде, `DealFormat::Wholesale`): отметить ответ по всем его сделкам разом. У Альфы
                                 (03.11.2026) кнопка «Ответ по списку (85)» стояла зря — она отвечает по каждой машине. --}}
                            @if ($waiting->count() > 1)
                                <div data-controller="sheet">
                                    <x-ui.button type="button" size="sm" variant="secondary" data-action="sheet#open">Ответ по списку ({{ $waiting->count() }})</x-ui.button>
                                    <x-deal.supplier-answer :deals="$waiting" :id="'supplier-answer-'.$position->id"/>
                                </div>
                            @endif
                            {{-- «Договор уже подписан» — в ряд с главной кнопкой шага (01.12.2026, владелец: две кнопки во всю ширину друг под другом
                                 «тяжелее всего шага»). --}}
                            @php $signedHere = $deal && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals() && $stage->aboutContract()
                        && $stage->asks !== \App\Workflow\Asks::Document && \App\Offers\Actions\MarkContractSigned::allows($deal) && ! $stage->loadedExits()->contains(fn ($x) => str_contains(mb_strtolower($x->label), 'подписан')); $signedInActs = $signedHere; @endphp
                            @if ($signedHere)
                                <form method="post" action="/work/deals/{{ $deal->id }}/contract-signed" data-turbo-confirm="Договор с покупателем уже подписан?"
                            data-turbo-confirm-text="Данные покупателя больше не нужны, шаги договора и подписания отметятся" data-turbo-confirm-label="Подписан">
                            @csrf<x-ui.button size="sm" variant="secondary">Уже подписан</x-ui.button>
                        </form>
                            @endif
                        </div>
                        {{-- Что будет после кнопки (03.11.2026, «сотрудникам страшно нажимать») — в переспросе кнопки, а не строкой «Дальше:»
                             под ней (10.11.2026, владелец: «месиво»). --}}
                    @endif
                    {{-- «Договор уже подписан» прямо в шаге договора или подписания (25.11.2026, владелец: «эту кнопку бы в ход сделки, а не только в
                         доп. меню»): та же отметка, что в «⋯» (`MarkContractSigned`) — у Альфы подписание и закрывает сделку. У шага со своей
                         кнопкой «Договор подписан» и у шага, что просит сам подписанный договор файлом («Подписанный договор»: там его
                         прикладывают), её нет. --}}
                    {{-- Кнопок шага не было — своей строкой; были — она уже в их ряду (01.12.2026). --}}
                    @if (! ($signedInActs ?? false) && $deal && $position->track === \App\Workflow\Track::Sale && auth()->user()?->canEditDeals() && $stage->aboutContract()
                        && $stage->asks !== \App\Workflow\Asks::Document && \App\Offers\Actions\MarkContractSigned::allows($deal) && ! $stage->loadedExits()->contains(fn ($x) => str_contains(mb_strtolower($x->label), 'подписан')))
                        <div class="step-acts mt-2"><form method="post" action="/work/deals/{{ $deal->id }}/contract-signed" data-turbo-confirm="Договор с покупателем уже подписан?"
                            data-turbo-confirm-text="Данные покупателя больше не нужны, шаги договора и подписания отметятся" data-turbo-confirm-label="Подписан">
                            @csrf<x-ui.button size="sm" variant="secondary">Уже подписан</x-ui.button>
                        </form></div>
                    @endif
                    @php $signedInActs = false; @endphp
                    @if ($subs->where('state', \App\Workflow\Substeps::WAIT)->isNotEmpty())
                        {{-- Будущие шаги блока — одной строкой «Дальше: время подписания у менеджера, запись на подписание у АльфаСтрахование»
                             (01.12.2026, вариант 2 владельца: точки будущих шагов в текущем отвлекали). --}}
                        @php
                            $nextWord = fn ($sub) => mb_strtolower(mb_substr($sub['name'], 0, 1)).mb_substr($sub['name'], 1).match ($sub['stage']?->waits_for) {
                                WaitsFor::Manager => ' у менеджера',
                                WaitsFor::Supplier => $offer->vendor ? ' у '.$offer->vendor->name : '',
                                default => '',
                            };
                        @endphp
                        <p class="substeps-next">Дальше: {{ $subs->where('state', \App\Workflow\Substeps::WAIT)->map($nextWord)->implode(', ') }}</p>
                    @endif
                @else
                    <div class="step-head"><span class="step-title">{{ $blockName($block) }}</span></div>
                @endif
            </div>
        </div>
    @endforeach
    @if ($lateClaim)
        <div class="step step--current" data-now="{{ $now->todo }}">
            <span class="step-dot"></span>
            <div class="step-body">
                <div class="step-head step-head--plain !flex-nowrap">
                    <span class="step-title min-w-0 flex-1">{{ $now->heading() }}</span>
                    <x-task.owner :tasks="$nowTasks"/>
                    <x-ui.more :id="'claim-more-'.$lateClaim->id" class="ml-auto shrink-0"><x-task.menu :tasks="$stepTasks" :offer="$offer"/></x-ui.more>
                </div>
                <x-route.task-row icon="person" static>
                    {{ $lateClaim->invoice->party?->name ?? 'Плательщик' }}
                    <x-slot:sub>{{ Money::rub($lateClaim->amount) }}, сообщил {{ \App\Support\Ago::day($lateClaim->created_at) }}</x-slot:sub>
                </x-route.task-row>
                @if ($slip = $lateClaim->slip())<x-deal.slip-row :payment="$lateClaim" :href="\App\Support\Docs::media($slip)['url']" prefix="late-"/>@endif
                <x-deal.claim-acts :payment="$lateClaim" prefix="late-" class="mt-3"/>
            </div>
        </div>
    @endif
    {{-- Хвост пути после маршрута: у гаражной машины — её продажа и расчёт (дорожка «Продажа», 06.10.2026). --}}
    {{ $slot }}
</div>
