<?php

namespace App\Notifications;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\PayLink;
use App\Billing\Invoice;
use App\Billing\Payment;
use App\Garage\Car;
use App\Http\Admin\MoneyController;
use App\Support\Ago;
use App\Support\Money;
use App\Support\Plural;
use App\Support\Surface;
use App\Telegram\Text;
use App\Users\User;
use Illuminate\Support\Str;

/**
 * Деньги по сделке: менеджеру — счёт выставлен, оплата принята или не поступила;
 * сотрудникам — менеджер сообщил об оплате. Менеджеру всегда, сотруднику — категория «Деньги».
 */
final class MoneyNotice extends Notice
{
    public function __construct(private string $title, private ?string $text, private string $path, private ?int $offerNumber = null, private bool $toStaff = false) {}

    /** @var array{title: string, lines: list<mixed>, button: string}|null */
    private ?array $telegram = null;

    private ?string $subject = null;

    /** Сотрудникам важна только заявленная оплата: её ждут подтвердить. */
    private bool $loud = false;

    private ?User $actor = null;

    /** Счёт за подбор (26.11.2026): сотрудникам — забота «Нет оплаты подбора», а не вкладки денег за ТС (`tabs`). */
    private bool $selection = false;

    /**
     * Чьё (`Responsibility::wants`, 26.11.2026, владелец: «Андрею мозг по оплатам за ТС не выносить»): деньги за подбор — «Ждём
     * оплату подбора», остальное — по вкладке машины.
     */
    public function tabs(): ?array
    {
        return $this->toStaff && $this->selection ? ['paying_fee'] : parent::tabs();
    }

    /** Строка ленты, которую заменяет уведомление: деньги по сделке — строка сделки, сотрудникам — счёт. */
    private function about(Invoice $i): self
    {
        $this->selection = $i->kind === \App\Billing\ChargeKind::Selection;
        $this->subject = match (true) {
            $this->toStaff => '/work/money/invoices/'.$i->id,
            $i->deal_id !== null => '/deals/'.$i->deal_id,
            default => null,
        };

        return $this;
    }

    public function subject(): string
    {
        return $this->subject ?? parent::subject();
    }

    /** Машина счёта — капсулой ленты и строкой Telegram (11.12.2026: текст — имя, машина в заголовок больше не пишется). */
    public function car(): ?string
    {
        return parent::car() ?? ($this->offerNumber ? \App\Offers\Offer::where('number', $this->offerNumber)->first()?->titleWithYear() : null);
    }

    /**
     * Менеджеру про его деньги — и в Telegram (вид задаёт фабрика); сотрудникам — тем сообщением, что уходило владельцу и
     * админам (`withTelegram`: «Сообщили об оплате» с «Поступила», «Перевести Альфе»…; 18.11.2026 — одно уведомление вместо двух).
     */
    public function toTelegram(): ?array
    {
        return $this->toStaff ? parent::toTelegram() : $this->telegram;
    }

    /**
     * Telegram-вид: событие с машиной в заголовке («Оплата по Kia Rio, 2021 принята»), VIN, суть, #номер (Telegram\Text).
     * Счёт без машины — заголовок со счётом.
     */
    private function tg(Invoice $i, string $withCar, string $withoutCar, string|array|null $line, string $button = 'Открыть сделку'): self
    {
        $offer = $i->deal?->offer ?? Car::ofInvoice($i)?->offer;
        $this->telegram = [
            'title' => $offer ? str_replace(':car', $offer->titleWithYear(), $withCar) : $withoutCar,
            'lines' => Text::lines($offer, ...(array) $line),
            'button' => $button,
        ];

        return $this;
    }

    private static function rest(Invoice $i): string
    {
        return $i->remaining() > 0 ? 'остаток '.Money::rub($i->remaining()) : 'счёт оплачен';
    }

    public static function invoiceIssued(Invoice $i): self
    {
        // Без срока и пояснений, как платить (18.11.2026, владелец: «убери сроки из уведомлений», «описания убери везде»).
        $when = '';

        // Со ссылкой — «Ссылка на оплату подбора 88 190 ₽» (17.11.2026, владелец: «кажется, что это счёт на машину»; `Billing\PayOffer`),
        // другой способ — наличные (18.11.2026: счёта за подбор нет, разве что запросили). Без ссылки (ТС от ПРАЙМ) — «Счёт за ТС № 197 на …».
        if (\App\Billing\PayOffer::linked($i)) {
            $what = \App\Billing\PayOffer::what($i);
            $sum = Money::rub(\App\Billing\PayOffer::amount($i));

            return (new self('Ссылка на оплату '.$what.' '.$sum.$when, $i->deal?->offer?->titleWithYear(), self::path($i, open: true), $i->deal?->offer?->number))
                ->tg($i, 'Оплата '.$what.': :car', 'Ссылка на оплату '.$what, $sum, 'Оплатить')
                ->about($i)->variant('invoice-issued', 'Ссылка на оплату');
        }

        return (new self(\App\Billing\PayOffer::line($i).$when, $i->deal?->offer?->titleWithYear(), self::path($i, open: true), $i->deal?->offer?->number))
            ->tg($i, $i->isDocument() ? 'Новый счёт по :car' : 'Ссылка на оплату по :car', \App\Billing\PayOffer::name($i), Money::rub($i->remaining()).$when)->about($i)->variant('invoice-issued', 'Счёт выставлен');
    }

    /** Расчёт по машине в гараже: счёт к оплате — ведёт на машину. */
    public static function garageInvoice(Invoice $i, Car $car): self
    {
        return (new self(\App\Billing\PayOffer::name($i).($i->isDocument() ? ' на ' : ' ').Money::exact($i->remaining()),
            $car->offer->titleWithYear(), $car->url(), $car->offer->number))
            ->tg($i, $i->isDocument() ? 'Новый счёт по :car' : 'Ссылка на оплату по :car', \App\Billing\PayOffer::name($i),
                Money::exact($i->remaining()), 'Открыть')->variant('garage-invoice', 'Расчёт по гаражу');
    }

    public static function paymentConfirmed(Payment $p): self
    {
        $i = $p->invoice;

        // За что и кто заплатил (22.12.2026, владелец: «кто кому заплатил вообще непонятно, за что и в какой форме»).
        $for = PaymentLines::forWhat($i);
        $who = explode(' → ', PaymentLines::route($i, $p)[0])[0];
        $how = PaymentLines::how($p, settled: false);

        return (new self('Оплата '.$for.' '.Money::rub($p->amount).' принята', implode('. ', [$who, $how, Str::ucfirst(PaymentLines::rest($i))]), self::path($i), $i->deal?->offer?->number))
            ->tg($i, 'Оплата '.$for.' по :car принята', 'Оплата '.$for.' принята', [Money::rub($p->amount).', '.PaymentLines::rest($i), $who, $how])->about($i)->variant('payment-confirmed', 'Оплата принята');
    }

    /**
     * Куда вести менеджера по счёту: «Расчёт» на странице сделки (19.10.2026 — отдельного расчёта больше нет; `$open` —
     * сразу шторка этого счёта) или машина в гараже.
     */
    private static function path(Invoice $i, bool $open = false): string
    {
        return Car::ofInvoice($i)?->url() ?? ($i->deal?->href() ?? '/deals/'.$i->deal_id).($open ? '?invoice='.$i->id : '').'#money';
    }

    public static function paymentRejected(Payment $p): self
    {
        $i = $p->invoice;

        return (new self('Оплата '.Money::rub($p->amount).' '.$i->byWhat().' не поступила', $p->reject_reason ?: 'Нужно проверить платёж и сообщить снова', self::path($i), $i->deal?->offer?->number))
            ->tg($i, 'Оплата по :car не поступила', 'Оплата '.$i->byWhat().' не поступила', Money::rub($p->amount).', '.mb_lcfirst($p->reject_reason ?: 'Нужно проверить платёж и сообщить снова'))->about($i)->variant('payment-rejected', 'Оплата не поступила');
    }

    public static function claimed(Payment $p, ?User $by = null): self
    {
        $i = $p->invoice;
        // Документ за менеджера приложил сотрудник (`PaymentSlipController`, 05.12.2026) — так и пишем, а не «менеджер сообщил».
        $staff = $by && $i->deal && $by->id !== $i->deal->buyer_id;
        // Люди — строками с ролью, машина — капсулой (11.12.2026, владелец: «двоеточие — это нейрослоп»).
        $what = ($staff ? 'Документ об оплате ' : 'Менеджер сообщил об оплате ').PaymentLines::forWhat($i).' '.Money::rub($p->amount);

        $notice = (new self($what, implode('. ', PaymentLines::claimed($p, $by)), Car::ofInvoice($i)?->crmUrl() ?? MoneyController::url($i), $i->deal?->offer?->number, true))->about($i);
        $notice->loud = true;
        $notice->actor = $staff ? $by : $i->deal?->buyer;

        return $notice->variant('claimed', 'Сообщили об оплате');
    }

    /**
     * Деньги пришли на Р.О.С. (Альфа с НДС, 10.10.2026, владелец: «надо срочно перекинуть альфе… это редко, но чтобы не
     * пропустили»): сотрудникам громко — сколько и кому перевести, ссылка на сделку с шагом «Перевод поставщику с Р.О.С.».
     */
    public static function rosReceived(Invoice $i): self
    {
        $deal = $i->deal;
        $sum = Money::rub((int) ($deal?->supplierCost() ?? $i->total));
        $from = $i->seller->short();
        $notice = (new self('Перевести '.$sum.' '.($deal?->offer?->vendor?->name ?? 'поставщику').' с '.$from, 'Оплачен счёт '.$from.' '.$i->label().', '.($deal?->offer?->titleWithYear() ?? $i->party->name),
            Surface::Crm->url('/work/deals/'.$i->deal_id), $deal?->offer?->number, true))->about($i);
        $notice->loud = true;

        return $notice->variant('ros-received', 'Перевести поставщику');
    }

    /** Оплатили по ссылке — менеджеру: его счёт закрылся или уменьшился сам. */
    public static function paidOnline(PayLink $link, Payment $p): self
    {
        $i = $p->invoice;

        return (new self('Оплачено по ссылке '.Money::rub($p->amount).' '.$i->byWhat(), $i->remaining() > 0 ? 'Остаток '.Money::rub($i->remaining()) : ($i->deal?->offer?->titleWithYear() ?? Car::ofInvoice($i)?->offer->titleWithYear()),
            self::path($i), $i->deal?->offer?->number))
            ->tg($i, 'Оплачено по ссылке: :car', 'Оплачено по ссылке '.$i->byWhat(), Money::rub($p->amount).', '.self::rest($i))->about($i)->variant('paid-online', 'Оплачено по ссылке');
    }

    /** Оплатили по ссылке — сотрудникам в «Деньги». */
    public static function paidOnlineStaff(PayLink $link, Payment $p): self
    {
        $i = $p->invoice;

        return (new self('Пришла оплата '.PaymentLines::forWhat($i).' '.Money::rub($p->amount), implode('. ', PaymentLines::received($p)),
            Car::ofInvoice($i)?->crmUrl() ?? MoneyController::url($i), $i->deal?->offer?->number, true))->about($i)->variant('paid-online-staff', 'Оплачено по ссылке, сотрудникам');
    }

    /** Банк отклонил оплату по ссылке — менеджеру: покупатель пытался, не вышло; почему — словами ЮKassa. */
    public static function declined(AcquiringPayment $a): self
    {
        $i = $a->link->invoice;
        $why = $a->cancelLabel() ?? 'отклонено';

        return (new self('Оплата по ссылке не прошла', Str::ucfirst($why).', '.$i->noun().', '.Money::rub($a->amount), self::path($i), $i->deal?->offer?->number))
            ->tg($i, 'Оплата по ссылке не прошла', 'Оплата по ссылке не прошла, '.$i->noun(), Money::rub($a->amount).', '.$why.'. Ссылка работает, можно оплатить ещё раз')->about($i)->variant('declined', 'Оплата по ссылке не прошла');
    }

    /** Переплата по ссылке или непробитый чек — сотрудникам в «Деньги». */
    public static function onlineTroubleStaff(AcquiringPayment $a, string $what): self
    {
        $i = $a->link->invoice;
        $title = $what === 'overpaid' ? 'Переплата по ссылке '.Money::rub($a->overpaid()).', '.$i->noun().', нужно вернуть' : 'Чек не пробился, оплата '.Money::rub($a->amount).', '.$i->noun();

        return (new self($title, $i->deal?->offer?->titleWithYear() ?? Car::ofInvoice($i)?->offer->titleWithYear(), \App\Http\Admin\MoneyController::url($i), $i->deal?->offer?->number, true))->about($i)->variant('online-trouble-staff', 'Сбой оплаты по ссылке');
    }

    /** «Оплатить» дважды подряд упало на стороне провайдера (`PayController::go`; `$who` — кто: ЮKassa, шлюз Сбера…): покупатели сейчас заплатить не могут. */
    public static function gatewayDown(string $error, string $who = 'ЮKassa'): self
    {
        return (new self($who.' не принимает оплату по ссылкам', Str::limit($error, 160), '/work/money', null, true))->variant('gateway-down', $who.' не принимает');
    }

    /** Из выписки пришли деньги, которые сами к счёту не легли. */
    public static function bankUnmatched(int $count, float $sum): self
    {
        return (new self($count === 1 ? 'Поступление без счёта на '.Money::rub($sum) : $count.' '.Plural::of($count, ['поступление', 'поступления', 'поступлений']).' без счёта на '.Money::rub($sum), null, '/settings/bank/statement', null, true))->variant('bank-unmatched', 'Поступление без счёта');
    }

    /** Просрочен счёт ПРАЙМ (сделка, гараж) — сотрудникам в «Деньги» CRM; счета парковки идут `ParkNotice`. */
    public static function overdue(Invoice $i): self
    {
        return (new self(match (true) { $i->isOwed() => 'Мы просрочили '.$i->label().', '.$i->party->name, $i->isDocument() => 'Просрочен счёт '.$i->label().', '.$i->party->name, default => 'Просрочена оплата подбора' }, Money::rub($i->remaining()), \App\Http\Admin\MoneyController::url($i), $i->deal?->offer?->number, true))->variant('overdue', 'Просрочен счёт');
    }

    public function label(): string
    {
        return $this->variantLabel() ?? 'Оплата';
    }

    public function title(): string
    {
        return $this->title;
    }

    public function text(): ?string
    {
        return $this->text ?: null;
    }

    public function href(): string
    {
        // Абсолютный адрес — гаражная машина: хост уже выбран, CRM к нему не приклеивать.
        return $this->toStaff && ! str_starts_with($this->path, 'http') ? Surface::Crm->url($this->path) : $this->path;
    }

    public function offerNumber(): ?int
    {
        return $this->offerNumber;
    }

    public function category(): string
    {
        return $this->toStaff ? 'money' : 'deals';
    }

    public function critical(): bool
    {
        return ! $this->toStaff;
    }

    /** Менеджеру — тема «Счета и оплаты» (`Categories::topics`); категория `deals` остаётся для почты. */
    public function topic(): string
    {
        return 'money';
    }

    public function important(): bool
    {
        // Сотрудникам звенит и висит только то, что ждёт их (заявленная оплата, перевести поставщику); остальное с Telegram — тихо.
        return $this->toStaff ? $this->loud : ($this->loud || parent::important());
    }

    public function actor(): ?User
    {
        return $this->actor;
    }
}
