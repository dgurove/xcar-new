<?php

namespace App\Notifications;

use App\Billing\Payment;
use App\Mail\Message;
use App\Offers\Actions\ReviseBid;
use App\Offers\Bid;
use App\Offers\BidKind;
use App\Offers\Deal;
use App\Offers\ExtraAsk;
use App\Offers\ExtraWant;
use App\Offers\Offer;
use App\Support\Money;
use App\Support\Surface;
use App\Telegram\Text;
use App\Users\User;
use App\Workflow\Outcome;
use App\Workflow\Stage;
use Illuminate\Support\Str;

/**
 * Что произошло по сделке — админам в ленту, пушем и в Telegram (18.11.2026, начальник: «все уведомления по всем событиям по
 * сделкам — и когда мы действие сделали, и когда другие что-то сделали»): письмо поставщику ушло, доп. просьба, шаг сдвинул
 * коллега, менеджер нажал шаг, сделка открыта или отменена, новое подтверждение, оплата принята или отклонена. Своих действий
 * человек не получает (`Notify::toStaff`). Звенит и висит только то, что ждёт нас (`loud`), остальное уходит само.
 * Заголовок «кто: что — машина»: капсула берёт «кто: что» (`brief`) и машину (`car`).
 */
final class DealEventNotice extends Notice
{
    private function __construct(
        private Offer $offer,
        private string $key,
        private string $label,
        private string $what,
        private ?string $line,
        private string $cat,
        private ?User $by,
        private bool $loud = false,
        private ?string $path = null,
        // Строки Telegram вместо `Text::lines` (письмо поставщику: кому, машина, убыток, текст, вложения).
        private ?array $tg = null,
        // Имя уже в заголовке («Алина Ходасевич отправлено письмо»), строкой ниже его нет.
        private bool $named = false,
    ) {}

    /**
     * Наше письмо по сделке ушло; доп. просьба — своими словами. Каждое — своим уведомлением (10.12.2026, владелец про сводку
     * «Письма поставщикам: 3 письма»: «непонятно, чего хочет; надо по отдельности — кто отправил, кому, что в нём, какой номер
     * убытка»): заголовок «Алина Ходасевич отправлено письмо» (11.12.2026, владелец: без двоеточия, вендора, VIN и слова
     * «Убыток»), строки — кому, машина, номер убытка, текст, вложения; «Открыть» — само письмо в окне писем машины. Только
     * сотрудникам (`Notify::toDeals`): убыток менеджеру не уходит.
     */
    public static function ourLetter(Offer $offer, Message $letter, ?User $by): self
    {
        $letter->loadMissing(['addresses', 'attachments']);
        $offer->loadMissing('vendor');
        $extra = trim((string) ($letter->requests['text'] ?? ''));
        $words = Str::limit(trim((string) $letter->shownText()), 600);
        $to = $letter->addressesOfKind(\App\Mail\AddressKind::To)->pluck('email')->filter()->implode(', ');
        $files = $letter->files()->pluck('filename')->filter()->values();
        // «Алина Ходасевич отправлено письмо» — имя без склонения, без рода (пола в CRM нет).
        $what = $extra !== '' ? 'отправлена доп. просьба' : 'отправлено письмо';
        $body = $extra !== '' ? $extra : ($words ?: (string) $letter->subject);
        $ref = $offer->claim_ref;
        // Лента — одной строкой: кому, номер убытка, слова письма (переносы — пробелом); машина — капсулой.
        $line = Str::limit(implode(', ', array_filter([
            $to !== '' ? 'Кому: '.$to : null,
            $ref,
            trim((string) preg_replace('/\s+/u', ' ', $body)),
        ])), 300);
        $tg = array_values(array_filter([
            $to !== '' ? 'Кому: '.$to : null,
            $offer->titleWithYear(),
            $ref ? new \Illuminate\Support\HtmlString('<code>'.e($ref).'</code>') : null,
            $body,
            $files->isNotEmpty() ? 'Вложения: '.$files->implode(', ') : null,
        ]));

        return new self($offer, $extra !== '' ? 'extra-ask' : 'our-letter', $extra !== '' ? 'Доп. просьба поставщику' : 'Письмо поставщику ушло',
            $what, $line, 'our_mail', $by,
            path: '/offers/'.$offer->number.'?window='.rawurlencode('/offers/'.$offer->number.'/letters?at='.$letter->id), tg: $tg, named: true);
    }

    /** Менеджер сам попросил «Доп. запрос…» (27.11.2026, `Offers\ExtraWant`) — громко: ждёт наше письмо. */
    public static function extraWanted(Deal $deal, ExtraAsk $ask, User $manager): self
    {
        return new self($deal->offer, 'extra-want', 'Менеджер просит доп. запрос', 'Просит запросить '.ExtraWant::words($ask, lower: true), $ask->comment,
            'managers', $manager, loud: true, path: self::dealPath($deal));
    }

    /**
     * Менеджер приложил ещё документ об оплате после пройденного шага оплаты (18.12.2026, `AddPaymentProof`) — громко: его ждёт
     * поставщик, переслать — наше дело. Приложил сотрудник за менеджера — тихо.
     */
    public static function paymentProofAdded(Deal $deal, User $by): self
    {
        $manager = $deal->buyer_id === $by->id;

        return new self($deal->offer, 'payment-proof', 'Новый документ об оплате', 'Новый документ об оплате', null,
            $manager ? 'managers' : 'deals', $by, loud: $manager, path: self::dealPath($deal));
    }

    /** Запланированное письмо поставщику не ушло (27.11.2026, `Offers\PlannedLetters`) — громко: написать руками. */
    public static function plannedFailed(Deal $deal, string $why): self
    {
        return new self($deal->offer, 'planned-failed', 'Запланированное письмо не ушло', 'Запланированное письмо поставщику не ушло', $why,
            'deals', null, loud: true, path: self::dealPath($deal));
    }

    /** Шаг сделки сдвинул сотрудник: «Шаг «Оплата получена», дальше «Подписание»», имя строкой ниже. */
    public static function stageMoved(Deal $deal, Stage $to, ?Outcome $exit, User $by): self
    {
        return new self($deal->offer, 'stage', 'Шаг сделки сдвинули', self::step($exit, $to), null, 'deals', $by, path: self::dealPath($deal));
    }

    /** Менеджер нажал шаг, после которого ждём его или поставщика (ход наш — `OurTurnNotice`). */
    public static function managerStep(Deal $deal, Stage $to, ?Outcome $exit, User $manager): self
    {
        return new self($deal->offer, 'manager-step', 'Менеджер нажал шаг', self::step($exit, $to), null, 'managers', $manager, path: self::dealPath($deal));
    }

    /**
     * Ждёт письмо поставщику о вывозе (23.11.2026, Совкомбанк, `Logistics\PickupLetters`): назначили день вывоза или ТС забрали.
     * Громко — дело наше; у черновика сделки ещё нет — ссылка на машину.
     */
    public static function pickupLetter(Offer $offer, string $title, ?User $by): self
    {
        return new self($offer, 'pickup-letter', $title, mb_strtolower(mb_substr($title, 0, 1)).mb_substr($title, 1), null, 'deals', $by, loud: true,
            path: Notice::dealPathOr($offer, '/offers/'.$offer->number.'#pickup'));
    }

    /** Сделка открыта: подтверждение принято или машину отдали. */
    public static function dealOpened(Deal $deal, ?User $by): self
    {
        $who = $deal->buyer?->shortName() ?? 'аукцион';

        return new self($deal->offer, 'opened', 'Сделка открыта', 'Сделка открыта, менеджер '.$who.($deal->amount ? ', '.Money::rub((int) $deal->amount) : ''), null, 'deals', $by,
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
        return new self($deal->offer, 'supplier-vat', 'НДС поставщика', $title, implode('. ', $lines), 'deals', null, loud: $loud, path: self::dealPath($deal),
            tg: Text::lines($deal->offer, ...$lines));
    }

    /**
     * Схема сделки сменилась сама — за письмом или документом поставщика (`SchemeFollowsVat`) или плательщиком его счёта
     * (`SupplierInvoicePayer`), 21.12.2026: раньше только строкой в «Историю». Заголовок «Через Р.О.С. → Напрямую», строкой — почему;
     * вернуть — «Кому платит покупатель» в деньгах сделки (выбор человека схему закрепляет).
     */
    public static function schemeAuto(Deal $deal, \App\Offers\DealScheme $from, \App\Offers\DealScheme $to, string $why): self
    {
        $lines = ['Схему сменили '.$why, 'Вернуть можно в деньгах сделки, строкой «Кому платит покупатель»'];

        return new self($deal->offer, 'scheme-auto', 'Схема сделки', $from->label().' → '.$to->label(), implode('. ', $lines), 'deals', null,
            path: self::dealPath($deal), tg: Text::lines($deal->offer, ...$lines));
    }

    /** Сделка отменена; сам менеджер («Отказываюсь») — громко: машину снова продавать. */
    public static function dealCancelled(Deal $deal, ?User $by): self
    {
        $himself = $by && $deal->buyer_id === $by->id;

        return new self($deal->offer, 'cancelled', 'Сделка отменена', $himself ? 'Отказ от сделки, сделка отменена' : 'Сделка отменена', null,
            $himself ? 'managers' : 'deals', $by, loud: $himself, path: self::dealPath($deal));
    }

    /** «Показать менеджеру»: ответ поставщика ушёл менеджеру. */
    public static function disclosed(Deal $deal, User $by): self
    {
        return new self($deal->offer, 'disclosed', 'Показали менеджеру', 'Ответ поставщика показан менеджеру', null, 'deals', $by, path: self::dealPath($deal));
    }

    /** Отправленный менеджеру счёт или договор отозвали (19.11.2026). */
    public static function recalled(Deal $deal, string $what, User $by): self
    {
        return new self($deal->offer, 'recalled', $what.' отозван', $what.' отозван у менеджера', null, 'deals', $by, path: self::dealPath($deal));
    }

    /** Новое подтверждение менеджера. */
    public static function bidPlaced(Bid $bid, ?User $by): self
    {
        $bid->loadMissing('offer', 'user');

        // Внёс сотрудник (08.12.2026: вносят и модераторы, принимает админ) — за кого: «Себе» или менеджер; гаражное — словом, не «0 ₽».
        $what = $bid->isGarage() ? 'в гараж' : Money::rub((int) $bid->amount);
        $text = match (true) {
            $bid->isOurs() => 'Подтверждение себе '.$what,
            $by !== null && ! $by->is($bid->user) => 'Подтверждение '.$what.' за '.$bid->user->name,
            default => $bid->isGarage() ? 'Берёт в гараж' : 'Подтверждение '.$what,
        };

        return new self($bid->offer, 'bid', 'Новое подтверждение', $text, null, 'bids', $by ?? $bid->user,
            path: '/offers/'.$bid->offer->number);
    }

    /** Менеджер сам изменил своё подтверждение (22.11.2026, `ReviseBid`): «теперь в гараж» или «теперь 1 150 000 ₽». */
    public static function bidRevised(Bid $bid, BidKind $wasKind, ?int $was): self
    {
        $bid->loadMissing('offer', 'user');
        $now = $bid->kind === BidKind::Garage ? 'Теперь в гараж' : 'Теперь подтверждение '.Money::rub((int) $bid->amount);

        return new self($bid->offer, 'bid', 'Подтверждение изменено', $now.', было '.ReviseBid::word($wasKind, $was), null, 'bids', $bid->user,
            path: '/offers/'.$bid->offer->number);
    }

    /** Оплату приняли или отклонили. */
    public static function paymentDecided(Payment $p, bool $confirmed, ?User $by): self
    {
        $offer = $p->invoice->deal->offer;

        return new self($offer, $confirmed ? 'payment-confirmed' : 'payment-rejected', $confirmed ? 'Оплата принята' : 'Оплата отклонена',
            ($confirmed ? 'Оплата принята ' : 'Оплата отклонена ').Money::rub((int) $p->amount), $confirmed ? null : $p->reject_reason, 'money', $by,
            path: '/work/money/invoices/'.$p->invoice_id);
    }

    private static function step(?Outcome $exit, Stage $to): string
    {
        // «Алина Ходасевич: Оплата подбора» читали как «Алина оплатила подбор» (08.12.2026, владелец): шаг — словом «шаг».
        return $exit ? 'Шаг «'.trim($exit->label).'», дальше «'.$to->name.'»' : 'Сделка на шаге «'.$to->name.'»';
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
     * само событие, машина — капсулой и строкой Telegram, имя — началом текста. У письма имя в заголовке (`named`).
     */
    public function title(): string
    {
        return $this->named ? ($this->by?->shortName() ?? 'Система').' '.$this->what : Str::ucfirst($this->what);
    }

    public function text(): ?string
    {
        return $this->named ? $this->line : (implode(', ', array_filter([$this->by?->shortName(), $this->line])) ?: null);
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
        return ['title' => $this->title(), 'lines' => $this->tg ?? Text::lines($this->offer, $this->by?->shortName(), $this->line), 'button' => 'Открыть'];
    }
}
