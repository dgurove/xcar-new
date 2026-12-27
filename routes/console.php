<?php

use App\Mail\Message;
use App\Notifications\Delivery;
use App\Offers\DealState;
use App\Offers\OfferEvent;
use App\Offers\OfferEventType;
use App\Offers\ReadOffer;
use App\Offers\ReplyReview;
use App\Users\Access\AccessCode;
use App\Users\Actions\CloseStaleImpersonations;
use App\Users\Role;
use App\Users\User;
use App\Users\Visit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// Замок `withoutOverlapping` — со сроком в минутах (26.11.2026): без срока он живёт сутки, и планировщик, убитый не выкладкой
// (нехватка памяти, перезагрузка сервера), оставлял часы, почту, Мигторг и банк молчать до суток. Срок — с запасом над
// самим прогоном; часы и почта сверх того держат замок Postgres в самой команде (`HoldsSingleRun`).
// Ждут оплату по QR-наклейке (`SbpLink::waiting`) — выписка первой в минуте, не за задачами переднего плана: раз в минуту, пока на
// QR смотрят — раз в 5 с одним процессом (`bank:watch`, 03.12.2026). Нажали «Оплатить» посреди минуты — до её конца запасной
// 5-секундный `bank:sync` ниже.
Schedule::command('bank:watch')->everyMinute()->withoutOverlapping(2)->runInBackground()
    ->when(fn () => \App\Billing\Acquiring\SbpLink::waiting());
Schedule::command('offers:tick')->everyMinute()->withoutOverlapping(10);
// Раскладка вкладок (`TabIndex`, 29.11.2026): события пересчитывают её сами, по расписанию — то, что меняет время (приём, сроки,
// просрочка шага). Раз в 5 минут, а не в минуту (11.12.2026, замер: 2,6 с процессора каждую минуту и пик базы до 60 %; владелец:
// «лишними процессами систему нагрузили»): срок, «загоревшийся» сам, встаёт в «Горит» до 5 минут позже, события — сразу.
Schedule::command('tabs:index')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground();
// Дело «Укажите покупателя» — и сделкам, согласованным не живым «Беру в работу» (11.11.2026, `AskBuyer::sweep`).
// Справочник БИК ЦБ: название банка и корр. счёт для распознавания карточки организации (`Billing\Requisites\Banks`).
Schedule::command('banks:import')->dailyAt('05:20')->withoutOverlapping(30)->runInBackground();
// Сутки хранения парковки: новые сутки стоящим, пересборка всех — сторож (`Billing\StorageDays`).
Schedule::command('park:storage-days')->dailyAt('00:10')->withoutOverlapping(60)->runInBackground();
Schedule::command('deals:ask-buyers')->everyTenMinutes()->withoutOverlapping(30);
// Собственник из договора комиссии — и где договор понадобился позже (передали держателю, сменили схему) или письмо пришло без
// события (27.11.2026: у 8 из 19 сделок без собственника он лежал в договоре комиссии); вписанное руками не трогает.
Schedule::command('deals:commission-owners --apply')->hourly()->withoutOverlapping(30);
Schedule::command('park:tick')->everyFiveMinutes()->withoutOverlapping(15);
// Номера «К запросу» письмом в 9:00 и 18:00 (`claims:digest`): каждые 5 минут — пропущенный слот уходит следующим проходом.
Schedule::command('claims:digest')->everyFiveMinutes()->withoutOverlapping(15);
Schedule::command('logistics:tick')->everyFifteenMinutes()->withoutOverlapping(30);
Schedule::command('billing:tick')->dailyAt('09:05');
// Напоминания поставщикам про счёт и подтверждение оплаты — по рабочим дням в 12:00 (30.11.2026, `Offers\SupplierNudge`).
// Шаг по письмам поставщика — пересчётом (11.12.2026, `SyncSupplierStep`): то, что событие пропустило, и старые письма после выкладки.
// Раз в 10 минут — только машины, где с прошлого прогона было письмо или сменился шаг; все — ночью (11.12.2026: по всем шло 5,4 с и
// 2 360 запросов каждые 10 минут, сдвигало почти всегда ноль).
Schedule::command('offers:supplier-steps')->everyTenMinutes()->withoutOverlapping(20)->runInBackground();
Schedule::command('offers:supplier-steps --all')->dailyAt('03:50')->withoutOverlapping(30)->runInBackground();
// Оплата подбора сделок (`Billing\FeeState`): подстраховка к пересчёту по записи счёта и денег — запись мимо моделей (SQL, импорт).
// Раз в сутки (11.12.2026; раз в 10 минут перебирала все сделки, и закрытые).
Schedule::command('deals:fee-state')->dailyAt('03:55')->withoutOverlapping(30)->runInBackground();
Schedule::command('offers:nudge-suppliers')->weekdays()->at('12:00')->withoutOverlapping(30);
// «Напомнить через…» про счёт (19.11.2026, `NudgeInvoice::later`): напоминания на 10:00, проход раз в 15 минут.
Schedule::command('billing:nudges')->everyFifteenMinutes()->withoutOverlapping(30);
// Прозрачности водяных знаков по снятым и почищенным вручную кадрам — ночью, процессор свободен.
Schedule::command('media:unmark-tune')->dailyAt('04:20')->withoutOverlapping(120);
// Файлы из писем выданных ТС — только когда месяц выдачи закрыт и оплачен (`LettersPurge::due`, 06.11.2026).
Schedule::command('park:purge-letters --apply')->dailyAt('04:40')->withoutOverlapping(120);
// Номера документов месяца — в полночь 1-го по местам страховых (`billing:month-numbers`, 10.12.2026): счета за тачки дня — после.
Schedule::command('billing:month-numbers')->monthlyOn(1, '00:00')->withoutOverlapping(30);
Schedule::command('billing:close-month')->monthlyOn(1, '06:00');
// Оплаты по ссылкам — подстраховка уведомлений ЮKassa; выписка Сбера — днём сегодняшняя, утром вчерашняя целиком и сводка.
Schedule::command('acquiring:sync')->everyFiveMinutes()->withoutOverlapping(15);
// Чек не пробит за полчаса после оплаты — владельцу в Telegram, по каждому один раз (03.12.2026, `receipts:watch`).
Schedule::command('receipts:watch')->everyTenMinutes()->withoutOverlapping(10);
// Реестр платежей и возвратов по ссылкам за вчера — бухгалтеру (`billing:registry`, 02.12.2026); выписка за вчера к 06:10 уже есть.
Schedule::command('billing:registry')->dailyAt('07:00')->withoutOverlapping(30);
Schedule::command('bank:sync')->everyTenMinutes()->between('7:00', '23:00')->withoutOverlapping(30)->runInBackground();
// Запасной ход `bank:watch` (03.12.2026): «Оплатить» нажали посреди минуты, а цикла ещё нет — раз в 5 с до начала следующей.
// Два хода разом не идут: `bank:sync` держит свой замок.
Schedule::command('bank:sync')->everyFiveSeconds()->withoutOverlapping(1)->runInBackground()
    ->when(fn () => \Illuminate\Support\Facades\Cache::has(\App\Billing\Acquiring\SbpLink::WATCH)
        && ! \Illuminate\Support\Facades\Cache::has(\App\Billing\Bank\Console\WatchSbp::RUNNING));
Schedule::command('bank:sync --days=1 --digest')->dailyAt('06:10')->withoutOverlapping(60);
// Перепроверка выписки (17.11.2026): строка пришла раньше, чем завели сделку или машину, — привяжется сама; деньги без счёта
// закрывают шаг оплаты (`StampDealMoney` → `MoneyIn`). Привязанное руками не трогается.
Schedule::command('bank:link')->hourlyAt(25)->between('7:00', '23:00')->withoutOverlapping(60)->runInBackground();
// Совкомбанк: деньги пришли — забрали и подписали, контакт из письма — менеджеру (30.11.2026, `SovcomPaid`); подстраховка событий.
Schedule::command('deals:sovcom-paid --apply')->hourlyAt(40)->between('7:00', '23:00')->withoutOverlapping(30)->runInBackground();
Schedule::command('mail:sync')->everyMinute()->withoutOverlapping(10)->runInBackground();
// Без withoutOverlapping: очередь держит замок Postgres в самой команде — новый опрос ждёт прежний и подхватывает без паузы.
Schedule::command('telegram:poll')->everyMinute()->runInBackground();
// WhatsApp (`WhatsApp\Sender`): группа, личные, оценка — паузы между сообщениями внутри минуты самой командой; коды
// привязки — длинным опросом эстафетой, как Telegram (привязка работает и при выключенной рассылке).
Schedule::command('whatsapp:poll')->everyMinute()->runInBackground()->when(fn () => filled(config('xcar.whatsapp.via')));
Schedule::command('whatsapp:tick')->everyMinute()->withoutOverlapping(10)->runInBackground()
    ->when(fn () => filled(config('xcar.whatsapp.via')) && filled(config('xcar.whatsapp.since')));
Schedule::command('mail:reconcile')->dailyAt('04:10');
Schedule::command('mail:archive-stale')->dailyAt('04:20');
Schedule::command('queue:prune-batches')->daily();
Schedule::command('storage:gc')->dailyAt('04:30');
Schedule::command('offers:prune-drafts')->dailyAt('04:40');
// «Без подтверждений» старше 14 дней без писем — в архив, письмо вернёт (27.12.2026, `Offers\Actions\ArchiveUnsold`).
Schedule::command('tasks:audit --nightly')->dailyAt('03:15')->withoutOverlapping(60)->runInBackground();
// Прочитать нечего и некому: старые письма без просьб по вывезенным машинам (27.12.2026, `CloseOldLetters`).
Schedule::command('letters:close-old')->dailyAt('04:45')->withoutOverlapping(60)->runInBackground();
Schedule::command('offers:archive-unsold')->dailyAt('04:35')->withoutOverlapping(60)->runInBackground();
Schedule::call(fn () => ReadOffer::prune())->dailyAt('04:45')->name('offer-reads:prune');
Schedule::call(fn () => Delivery::prune())->dailyAt('04:47')->name('notice-deliveries:prune');
Schedule::call(fn () => Visit::prune())->dailyAt('04:48')->name('user-visits:prune');
// Номера дел лотов Мигторга, фото совпавшим предложениям и черновики новых лотов: открытый список без входа, 5–8
// запросов раз в 10 минут (26.10.2026: черновик Альфы и Т — как можно раньше). Ночью — раз в час (30.10.2026: КАСКО
// выходит в будни 10–19, торги идут от 40 ч — ночной опрос раз в 10 минут ничего не находил). Обход архива
// (`migtorg:archive`) пройден 05.10.2026 и из расписания снят — команда для ручного запуска. Одной записью: у двух записей
// одной команды разные замки `withoutOverlapping`, и дневной прогон мог идти вместе с ночным.
Schedule::command('migtorg:sync')->everyTenMinutes()->when(fn () => (now()->hour >= 8 && now()->hour < 21) || now()->minute < 10)
    ->withoutOverlapping(60)->runInBackground();
// НДС поставщика (07.12.2026, владелец: «ищи ещё способы определять»): письма, документы, тип собственника — ночью по всем живым,
// вписанное руками не трогается (`SupplierVat`).
Schedule::command('offers:supplier-vat --apply')->dailyAt('03:40')->withoutOverlapping(120)->runInBackground();
// Коды от бота (замок менеджеров) живут минуты — старше двух дней не нужны.
Schedule::call(fn () => AccessCode::where('created_at', '<', now()->subDays(2))->delete())->dailyAt('04:50')->name('access-codes:prune');
// Входы админа за человека, из которых не вышли кнопкой, — закрыть сроком сессии.
Schedule::call(fn () => app(CloseStaleImpersonations::class)())->hourly()->name('impersonations:close');
// Медленные ответы за день владельцу (`ServerTiming` пишет `slow-*.log`, 10.11.2026) — вечером, когда работа кончилась.
Schedule::command('perf:digest')->dailyAt('20:30');
// Сессии гостей (боты, сканеры, проверка живости) — сутки, а не срок входа в 30 дней: 160 тыс. мёртвых строк на 10.11.2026.
Schedule::call(fn () => DB::table('sessions')->whereNull('user_id')->where('last_activity', '<', now()->subDay()->getTimestamp())->delete())
    ->dailyAt('04:55')->name('guest-sessions:prune');

/*
 * Где ещё висяки (11.12.2026, владелец по 0790/046/08674/26): письма поставщика без разбора по идущим сделкам за 90 дней — ручная
 * проверка, без расписания (`OnInsurerReply::sweep`; дальше разбор заводят приход письма и привязка ветки). `--dry` — только список.
 */
Artisan::command('deals:reply-sweep {--dry}', function () {
    $dry = (bool) $this->option('dry');
    $found = \App\Offers\Listeners\OnInsurerReply::sweep($dry);
    foreach ($found as ['deal' => $deal, 'message' => $m]) {
        $this->line(($dry ? '· ' : '✓ ').$deal->offer?->number.' '.$deal->offer?->title().', письмо '.$m->date_at?->format('d.m H:i').', '
            .\Illuminate\Support\Str::limit(\App\Offers\InsurerReplies::words($m), 90));
    }
    $this->info(($dry ? 'Без разбора: ' : 'В разбор: ').count($found));
})->purpose('Письма поставщика без разбора по идущим сделкам');

/*
 * Как система понимает письма поставщиков (27.12.2026, `Offers\LetterTopic`): сколько пришло по темам, сколько «Прочитать», где сотрудники
 * тему поправили — по этим письмам правят правила. Только читает.
 */
Artisan::command('letters:topics {--days=30} {--show= : письма этой темы}', function () {
    $rows = ReplyReview::with(['message.attachments', 'offer.vendor', 'offer.car'])->where('created_at', '>=', now()->subDays((int) $this->option('days')))->orderBy('id')->get()
        ->filter(fn (ReplyReview $r) => $r->message !== null)->map(fn (ReplyReview $r) => [$r, \App\Offers\LetterTopic::of($r->message, $r->offer), $r->topic()]);
    $line = fn (ReplyReview $r) => $r->offer?->claim_ref.' '.$r->message->date_at?->format('d.m').': '.\Illuminate\Support\Str::limit(\App\Offers\InsurerReplies::words($r->message), 110);
    if ($show = $this->option('show')) {
        $rows->filter(fn ($x) => $x[2]->value === $show)->each(fn ($x) => $this->line($line($x[0])));

        return;
    }
    foreach ($rows->groupBy(fn ($x) => $x[2]->value)->sortByDesc->count() as $topic => $list) {
        $this->line(sprintf('%4d  %3d %%  %s', $list->count(), round($list->count() * 100 / max(1, $rows->count())), \App\Offers\LetterTopic::from($topic)->short()));
    }
    $fixed = $rows->filter(fn ($x) => $x[0]->topic_by && $x[1] !== $x[2]);
    $this->info('Писем '.$rows->count().', тему поправили у '.$fixed->count());
    $fixed->each(fn ($x) => $this->line($x[1]->short().' → '.$x[2]->short().' | '.$line($x[0])));
})->purpose('Письма поставщиков по темам и поправки сотрудников');

/*
 * Разово (10.11.2026): разборы писем, по которым сотрудник уже сдвинул шаг, и разборы ушедших сделок — разобраны. Дальше это
 * делает `Offers\Listeners\CloseReviews` на каждый шаг и ответ поставщику.
 */
Artisan::command('deals:close-stale-reviews {--dry}', function () {
    $stale = ReplyReview::pending()->with(['deal', 'offer', 'message'])->get()->filter(function ($r) {
        if ($r->deal?->state !== DealState::Active) {
            return true;
        }

        $staff = User::withRole(Role::Admin, Role::Moderator)->select('id');

        // Те же правила, что у `Offers\Listeners\CloseReviews`: сотрудник сдвинул шаг или ответил в той же ветке после письма.
        return OfferEvent::where('offer_id', $r->offer_id)->where('type', OfferEventType::StageEntered)
            ->where('created_at', '>', $r->created_at)->where('payload->track', 'sale')->whereIn('user_id', $staff)->exists()
            || ($r->message && Message::where('thread_id', $r->message->thread_id)->where('direction', 'out')
                ->where('date_at', '>', $r->message->date_at)->whereIn('created_by', $staff)->exists())
            // Ответ сотрудника из своей почты с копией на наш ящик и «Спасибо» / «Принято» (23.11.2026, Совкомбанк).
            || ($r->message && Message::where('thread_id', $r->message->thread_id)->where('direction', 'in')->where('date_at', '>', $r->message->date_at)
                ->get()->contains(fn (Message $m) => \App\Offers\Listeners\CloseReviews::staffSender($m) !== null))
            || ($r->message && \App\Offers\InsurerReplies::isThanks($r->message) && ! \App\Offers\InsurerReplies::hasFiles($r->message));
    });
    foreach ($stale as $r) {
        $this->line($r->id.' сделка '.$r->deal_id.' '.$r->offer?->number.' '.$r->created_at->format('d.m H:i').' '.($r->deal?->state->value ?? '—'));
    }
    $this->info(($this->option('dry') ? 'Закрыл бы: ' : 'Закрыто: ').$stale->count());
    if (! $this->option('dry') && $stale->isNotEmpty()) {
        ReplyReview::whereIn('id', $stale->pluck('id'))->update(['state' => ReplyReview::DONE, 'done_at' => now()]);
    }
})->purpose('Закрыть разборы писем, по которым шаг уже сдвинули');

/*
 * Разово (10.11.2026, владелец: «реквизиты требовать сразу, как взял в работу»; идущим — с уведомлением): сделки, где менеджер
 * уже согласился, а покупателя нет или он без данных, получают дело «Укажите покупателя» (`AskBuyer`), как новые после «Беру в
 * работу». На шаге «Нет реквизитов» и оплаты — нет: там покупателя просит сам шаг.
 */
Artisan::command('deals:ask-buyers {--dry}', function (\App\Offers\Actions\AskBuyer $ask) {
    $deals = $ask->sweep(! $this->option('dry'));
    foreach ($deals as $d) {
        $this->line($d->id.' '.$d->offer->number.' '.$d->offer->titleWithYear().', '.$d->buyer->shortName().', '.$d->offer->stage()->name.': '.$d->buyerGap());
    }
    $this->info(($this->option('dry') ? 'Поставил бы: ' : 'Поставил молча: ').$deals->count());
})->purpose('Дело «Укажите покупателя» всем согласованным без покупателя — молча (`AskBuyer::sweep`)');

Artisan::command('tabs:index {--force : собрать, даже если только что собирали}', function () {
    $t = microtime(true);
    // Задача после события только что собрала индекс — второй раз подряд не собираем (11.12.2026).
    if (! $this->option('force') && \App\Offers\TabIndex::fresh(60)) {
        $this->info('Раскладка свежая, пропуск');
    } else {
        \App\Offers\TabIndex::rebuild(wait: 60);
        $this->info('Раскладка вкладок собрана за '.round(microtime(true) - $t, 2).' с');
    }
    // Подстраховка заморозок менеджеров (01.12.2026, `Offers\Debts`): погашенные — снять.
    $lifted = rescue(fn () => app(\App\Offers\Debts\Actions\SettleFreezes::class)->sweep(), 0, report: true);
    $lifted && $this->info('Заморозок снято: '.$lifted);
})->purpose('Собрать раскладку вкладок (offer_tab_index)');

Artisan::command('letters:close-old {--dry : только список}', function (\App\Offers\Actions\CloseOldLetters $close) {
    if ($this->option('dry')) {
        foreach ($due = \App\Offers\Actions\CloseOldLetters::due() as $r) {
            $this->line($r->offer->claim_ref.' '.$r->message->date_at->format('d.m').' '.$r->topic()->short().': '.\Illuminate\Support\Str::limit(\App\Offers\InsurerReplies::words($r->message) ?: $r->message->files()->pluck('filename')->implode(', '), 110));
        }
        $this->info('Закроется писем: '.$due->count());

        return;
    }
    $this->info('Закрыто писем: '.$close());
})->purpose('Старые письма поставщиков без просьб по вывезенным машинам — закрыть');

Artisan::command('offers:archive-unsold {--dry : только список по поставщикам} {--limit=500}', function (\App\Offers\Actions\ArchiveUnsold $archive) {
    if ($this->option('dry')) {
        $due = \App\Offers\Actions\ArchiveUnsold::due()->with('vendor:id,name')->get(['offers.id', 'offers.vendor_id']);
        foreach ($due->countBy(fn ($o) => $o->vendor?->name ?? 'Без поставщика')->sortDesc() as $vendor => $n) {
            $this->line($vendor.': '.$n);
        }
        $this->info('Уйдёт в архив: '.$due->count());

        return;
    }
    $this->info('В архиве: '.$archive((int) $this->option('limit')));
})->purpose('«Без подтверждений» старше 14 дней без писем — в архив');

// Застрявший ход получения (22.12.2026, `PassTurnOnContact::stuck`): менеджер забирает сам, контакт видит, а ход наш и задачи ни у кого.
Artisan::command('deals:stuck-turns {--apply : отдать ход менеджеру (просьба и сообщение в чат), без него — список}', function () {
    foreach (\App\Offers\PassTurnOnContact::stuck() as $deal) {
        $this->line($deal->offer->number.' '.$deal->offer->titleWithYear().', '.$deal->buyer->shortName().', '.$deal->offer->stage()->name);
        $this->option('apply') && \App\Offers\PassTurnOnContact::shown($deal);
    }
})->purpose('Сделки на получении, где ход застрял у нас');

// Задача и «Ход сделки» говорят одно (22.12.2026, `Workflow\Now`): по каждой открытой задаче рисует окно машины глазами исполнителя и
// ищет в текущем шаге её дело (`data-now`) и живую кнопку. Промахи — таблицей; есть промахи — код 1. Гонять перед выкладкой правок хода
// сделки. Только читает.
Artisan::command('tasks:audit {--kind= : только этот вид} {--show : и ровные строки} {--nightly : все виды по одному процессу, промахи — владельцу}', function (\App\Tasks\Audit $audit) {
    // Каждую ночь на проде (27.12.2026: у Лизы четыре «Ответить про вывоз» из пяти стояли без кнопки, узнали случайно). Вид — своим
    // процессом: окна всех задач разом не влезают в память.
    if ($this->option('nightly')) {
        // Без свежей раскладки каждое окно считало бы вкладки всех сделок само (полминуты на окно).
        Artisan::call('tabs:index', ['--force' => true]);
        $misses = [];
        foreach (\App\Tasks\Task::open()->staff()->whereNotNull('offer_id')->distinct()->pluck('kind')->map(fn ($k) => $k instanceof \App\Tasks\Kind ? $k->value : $k) as $kind) {
            $run = rescue(fn () => \Illuminate\Support\Facades\Process::path(base_path())->timeout(600)->run([PHP_BINARY, 'artisan', 'tasks:audit', '--kind='.$kind]), report: true);
            $bad = array_values(array_filter(explode("\n", (string) $run?->output()), fn ($l) => str_starts_with($l, '✗')));
            array_push($misses, ...array_map(fn ($l) => trim(mb_substr($l, 1)), $bad));
            ! $bad && (! $run || $run->failed()) && $misses[] = $kind.': проверка не прошла';
        }
        array_map(fn ($l) => $this->line($l), $misses);
        $misses && \App\Telegram\Jobs\NotifyOwner::dispatch(new \App\Telegram\Messages\TasksAuditDigest($misses));
        $this->info('Промахов '.count($misses));

        return 0;
    }
    $rows = $audit($this->option('kind') ?: null);
    $bad = $rows->reject(fn ($r) => $r['ok']);
    foreach ($rows->groupBy('kind') as $kind => $list) {
        $this->line(sprintf('%-16s %3d, мимо %d', $kind, $list->count(), $list->reject(fn ($r) => $r['ok'])->count()));
    }
    foreach ($this->option('show') ? $rows : $bad as $r) {
        $this->line(($r['ok'] ? '  ' : '✗ ').$r['number'].' '.$r['key'].' — '.$r['why']);
    }
    $this->info('Задач по машинам '.$rows->count().', мимо шага '.$bad->count());

    return $bad->isEmpty() ? 0 : 1;
})->purpose('Проверить, что действие каждой задачи стоит в ходе сделки');

// Задачи (13.12.2026, `App\Tasks\Sync`): сверка со всем состоянием. Первый прогон после выкладки — `tasks:sync --silent` (не в
// миграции: гонка с воркерами), `--dry` — посмотреть по людям и откатить.
Artisan::command('tasks:sync {--dry : показать по людям и ничего не записать} {--silent : без пушей и живых обновлений}', function () {
    \App\Tasks\Sync::$silent = (bool) ($this->option('silent') || $this->option('dry'));
    $t = microtime(true);
    \Illuminate\Support\Facades\DB::beginTransaction();
    try {
        $first = \App\Tasks\Sync::full(true);
        $again = \App\Tasks\Sync::full(true);
        $this->info('Открыто '.$first['opened'].', закрыто '.$first['closed'].', обновлено '.$first['updated'].' за '.round(microtime(true) - $t, 2).' с');
        $this->line('Повторный прогон: открыто '.$again['opened'].', закрыто '.$again['closed'].', обновлено '.$again['updated']);
        $rows = \Illuminate\Support\Facades\DB::table('tasks')->join('task_user', 'task_user.task_id', '=', 'tasks.id')->join('users', 'users.id', '=', 'task_user.user_id')
            ->whereNull('tasks.done_at')->groupBy('users.name')->orderByRaw('count(*) desc')
            ->selectRaw("users.name, count(*) filter (where not tasks.quiet and tasks.kind <> 'manager') as staff, count(*) filter (where tasks.quiet) as quiet,
                count(*) filter (where tasks.kind = 'manager') as mgr, count(*) filter (where not tasks.quiet and tasks.due_at < now()) as late")->get();
        foreach ($rows as $r) {
            $this->line(sprintf('%-24s задач %3d, тихих %3d, менеджера %3d, просрочено %3d', $r->name, $r->staff, $r->quiet, $r->mgr, $r->late));
        }
        $orphans = \App\Tasks\Task::open()->whereDoesntHave('users')->count();
        $this->line('Задач без исполнителя: '.$orphans);
        $missing = \Illuminate\Support\Facades\DB::table('offer_tab_index as i')->where('i.kind', 'deal')->where('i.ours', true)->whereNotNull('i.todo')
            ->whereRaw("not coalesce((i.todo->>'quiet')::boolean, false)")
            ->whereRaw("i.todo->>'key' not in ('price-ask', 'consent', 'requisites-asked', 'gap:commission')")
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('tasks')->whereNull('tasks.done_at')->whereColumn('tasks.offer_id', 'i.offer_id'))->pluck('i.offer_id');
        $this->line('Сделок с нашим делом без задачи: '.$missing->count().($missing->isNotEmpty() ? ' ('.$missing->take(10)->implode(', ').')' : ''));
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\DB::rollBack();
        throw $e;
    }
    $this->option('dry') ? \Illuminate\Support\Facades\DB::rollBack() : \Illuminate\Support\Facades\DB::commit();
    $this->option('dry') && $this->warn('--dry: ничего не записано');
})->purpose('Сверить задачи с состоянием машин (App\\Tasks\\Sync)');
