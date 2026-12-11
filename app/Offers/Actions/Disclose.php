<?php

namespace App\Offers\Actions;

use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Chats\StepAsk;
use App\Live\Publisher;
use App\Live\Topics;
use App\Mail\Message;
use App\Notifications\DealInfoNotice;
use App\Notifications\YourTurnNotice;
use App\Offers\Binding;
use App\Offers\Deal;
use App\Offers\Disclosure;
use App\Offers\InsurerReplies;
use App\Offers\OfferEventType;
use App\Offers\ReplyReview;
use App\Offers\SigningLetter;
use App\Offers\SupplierInvoice;
use App\Support\Nav;
use App\Users\User;
use App\Vendors\DealFormat;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Outcome;
use App\Workflow\Requirement;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * «Показать менеджеру» (03.11.2026, владелец: «админ отмечает, что из этого показать, жмёт кнопку — и только тогда менеджеру
 * приходит уведомление и показывается ТОЛЬКО то, что выбрано»). Под замком сделки одной транзакцией: строка `Disclosure` с
 * выбранным (правленым), документам — «Видно менеджеру», ждущие разборы сделки — разобраны; галка шага — исход «поставщик
 * согласовал» / «ответ получен» / «просит реквизиты», который раньше жало письмо само (`OnInsurerReply`). После — показанное
 * сообщением в чат сделки (`toChat`), без пунктов и с шагом — «Ваш ход». «Ничего не показывать» — `dismiss`.
 */
final class Disclose
{
    // Альфа после оплаты (11.11.2026): «договор готов» и «запись подтверждена» — письмами. Свободное время — не галкой, а
    // шторкой слотов (`OfferSigningSlots`).
    private const EXITS = ['поставщик согласовал', 'ответ поставщика получен', 'договор готов', 'запись подтверждена'];

    /** Исход «просят реквизиты» (`Presets\Alfa::ASKS_REQUISITES`) — по письму, где их просят, а не по телефону. */
    private const REQUISITES = ['поставщик просит реквизиты'];

    public function __construct(private TakeExit $take) {}

    /**
     * @param  list<array{kind: string, value: string, media?: int}>  $items  сверенные `Disclosures::picked`
     * @return array{disclosure: ?Disclosure, moved: bool} показали и сдвинули ли шаг (галка шага устарела — не сдвигаем)
     */
    public function __invoke(Deal $deal, User $by, array $items, ?Outcome $step = null, ?int $invoice = null, ?Message $message = null, bool $card = false, ?string $lead = null): array
    {
        // Номер сотрудника поставщика менеджеру не уходит ни пунктом, ни текстом (`SupplierPhones`, 03.12.2026) — последняя стена.
        \App\Offers\SupplierPhones::guard($items);
        // Вопрос шага, что откроет показ (переход шага, `PassTurnOnContact`), придержан и уходит этим же сообщением (`StepAsk::hold`,
        // `claim`, 11.12.2026): одно событие — одно сообщение.
        return StepAsk::hold($deal->id, fn () => $this->show($deal, $by, $items, $step, $invoice, $message, $card, $lead));
    }

    /** @return array{disclosure: ?Disclosure, moved: bool} */
    private function show(Deal $deal, User $by, array $items, ?Outcome $step, ?int $invoice, ?Message $message, bool $card, ?string $lead): array
    {
        [$disclosure, $moved, $turn] = DB::transaction(function () use ($deal, $by, $items, $step, $invoice, $message, $card, $lead) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            // Показ одного письма из окна писем (16.11.2026) разбирает его и письма не новее него (17.11.2026, владелец по сделке 123:
            // «показано же менеджеру, зачем всё ещё висит „Показать менеджеру?“» — Альфа 14.11 просила коллегу прислать ПТС, а ответ
            // коллеги с ЭПТС 16.11 показали из окна); пришедшие после него ждут.
            // `card` — показ из карточки (контакт владельца): письма на разборе он не разбирает.
            $reviews = $card ? collect() : ReplyReview::pending()->where('deal_id', $deal->id)
                ->when($message, fn ($q) => $q->where(fn ($w) => $w->where('message_id', $message->id)
                    ->when($message->date_at, fn ($w) => $w->orWhereHas('message', fn ($m) => $m->where('date_at', '<=', $message->date_at)))))
                ->with('message')->get();
            $letters = $message ? collect([$message]) : $reviews->pluck('message')->filter();
            $files = array_filter(array_map(fn ($i) => $i['media'] ?? null, $items));
            // Счёт поставщика (`SupplierInvoice`): выбранный файлом (`$invoice` — шторка «Счёт поставщика») или, у галки шага на оплату
            // поставщику менеджером, отмеченные документы письма. Без счёта такой шаг не проходит.
            // Сделка уже на оплате, а счёт не показан (шаг прошёл сам по письму со счётом, 10.12.2026) — файлы письма тоже счёт.
            // Только файлы самих писем со счётом: ДКП ИНСАЙТа или фото, показанные на том же шаге, счётом не становятся.
            $billLetters = SupplierInvoice::invoiceLetters($letters)->pluck('id')->all();
            $billed = $invoice ? [$invoice] : ($step && SupplierInvoice::needs($deal, $step) ? $files
                : (! $step && ! $card && SupplierInvoice::awaited($deal, $letters)
                    ? Media::whereIn('id', $files)->get()->filter(fn (Media $m) => in_array((int) $m->getCustomProperty('letter'), $billLetters, true))->pluck('id')->all() : []));
            if (($invoice && ! in_array($invoice, $files, true)) || ($step && SupplierInvoice::needs($deal, $step) && $billed === [])) {
                throw ValidationException::withMessages(['disclose' => 'Без счёта поставщика менеджеру нечего оплатить']);
            }
            if ($billed) {
                $marked = Media::whereIn('id', $billed)->get()->each(fn (Media $m) => SupplierInvoice::mark($m))->keyBy('id');
                $items = array_map(fn ($i) => isset($i['media'], $marked[$i['media']]) ? ['value' => $marked[$i['media']]->name] + $i : $i, $items);
            }
            $disclosure = $items ? Disclosure::create(['deal_id' => $deal->id, 'items' => $items, 'message_ids' => $letters->pluck('id')->values()->all() ?: null, 'created_by' => $by->id, 'lead' => $lead]) : null;
            Media::whereIn('id', $files)->get()->each(fn (Media $m) => $m->setCustomProperty('managers', true)->save());
            // Показали телефон — контакт для получения у менеджера живой, из карточки (`ManagerView`, 25.11.2026).
            if (collect($items)->contains(fn ($i) => ($i['kind'] ?? null) === 'phone') && ! \App\Offers\ManagerView::sees($deal, \App\Offers\ManagerView::CONTACT)) {
                $deal->forceFill(['manager_sees' => [\App\Offers\ManagerView::CONTACT => now()->toDateTimeString()] + ($deal->manager_sees ?? [])])->save();
                // Ждал контакта на связи с владельцем — теперь ход менеджера и вопрос в чат (04.12.2026).
                \App\Offers\PassTurnOnContact::shown($deal);
            }
            $this->done($reviews, $by);
            $letter = $letters->max('id');
            $fits = $invoice ? $step?->stage_id === $deal->offer->position(Track::Sale)?->stage_id : $step?->is(self::stepExit($deal, $letters));
            $moved = $step && $fits && ($this->take)($deal->offer, $step, Actor::Staff, $by, $letter ? ['letter' => $letter] : []);
            // «Договор готов» письмом (11.11.2026, `SigningLetter`): адрес филиала — сделке, а филиал — вендору, если пуст.
            $moved && mb_strtolower(trim($step->label)) === 'договор готов' && self::keepOffice($deal, $letters);
            $disclosure && $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Показали менеджеру: '.$disclosure->summary()]);

            // Шаг оплаты поставщику, застрявший нашим ходом (20.11.2026, 7925/046/01102/26: в «Оплату счёта» вошли, когда гаражная
            // «платит менеджер» ещё не считалась оплатой поставщику, — ход встал наш, просьбы менеджеру нет): счёт показан — ход его.
            $asked = $billed && ! $moved ? $this->payTurn($deal) : null;

            return [$disclosure, (bool) $moved, $moved ? Requirement::where('deal_id', $deal->id)->whereNull('done_at')->latest('id')->first() : $asked];
        });
        self::publish($deal);
        if ($buyer = $deal->buyer) {
            // Показанное — сообщением в чат сделки; чата у менеджера нет — уведомлением, как раньше (с его ходом в нём же).
            // Показанное — сообщением в чат сделки, с вопросом шага, если он открылся (`claim`); чата нет — уведомлением.
            $chat = $disclosure && self::toChat($deal->fresh(['offer', 'buyer']), $disclosure, $turn, claim: true);
            if ($disclosure && ! $chat) {
                $buyer->notify(new DealInfoNotice($disclosure, $turn));
            } elseif ($turn) {
                $buyer->notify(new YourTurnNotice($turn->load('offer')));
            }
            // Новый ход — и кнопками в чате сделки (`StepAsk`), как на любом шаге: после сообщения с показанным.
            $turn && StepAsk::post($turn);
        }
        // Ответ на доп. просьбу показали — ход менеджера: «Беру в работу» / «Я передумал» (18.11.2026, `Offers\ExtraAsk`). Шаг сдвинулся
        // на согласие — его просьба с теми же кнопками уже ушла, второй не шлём.
        $disclosure && app(SettleExtraAsk::class)->shown($deal, notify: ! $turn);
        // Коллегам — строкой (18.11.2026): ответ поставщика ушёл менеджеру.
        $disclosure && \App\Notifications\Notify::toDeals(\App\Notifications\DealEventNotice::disclosed($deal->loadMissing('offer'), $by), $by);

        return ['disclosure' => $disclosure, 'moved' => $moved];
    }

    /** Счёт поставщика показан, а шаг оплаты ждёт нас — ход менеджера: «Оплатите», срок шага от сейчас. */
    private function payTurn(Deal $deal): ?Requirement
    {
        $offer = $deal->offer->unsetRelation('positions');
        $position = $offer->position(Track::Sale);
        if (! $position || $position->waits_for !== WaitsFor::Us || ! $deal->paysSupplierOn($position->stage)
            || Requirement::where('deal_id', $deal->id)->whereNull('done_at')->exists()) {
            return null;
        }
        $stage = $position->stage;
        $position->update(['waits_for' => null, 'deadline_at' => Binding::stageDeadline($offer, $deal, WaitsFor::Manager, $stage->deadlineFor($offer, now()), $stage)]);

        return Requirement::askFor($deal, $stage, $position);
    }

    /**
     * Показанное — сообщением «Администрации XCAR» в чат сделки (17.11.2026, владелец: «нажал „Показать менеджеру“ — ему в чат и
     * телегу ничего не пришло, должно же было»): сообщение менеджеру, ниже имя, телефон и адрес строками, документы и фото —
     * вложениями. Сообщение чата само уходит в ленту, пуш и Telegram с файлами (`Notify::chat`), отдельного `DealInfoNotice` нет.
     * Счёт поставщика, что `StepAsk` на шаге оплаты приложит сам, второй раз не прикладывается. Чат менеджеру закрыт — false.
     */
    public static function toChat(Deal $deal, Disclosure $disclosure, ?Requirement $turn = null, bool $claim = false): bool
    {
        $lead = $disclosure->lead;
        $offer = $deal->offer;
        if (! $offer || ! $offer->chatOpenFor($deal->buyer)) {
            return false;
        }
        $items = collect($disclosure->items ?? []);
        $texts = $items->where('kind', 'text')->map(fn ($i) => trim((string) $i['value']))->filter()->values();
        // Имя, телефон и адрес пунктами — только если их нет в тексте письма (11.12.2026: «Кузевов Сергей Игоревич +7(953)…» текстом
        // и следом те же имя и телефон строками).
        $known = mb_strtolower($texts->implode("\n"));
        $digits = (string) preg_replace('/\D+/', '', $known);
        $extra = $items->whereIn('kind', ['name', 'phone', 'address'])->map(fn ($i) => trim((string) $i['value']))->filter()
            ->reject(fn (string $v) => ($d = substr((string) preg_replace('/\D+/', '', $v), -10)) !== '' && strlen($d) >= 10
                ? str_contains($digits, $d) : str_contains($known, mb_strtolower($v)))->values();
        $lines = $texts->merge($extra)->values();
        // Вопрос шага этим же сообщением, если о нём ещё не спрашивали (`StepAsk::claim`): одно событие — одно сообщение.
        $ask = $claim ? StepAsk::claim($deal) : null;
        $files = $disclosure->files();
        // Счёт страховой прикладывает вопрос шага оплаты (`StepAsk::bill`) — здесь второй раз не прикладываем.
        $billTurn = $ask ?? $turn ?? Requirement::where('deal_id', $deal->id)->whereNull('done_at')
            ->where('stage_id', \App\Workflow\Position::where('offer_id', $deal->offer_id)->where('track', Track::Sale)->value('stage_id'))->latest('id')->first();
        if ($billTurn?->stage && $deal->paysSupplierOn($billTurn->stage)) {
            $bill = SupplierInvoice::shown($offer)->take(1)->pluck('id');
            $files = $files->reject(fn (Media $m) => $bill->contains($m->id))->values();
        }
        // Что это (25.11.2026, контакт для получения): голое «+7 988 …» в чате непонятно — первой строкой слово.
        if ($lead && $lines->isNotEmpty()) {
            $lines->prepend($lead);
        }
        if ($ask) {
            // Счёт страховой: «Привет, пришёл счёт от страховой на …» уже говорит, что пришло; «Счёт на оплату … во вложении» — лишнее.
            if ($deal->paysSupplierOn($ask->stage)) {
                $lines = $lines->map(fn ($l) => trim((string) preg_replace('/^Сч[её]т[^.\n]*во\s+вложении\.?\s*/iu', '', $l)))->filter()->values();
                $files = StepAsk::bill($ask)->concat($files)->values();
            }
            $lines->prepend(StepAsk::text($ask));
        }
        if ($lines->isNotEmpty() || $files->isNotEmpty()) {
            $said = app(PlatformMessage::class)(app(OpenChat::class)($offer, $deal->buyer, greet: false), $lines->implode("\n") ?: 'Документы по сделке', $ask, media: $files);
            // Какое сообщение — чтобы правка показа его заменила (`EditDisclosure`).
            $disclosure->forceFill(['chat_message_id' => $said->id])->save();
        }

        return true;
    }

    /** «Ничего не показывать»: письма разобраны, менеджеру — ничего. Под тем же замком, что и показ. */
    public function dismiss(Deal $deal, User $by): void
    {
        DB::transaction(function () use ($deal, $by) {
            Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            $this->done(ReplyReview::pending()->where('deal_id', $deal->id)->get(), $by);
        });
        self::publish($deal);
    }

    /**
     * Живое обновление (после коммита, `Publisher`): строка сделки в «Сделках» CRM и редактор, у менеджера — его сделка
     * (показали — блок «Информация по сделке» встаёт сам). Числа таб-бара CRM — заново.
     */
    public static function publish(Deal $deal): void
    {
        $live = app(Publisher::class);
        $live->rows(Topics::STAFF, ['/offers' => [$deal->offer->number]]);
        $live->refresh(Topics::STAFF, ['/offers/'.$deal->offer->number]);
        $deal->buyer_id && $live->refresh(Topics::user($deal->buyer_id), [$deal->href(), '/deals']);
        Nav::forgetStaffCounts();
    }

    /**
     * Какой исход предложить галкой: шаг ждёт поставщика, а у него — «поставщик согласовал» / «ответ поставщика получен» или,
     * когда письмо просит реквизиты, «поставщик просит реквизиты». Оптом и без писем — нет.
     *
     * @param  Collection<int, Message>  $letters
     */
    public static function stepExit(Deal $deal, Collection $letters): ?Outcome
    {
        // Шаг перечитывается только в действии (он меняется посреди запроса); на показ — уже загруженный: окно сделки
        // спрашивает исход дважды, и каждый раз это было пять запросов маршрута.
        $shown = ! app()->runningInConsole() && request()->isMethod('GET');
        $offer = $shown ? $deal->offer : $deal->offer->unsetRelation('positions');
        $stage = $offer->position(Track::Sale)?->stage;
        if ($letters->isEmpty() || $offer->vendor?->deal_format === DealFormat::Wholesale || $stage?->waits_for !== WaitsFor::Supplier) {
            return null;
        }
        // Ответ на доп. просьбу уже у менеджера, он решает (25.11.2026): новое письмо поставщика показываем, а этап под просьбой
        // не двигаем — ход сделки стоит до его решения.
        if (\App\Offers\ExtraAsk::holding($deal)?->phase() === \App\Offers\ExtraAsk::MANAGER) {
            return null;
        }
        $find = fn (array $labels) => $stage->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $x) => in_array(mb_strtolower(trim($x->label)), $labels, true));

        // Ждём счёт, а письмо с файлом — «Счёт от поставщика получен» (10.11.2026, 0790/046/11079/26: счёт пришёл, а шаг жали
        // отдельно и менеджер его не видел).
        // Счёт приходит только после нашего письма шага (реквизитов): письмо с файлом раньше него — не счёт (17.11.2026, CTTM
        // 5491/046/00861/26: ЭПТС от 16.11 встал «Счёт от поставщика получен», хотя реквизиты Альфе ещё не уходили).
        $position = $offer->position(Track::Sale);
        $sentAt = $stage->isLetterStep() ? $position?->letterAt() : null;
        $after = fn (Message $m) => ! $stage->isLetterStep() || ($sentAt && $m->date_at && $m->date_at->gt($sentAt));
        // Счёт (`SupplierLetters::isInvoice`) — в любом порядке с нашим письмом (11.12.2026, Prado: письмо шага не узнали, и счёт
        // не встал); просто файл — только после нашего письма.
        $billed = $letters->contains(fn (Message $m) => \App\Offers\SupplierLetters::isInvoice($m) || (InsurerReplies::hasFiles($m) && $after($m)))
            ? $stage->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $x) => SupplierInvoice::needs($deal, $x)) : null;

        return ($letters->contains(fn (Message $m) => InsurerReplies::asksRequisites($m)) ? $find(self::REQUISITES) : null) ?? $billed ?? $find(self::EXITS);
    }

    /** Галка шага отмечена сама там, где раньше шаг проходило письмо: в нём телефон или просьба реквизитов. */
    public static function stepByDefault(Outcome $exit, Collection $letters, ?Deal $deal = null): bool
    {
        return in_array(mb_strtolower(trim($exit->label)), self::REQUISITES, true)
            || (mb_strtolower(trim($exit->label)) === 'договор готов' && $letters->contains(fn (Message $m) => SigningLetter::ready($m)))
            || SupplierInvoice::needs($deal, $exit)
            || $letters->contains(fn (Message $m) => InsurerReplies::hasContact($m))
            // Доп. запрос до согласия (ПТС и осмотр, 20.11.2026, `Deal::needsPrecheck`): ответ показываем — и сразу спрашиваем
            // менеджера, одним нажатием: ПТС в его документы и в чат, «Берёте в работу?» следом.
            || ($deal && $exit->to?->asksConsent() && \App\Offers\ExtraAsk::holding($deal));
    }

    /** @param  Collection<int, Message>  $letters */
    public static function keepOffice(Deal $deal, Collection $letters): void
    {
        $office = $letters->filter(fn (Message $m) => SigningLetter::ready($m))->map(fn (Message $m) => SigningLetter::office($m))->filter()->last();
        if (! $office) {
            return;
        }
        $deal->signing_address || $deal->forceFill(['signing_address' => $office['address']])->save();
        $vendor = $deal->offer->vendor;
        if ($vendor && empty($vendor->signing_office['address'])) {
            $vendor->forceFill(['signing_office' => $office])->save();
        }
    }

    private function done(Collection $reviews, User $by): void
    {
        $reviews->isNotEmpty() && ReplyReview::finish($reviews, $by);
    }
}
