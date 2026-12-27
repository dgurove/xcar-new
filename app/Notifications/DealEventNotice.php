<?php

namespace App\Notifications;

use App\Billing\Invoice;
use App\Billing\Payment;
use App\Mail\AddressKind;
use App\Mail\Message;
use App\Mail\Scope;
use App\Offers\Actions\ReviseBid;
use App\Offers\Bid;
use App\Offers\BidKind;
use App\Logistics\Transport;
use App\Offers\Deal;
use App\Offers\Disclosure;
use App\Offers\ExtraAsk;
use App\Offers\ExtraWant;
use App\Offers\Offer;
use App\Offers\SupplierNudge;
use App\Support\Ago;
use App\Support\Money;
use App\Support\Surface;
use App\Telegram\Text;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Outcome;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\WaitsFor;
use Illuminate\Support\Str;

/**
 * Что произошло по сделке — админам в ленту, пушем и в Telegram (18.11.2026, начальник: «все уведомления по всем событиям по
 * сделкам — и когда мы действие сделали, и когда другие что-то сделали»): письмо поставщику ушло, доп. просьба, шаг сдвинул
 * коллега, менеджер нажал шаг, сделка открыта или отменена, новое подтверждение, оплата принята или отклонена. Своих действий
 * человек не получает (`Notify::toStaff`). Звенит и висит только то, что ждёт нас (`loud`), остальное уходит само.
 * Заголовок — что случилось; строками (`lines`, 22.12.2026, владелец: «кто кому заплатил вообще непонятно», «куча лишней инфы, а
 * полезной нет») — суть и люди с ролью: «Менеджер …» (чья сделка), «Сотрудник …» (кто сделал), робот — «Автоматически»
 * (`PaymentLines::managerOf`, `by`). Те же строки — текстом ленты и пуша; машину и номер убытка Telegram добавляет сам.
 */
final class DealEventNotice extends Notice
{
    private function __construct(
        private Offer $offer,
        private string $key,
        private string $label,
        private string $what,
        /** @var list<?string> суть и люди с ролью; пустые выпадают */
        private array $lines,
        private string $cat,
        private ?User $by,
        private bool $loud = false,
        private ?string $path = null,
        // Строки Telegram вместо `Text::lines` (письмо поставщику: кому, машина, убыток, текст, вложения).
        private ?array $tg = null,
    ) {}

    /**
     * Наше письмо по сделке ушло; доп. просьба — своими словами. Каждое — своим уведомлением (10.12.2026, владелец про сводку
     * «Письма поставщикам: 3 письма»: «непонятно, чего хочет; надо по отдельности — кто отправил, кому, что в нём, какой номер
     * убытка»): заголовок «Письмо отправлено», строки «От:» и «Кому:», как в почте (22.12.2026, владелец выбрал сам — двоеточия тут его;
     * по «Письмо поставщику» без автора: «кто отправил? или нам отправили?»), слова письма, вложения, номер убытка (без VIN и слова
     * «Убыток»). «От:» есть всегда: письмо робота без автора — «XCAR, автоматически»; его напоминание (`SupplierNudge`) — своим
     * заголовком и с тем, на какое письмо нет ответа. «Открыть» — само письмо в окне писем машины. Только сотрудникам
     * (`Notify::toDeals`): убыток менеджеру не уходит.
     */
    public static function ourLetter(Offer $offer, Message $letter, ?User $by): self
    {
        $letter->loadMissing(['addresses', 'attachments']);
        $extra = trim((string) ($letter->requests['text'] ?? ''));
        $nudge = $extra === '' && SupplierNudge::isNudge($letter);
        $body = $extra !== '' ? $extra : (Str::limit(trim((string) $letter->shownText()), 600) ?: (string) $letter->subject);
        $files = $letter->files()->pluck('filename')->filter()->values();
        // Само уходит, только пока ответа нет; руками «дублируют» и после ответа — там этого не говорим.
        $asked = $nudge && ! $letter->created_by ? SupplierNudge::unanswered($letter) : null;
        $head = ['От: '.($by && ! $by->isSystem() ? $by->shortName() : 'XCAR, автоматически'), ($to = self::recipients($letter)) !== '' ? 'Кому: '.$to : null];
        $tail = [
            $asked ? 'Нет ответа на письмо от '.Ago::day($asked, true) : null,
            $files->isNotEmpty() ? 'Вложения: '.$files->implode(', ') : null,
        ];
        // Лента — одной строкой (переносы письма — пробелом), машина — капсулой; в Telegram машина стоит всегда, даже если письмо её называет.
        $line = [...$head, Str::limit(trim((string) preg_replace('/\s+/u', ' ', $body)), 180), ...$tail];
        $tg = array_values(array_filter([$offer->titleWithYear(), ...$head, $body, ...$tail, $offer->number ? Text::tag($offer) : null]));
        $what = match (true) {
            $extra !== '' => 'Доп. просьба отправлена',
            $nudge => 'Напоминание отправлено',
            default => 'Письмо отправлено',
        };

        return new self($offer, $extra !== '' ? 'extra-ask' : 'our-letter', $extra !== '' ? 'Доп. просьба поставщику' : 'Письмо поставщику ушло',
            $what, $line, 'our_mail', $by,
            path: '/offers/'.$offer->number.'?window='.rawurlencode('/offers/'.$offer->number.'/letters?at='.$letter->id), tg: $tg);
    }

    /** Кому письмо — названием поставщика; кого по адресу не узнали — адресом. */
    private static function recipients(Message $letter): string
    {
        return $letter->addressesOfKind(AddressKind::To)->pluck('email')->filter()
            ->map(fn ($email) => Vendor::forSender($email, Scope::Offers)?->name ?? $email)->unique()->implode(', ');
    }

    /** Менеджер сам попросил «Доп. запрос…» (27.11.2026, `Offers\ExtraWant`) — громко: ждёт наше письмо. */
    public static function extraWanted(Deal $deal, ExtraAsk $ask, User $manager): self
    {
        return new self($deal->offer, 'extra-want', 'Менеджер просит доп. запрос', 'Менеджер просит запросить '.ExtraWant::words($ask, lower: true), [$ask->comment, self::who($deal, $manager)],
            'managers', $manager, loud: true, path: self::dealPath($deal));
    }

    /**
     * Менеджер приложил ещё документ об оплате после пройденного шага оплаты (18.12.2026, `AddPaymentProof`) — громко: его ждёт
     * поставщик, переслать — наше дело. Приложил сотрудник за менеджера — тихо.
     */
    public static function paymentProofAdded(Deal $deal, User $by): self
    {
        $manager = $deal->buyer_id === $by->id;

        return new self($deal->offer, 'payment-proof', 'Новый документ об оплате', $manager ? 'Менеджер приложил документ об оплате' : 'Новый документ об оплате',
            [$manager ? 'Нужно переслать поставщику' : null, PaymentLines::managerOf($deal), PaymentLines::by($by, $deal)],
            $manager ? 'managers' : 'deals', $by, loud: $manager, path: self::dealPath($deal));
    }

    /** Запланированное письмо поставщику не ушло (27.11.2026, `Offers\PlannedLetters`) — громко: написать руками. */
    public static function plannedFailed(Deal $deal, string $why): self
    {
        return new self($deal->offer, 'planned-failed', 'Запланированное письмо не ушло', 'Запланированное письмо поставщику не ушло', [$why, 'Нужно написать самим', PaymentLines::managerOf($deal)],
            'deals', null, loud: true, path: self::dealPath($deal));
    }

    /** Шаг сделки сдвинул сотрудник: «Сделка перешла на шаг «Подписание»», строками — что пройдено, кого ждём, чья сделка, кто сдвинул. */
    public static function stageMoved(Deal $deal, Stage $to, ?Outcome $exit, User $by, ?WaitsFor $waits = null): self
    {
        return new self($deal->offer, 'stage', 'Шаг сделки сдвинули', self::step($to), [self::passed($exit), self::waits($waits), PaymentLines::managerOf($deal), PaymentLines::by($by, $deal)], 'deals', $by, path: self::dealPath($deal));
    }

    /** Менеджер нажал шаг, после которого ждём его или поставщика (ход наш — `OurTurnNotice`). */
    public static function managerStep(Deal $deal, Stage $to, ?Outcome $exit, User $manager, ?WaitsFor $waits = null): self
    {
        return new self($deal->offer, 'manager-step', 'Менеджер нажал шаг', self::step($to), [self::passed($exit), self::waits($waits), PaymentLines::managerOf($deal)], 'managers', $manager, path: self::dealPath($deal));
    }

    /**
     * Ждёт письмо поставщику о вывозе (23.11.2026, Совкомбанк, `Logistics\PickupLetters`): назначили день вывоза или ТС забрали.
     * Громко — дело наше; у черновика сделки ещё нет — ссылка на машину.
     */
    public static function pickupLetter(Offer $offer, string $title, ?User $by, ?Transport $trip = null): self
    {
        $deal = $offer->deal;
        $executor = $trip?->executor;
        $lines = [
            $offer->vendor ? 'Поставщик '.$offer->vendor->name : null,
            match (true) {
                $trip?->picked_at !== null => 'ТС забрали '.Ago::day($trip->picked_at, true),
                $trip?->pickup_at !== null => 'Заберут '.Ago::day($trip->pickup_at, true),
                default => null,
            },
            $executor && $executor->id !== $deal?->buyer_id ? 'Исполнитель '.$executor->shortName() : null,
            PaymentLines::managerOf($deal),
            $by && $by->id === $executor?->id ? null : PaymentLines::by($by, $deal),
        ];

        return new self($offer, 'pickup-letter', $title, $title, $lines, 'deals', $by, loud: true,
            path: Notice::dealPathOr($offer, '/offers/'.$offer->number.'#pickup'));
    }

    /** Поставщик отказал, а теперь снова отдаёт ТС (`Offers\SupplierBack`, 27.12.2026) — «Восстановить» на странице машины. */
    public static function supplierBack(Offer $offer, string $words): self
    {
        return new self($offer, 'supplier-back', 'Поставщик снова отдаёт ТС', 'Поставщик снова отдаёт ТС',
            [$offer->vendor ? $offer->vendor->name.': '.\Illuminate\Support\Str::limit($words, 160) : \Illuminate\Support\Str::limit($words, 160),
                'Сделку закрыли отказом, вернуть её можно кнопкой «Восстановить»'], 'deals', null, loud: true, path: '/offers/'.$offer->number);
    }

    /** Сделка открыта: подтверждение принято или машину отдали. */
    public static function dealOpened(Deal $deal, ?User $by): self
    {
        $what = $deal->isGarage() ? ', ТС в гараж' : ($deal->amount ? ', '.Money::rub((int) $deal->amount) : '');

        return new self($deal->offer, 'opened', 'Сделка открыта', 'Сделка открыта'.$what, [PaymentLines::managerOf($deal), PaymentLines::by($by, $deal)], 'deals', $by,
            path: self::dealPath($deal));
    }

    /**
     * НДС поставщика узнали из письма или документа (20.11.2026, `Offers\SupplierVat`): счёт за ТС пошёл за ним; оплаченный не
     * трогаем — громко, разобраться руками.
     */
    /**
     * НДС поставщика сменился сам или поставщик пишет поперёк выбора (21.12.2026, владелец по 1010580/2026: было «НДС поставщика Без
     * НДС по документу, счёт за ТС по нему» — ни что было, ни откуда): заголовок «НДС 22 % → без НДС», строками — откуда с цитатой,
     * чей выбор перебит, что со счётом. Открывает сделку: «Вернуть» и ответ — в её деньгах.
     *
     * @param  list<string>  $lines
     */
    public static function supplierVat(Deal $deal, string $title, array $lines, bool $loud): self
    {
        return new self($deal->offer, 'supplier-vat', 'НДС поставщика', $title, $lines, 'deals', null, loud: $loud, path: self::dealPath($deal));
    }

    /**
     * Схема сделки сменилась сама — за письмом или документом поставщика (`SchemeFollowsVat`) или плательщиком его счёта
     * (`SupplierInvoicePayer`), 21.12.2026: раньше только строкой в «Историю». Заголовок «Через Р.О.С. → Напрямую», строкой — почему;
     * вернуть — «Кому платит покупатель» в деньгах сделки (выбор человека схему закрепляет).
     */
    public static function schemeAuto(Deal $deal, \App\Offers\DealScheme $from, \App\Offers\DealScheme $to, string $why): self
    {
        $lines = ['Схему сменили '.$why, 'Вернуть можно в деньгах сделки, строкой «Кому платит покупатель»'];

        return new self($deal->offer, 'scheme-auto', 'Схема сделки', $from->label().' → '.$to->label(), $lines, 'deals', null,
            path: self::dealPath($deal));
    }

    /** Сделка отменена; сам менеджер («Отказываюсь») — громко: машину снова продавать. */
    public static function dealCancelled(Deal $deal, ?User $by): self
    {
        $himself = $by && $deal->buyer_id === $by->id;
        // Почему: причина отказа (`RefuseDeal::mark`), отказ поставщика; менеджер сам — на каком шаге его спросили.
        $stage = $himself ? Requirement::where('deal_id', $deal->id)->with('stage')->latest('id')->first()?->stage?->name : null;
        $why = match (true) {
            filled($deal->close_note) => Str::ucfirst($deal->close_note),
            $deal->declinedBySupplier() => 'Поставщик отказал',
            $stage !== null => 'Отказ на шаге «'.$stage.'»',
            default => null,
        };

        return new self($deal->offer, 'cancelled', 'Сделка отменена', $himself ? 'Менеджер отказался от сделки' : 'Сделка отменена', [$why, PaymentLines::managerOf($deal), PaymentLines::by($by, $deal)],
            $himself ? 'managers' : 'deals', $by, loud: $himself, path: self::dealPath($deal));
    }

    /** «Показать менеджеру»: ответ поставщика ушёл менеджеру — что именно, какому. */
    public static function disclosed(Deal $deal, User $by, ?Disclosure $shown = null): self
    {
        $what = trim((string) $shown?->summary());

        return new self($deal->offer, 'disclosed', 'Показали менеджеру', 'Менеджеру показали ответ поставщика',
            [$what !== '' ? Str::limit((string) preg_replace('/\s+/u', ' ', $what), 200) : null, PaymentLines::managerOf($deal), PaymentLines::by($by, $deal)], 'deals', $by, path: self::dealPath($deal));
    }

    /** Отправленный менеджеру счёт или договор отозвали (19.11.2026). */
    public static function recalled(Deal $deal, string $what, User $by): self
    {
        return new self($deal->offer, 'recalled', $what.' отозван', $what.' отозван у менеджера', [PaymentLines::managerOf($deal), PaymentLines::by($by, $deal)], 'deals', $by, path: self::dealPath($deal));
    }

    /** Менеджер сам выставил счёт-договор за подбор (27.12.2026, `IssueFeeContract`). */
    public static function feeContract(Deal $deal, Invoice $invoice, User $manager): self
    {
        return new self($deal->offer, 'fee-contract', 'Счёт-договор за подбор', 'Менеджер выставил счёт-договор за подбор',
            [$invoice->party->shortTitle(), Money::rub($invoice->total), self::who($deal, $manager)], 'deals', $manager, path: self::dealPath($deal));
    }

    /** Новое подтверждение менеджера. */
    public static function bidPlaced(Bid $bid, ?User $by): self
    {
        $bid->loadMissing('offer', 'user');

        // Внёс сотрудник (08.12.2026: вносят и модераторы, принимает админ) — и он, и менеджер строками; «Себе» — без менеджера;
        // гаражное — словом, не «0 ₽».
        $what = $bid->isGarage() ? 'в гараж' : Money::rub((int) $bid->amount);

        return new self($bid->offer, 'bid', 'Новое подтверждение', $bid->isOurs() ? 'Подтверждение себе '.$what : 'Новое подтверждение '.$what, self::bidders($bid, $by), 'bids', $by ?? $bid->user,
            path: '/offers/'.$bid->offer->number);
    }

    /** Менеджер сам изменил своё подтверждение (22.11.2026, `ReviseBid`): «теперь в гараж» или «теперь 1 150 000 ₽». */
    public static function bidRevised(Bid $bid, BidKind $wasKind, ?int $was): self
    {
        $bid->loadMissing('offer', 'user');
        $now = $bid->kind === BidKind::Garage ? 'теперь в гараж' : 'теперь '.Money::rub((int) $bid->amount);

        return new self($bid->offer, 'bid', 'Подтверждение изменено', 'Подтверждение изменено, '.$now, ['Было '.ReviseBid::word($wasKind, $was), ...self::bidders($bid, null)], 'bids', $bid->user,
            path: '/offers/'.$bid->offer->number);
    }

    /** Оплату приняли или отклонили. */
    public static function paymentDecided(Payment $p, bool $confirmed, ?User $by): self
    {
        $i = $p->invoice;
        $for = PaymentLines::forWhat($i);
        $sum = Money::rub((int) $p->amount);

        return new self($i->deal->offer, $confirmed ? 'payment-confirmed' : 'payment-rejected', $confirmed ? 'Оплата принята' : 'Оплата отклонена',
            $confirmed ? 'Пришла оплата '.$for.' '.$sum : 'Оплата '.$for.' '.$sum.' не поступила',
            $confirmed ? PaymentLines::received($p, $by)
                : [$p->reject_reason, PaymentLines::holder($i), PaymentLines::how($p, settled: false), PaymentLines::manager($i), PaymentLines::by($by, $i->deal)],
            'money', $by, path: '/work/money/invoices/'.$p->invoice_id);
    }

    private static function step(Stage $to): string
    {
        // «Алина Ходасевич: Оплата подбора» читали как «Алина оплатила подбор» (08.12.2026, владелец): шаг — словом «шаг».
        return 'Сделка перешла на шаг «'.$to->name.'»';
    }

    private static function passed(?Outcome $exit): ?string
    {
        return $exit ? 'Пройдено «'.trim($exit->label).'»' : null;
    }

    private static function waits(?WaitsFor $waits): ?string
    {
        return $waits === null || $waits === WaitsFor::Nobody ? null : $waits->label();
    }

    /** Чья сделка; без менеджера в связи — кто сделал. */
    private static function who(Deal $deal, User $by): ?string
    {
        return PaymentLines::managerOf($deal) ?? PaymentLines::by($by);
    }

    /** @return list<?string> чьё подтверждение и кто внёс за него */
    private static function bidders(Bid $bid, ?User $by): array
    {
        return [$bid->isOurs() || ! $bid->user ? null : 'Менеджер '.$bid->user->shortName(),
            $by && ($bid->isOurs() || ! $by->is($bid->user)) ? PaymentLines::by($by) : null];
    }

    private static function dealPath(Deal $deal): string
    {
        return '/work/deals/'.$deal->id;
    }

    public function kind(): string
    {
        return 'DealEventNotice:'.$this->key;
    }

    public function label(): string
    {
        return $this->label;
    }

    /**
     * Без «Имя: что, машина» (11.12.2026, владелец: «двоеточие — это нейрослоп»; имя — строкой ниже, пола в CRM нет): заголовок —
     * само событие, машина — капсулой и строкой Telegram, люди — строками с ролью.
     */
    public function title(): string
    {
        return Str::ucfirst($this->what);
    }

    public function text(): ?string
    {
        return Str::limit(implode('. ', array_map(fn ($l) => rtrim((string) $l, '. '), array_filter($this->lines, fn ($l) => filled($l)))), 300) ?: null;
    }

    public function href(): string
    {
        $path = $this->path ?? '/offers/'.$this->offer->number;

        return str_starts_with($path, '/work/') ? $path : Surface::Crm->url($path);
    }

    /** Открыл машину или сделку — строка прочитана. */
    public function subject(): string
    {
        return $this->path && str_starts_with($this->path, '/work/deals/') ? $this->path : '/offers/'.$this->offer->number;
    }

    public function offerNumber(): ?int
    {
        return $this->offer->number;
    }

    public function car(): ?string
    {
        return $this->offer->titleWithYear();
    }

    public function actor(): ?User
    {
        return $this->by;
    }

    public function category(): string
    {
        return $this->cat;
    }

    public function important(): bool
    {
        return $this->loud;
    }

    public function toTelegram(): ?array
    {
        return ['title' => $this->title(), 'lines' => $this->tg ?? Text::lines($this->offer, ...array_values($this->lines)), 'button' => 'Открыть'];
    }
}
