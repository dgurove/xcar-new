<?php

namespace App\Billing\Acquiring;

use App\Billing\ChargeKind;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Payment;
use App\Billing\Seller;
use App\Garage\Car;
use App\Live\Publisher;
use App\Live\Topics;
use App\Search\Term;
use App\Support\Ago;
use App\Support\FastAttributes;
use App\Support\Money;
use App\Support\Surface;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Ссылка на оплату счёта: наша, постоянная (`/pay/{code}`), отдаётся плательщику как есть. За ней —
 * попытки у провайдера (`AcquiringPayment`): каждое «Оплатить» берёт свежую или заводит новую, так что
 * ссылка не протухает вместе со страницей оплаты. У счёта открыта одна ссылка.
 */
#[Fillable(['code', 'invoice_id', 'amount', 'payer_kind', 'payer_user_id', 'payer_name', 'payer_phone', 'payer_email', 'checkout_email', 'state', 'payment_id', 'paid_at', 'canceled_at', 'error', 'error_at', 'created_by', 'auto'])]
class PayLink extends Model
{
    use FastAttributes;

    /** Ссылку завели, оплатили, отменили — вкладка «Ссылки» перечитывается у всех (18.10.2026). */
    protected static function booted(): void
    {
        static::saved(fn (self $l) => $l->wasRecentlyCreated || $l->wasChanged('state') ? app(Publisher::class)->refreshSoon(Topics::STAFF, ['/work/money']) : null);
    }

    protected $table = 'billing_pay_links';

    /**
     * Куда чек: почта, введённая на странице оплаты для этой оплаты (`checkout_email`), иначе известная от нас (`payer_email`).
     * Введённая не запоминается, пока не оплатили (02.12.2026, владелец): при оплате она переходит в `payer_email`.
     */
    public function receiptEmail(): ?string
    {
        return $this->checkout_email ?: $this->payer_email;
    }

    /** Без 0/O, 1/l/I: ссылку диктуют по телефону. */
    private const ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

    protected function casts(): array
    {
        return ['amount' => 'float', 'payer_kind' => PayerKind::class, 'state' => PayLinkState::class, 'paid_at' => 'datetime', 'canceled_at' => 'datetime', 'error_at' => 'datetime', 'auto' => 'bool'];
    }

    /**
     * Причины отмены попытки, при которых банк ничего не отклонял: плательщик бросил оплату или мы отозвали протухший QR
     * (11.12.2026, владелец про «ссылка не прошла» у брошенной оплаты: «я ваще нихера не понимаю»). Такая — «не оплатили», не отказ.
     */
    public const LEFT = ['expired_on_confirmation', 'canceled_by_merchant'];

    /**
     * Открытая ссылка, где с нас дело: банк отклонил последнюю попытку или оплата не открылась (`status` declined / error).
     * Брошенная оплата сюда не входит. Одна дверь для строк, точек и чисел «Оплат».
     */
    public function scopeFailed(Builder $q): Builder
    {
        $t = $this->getTable();
        $a = (new AcquiringPayment)->getTable();
        $left = implode(',', array_map(fn ($r) => "'".$r."'", self::LEFT));

        return $q->where($t.'.state', PayLinkState::Open->value)->where(fn ($w) => $w
            ->where(fn ($e) => $e->whereNotNull($t.'.error_at')->whereRaw("not exists (select 1 from {$a} a where a.link_id = {$t}.id and a.created_at >= {$t}.error_at)"))
            ->orWhereRaw("exists (select 1 from {$a} a where a.link_id = {$t}.id and a.id = (select max(b.id) from {$a} b where b.link_id = {$t}.id)
                and a.status = 'canceled' and coalesce(a.cancel_reason, '') not in ({$left}))"));
    }

    /**
     * Поиск ссылки на оплату — лупа «Ссылки» и шапка CRM: плательщик (двойные пробелы не мешают), код ссылки и счёт
     * (`Invoice::search`: плательщик, менеджер, ТС словами у ручной). `deep: false` — без счёта: в шапке счета уже
     * найдены своим запросом, второй раз весь `Invoice::search` вложенным EXISTS не нужен.
     */
    public function scopeSearch(Builder $q, string|Term $term, bool $deep = true): Builder
    {
        $t = Term::of($term);
        if ($t->blank()) {
            return $q;
        }
        $like = '%'.str_replace(' ', '%', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], self::squash($t->raw))).'%';

        return $q->where(fn ($s) => $s->where('billing_pay_links.payer_name', 'ilike', $like)
            ->orWhere('billing_pay_links.code', mb_strtolower($t->raw))
            ->when($deep, fn ($s) => $s->orWhereHas('invoice', fn ($i) => $i->search($t))));
    }

    public static function freshCode(): string
    {
        do {
            $code = '';
            foreach (str_split(random_bytes(12)) as $byte) {
                $code .= self::ALPHABET[ord($byte) % strlen(self::ALPHABET)];
            }
        } while (self::where('code', $code)->exists());

        return $code;
    }

    /** Страница оплаты открывается и без входа — демо-счёт по ссылке тоже виден. */
    /** Сумма ссылки по умолчанию: остаток к оплате, но не больше лимита одного платежа. */
    public static function defaultAmount(Invoice $invoice): float
    {
        $left = max(0, round($invoice->remaining() - $invoice->claimed(), 2));
        $max = (float) config('xcar.yookassa.max_amount');

        return $max > 0 ? min($left, $max) : $left;
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withoutGlobalScope('demo');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function payerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(AcquiringPayment::class, 'link_id')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->state === PayLinkState::Open;
    }

    public function url(): string
    {
        return Surface::Site->url('/pay/'.$this->code);
    }

    /**
     * Счёт, который платят по ссылке: наш (ПРАЙМ) к оплате по сделке или гаражу, шлюз подключён. Парковка (ИП),
     * вознаграждение от вендора, наши обязательства и демо — нет. Счёт сделки — только отправленный менеджеру
     * (`Invoice::isShownToManager`, 17.11.2026): до «Отправить менеджеру» ни ссылки, ни «Новая ссылка» в CRM, ни «Онлайн».
     * Одна дверь для `EnsurePayLink` и экранов; заводит ссылку `CreatePayLink`, он проверяет отправку сам.
     */
    public static function eligible(Invoice $invoice): bool
    {
        return $invoice->isShownToManager() && self::linkable($invoice);
    }

    /** Будет ли у счёта ссылка — без условия «отправлен менеджеру» (что напишем до отправки, `Billing\PayOffer`). */
    public static function linkable(Invoice $invoice): bool
    {
        return $invoice->state === InvoiceState::Issued && ! $invoice->isOwed() && ! $invoice->is_demo
            && $invoice->seller === Seller::Prime
            // Счёт ПРАЙМ за машину по сделке платят по счёту, без ссылки (Совкомбанк, 05.10.2026); ссылка — у подбора и доли.
            && ! ($invoice->deal_id && $invoice->kind === ChargeKind::Sale)
            // Подбор счётом-договором платят переводом (27.12.2026): открытая ссылка дала бы заплатить дважды.
            && ! $invoice->isFeeContract()
            && ($invoice->deal_id || $invoice->isService() || Car::ofInvoice($invoice)) && app(\App\Billing\Acquiring\Gateways::class)->online();
    }

    /** Адрес без схемы — так его читают и диктуют: «xcar.ru/pay/k3m…». */
    public function shortUrl(): string
    {
        return preg_replace('~^https?://~', '', $this->url());
    }

    /**
     * Что сейчас со ссылкой — одной строкой и тоном, для сотрудника и менеджера одинаково (05.10.2026: «непонятно,
     * оплатили или нет»): по последней попытке видно, открывал ли плательщик оплату и чем кончилось.
     *
     * @return array{string, ?string}
     */
    public function stateLine(): array
    {
        [$key, $at, $last] = $this->status();
        $when = fn () => Ago::day($at, true);

        return match ($key) {
            'paid' => ['оплачено '.Ago::day($at), 'open'],
            'canceled' => ['отменена', 'muted'],
            'error' => ['оплата не открылась '.$when(), 'danger'],
            'new' => ['ждём оплату, ещё не открывали', null],
            'pending' => ['открыли оплату '.$when().', ждём', 'urgent'],
            'abandoned' => ['открывали '.$when().', не оплатили', 'urgent'],
            'declined' => ['не прошла '.$when().': '.$last->cancelLabel(), 'danger'],
            default => ['ждём оплату', null],
        };
    }

    /**
     * Что со ссылкой — один разбор на фразу (`stateLine`) и слово строки списка (`MoneyLinks::short`): ключ (paid, canceled,
     * error, new, pending, abandoned, declined, waiting), время события и последняя попытка плательщика.
     *
     * @return array{string, ?Carbon, ?AcquiringPayment}
     */
    public function status(): array
    {
        if ($this->state === PayLinkState::Paid) {
            return ['paid', $this->paid_at ?? $this->updated_at, null];
        }
        if ($this->state === PayLinkState::Canceled) {
            return ['canceled', $this->canceled_at, null];
        }
        $last = $this->relationLoaded('attempts') ? $this->attempts->last() : $this->attempts()->reorder()->latest('id')->first();

        return match (true) {
            $this->error_at && (! $last || $this->error_at->gt($last->created_at)) => ['error', $this->error_at, $last],
            ! $last => ['new', null, null],
            $last->isPending() => ['pending', $last->created_at, $last],
            $last->status === 'canceled' && in_array($last->cancel_reason, self::LEFT, true) => ['abandoned', $last->created_at, $last],
            $last->status === 'canceled' => ['declined', $last->created_at, $last],
            default => ['waiting', null, $last],
        };
    }

    /** Откуда ссылка: счёт сделки, машины гаража или разовая оплата, взятая кнопкой в «Оплатах». */
    public function origin(): string
    {
        $invoice = $this->invoice;

        return match (true) {
            $invoice->isService() => 'manual',
            (bool) $invoice->deal_id => 'deal',
            default => 'garage',
        };
    }

    /** Кто платит полным именем — для текста ссылки и строк «Оплат»; пробелы, вписанные дважды, схлопнуты. */
    public function payerName(): string
    {
        // Сам за себя — имя того, кто взял ссылку; его нет (удалён, скрыт демо-областью) — записанное имя и плательщик счёта,
        // а не пустая строка в списке и карточке.
        $name = ($this->payer_kind === PayerKind::Self ? $this->creator?->name : null)
            ?: $this->payer_name ?: $this->payerUser?->name ?: $this->invoice?->party?->name;

        return self::squash((string) $name);
    }

    public static function squash(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * Текст, которым ссылкой делятся (09.10.2026, владелец: «ФИО, марка модель номер, сумма, а не тот текст»): строками —
     * кто платит, ТС с номером, сумма, как оплатить; адрес строкой ниже дописывает `copy_controller`.
     */
    public function message(): string
    {
        // Без имени плательщика (18.11.2026): ссылку оплачивает кто угодно, на `/pay` — только почта.
        return implode("\n", array_filter([
            $this->invoice?->carLine(),
            Money::exact($this->amount),
            // 11.12.2026, владелец: «везде писать „Ссылка на оплату по СБП или банковской картой“».
            'Ссылка на оплату по СБП или банковской картой:',
        ]));
    }

    /**
     * Что оплачивают — заголовок строки и карточки ссылки, текст «Поделиться» (18.11.2026: имени плательщика нет нигде): разовая
     * услуга — её название, счёт-документ — «Оплата по счёту № N», комиссия — «Оплата подбора».
     */
    public function title(): string
    {
        $i = $this->invoice;

        return match (true) {
            ! $i => 'Оплата по ссылке',
            $i->isService() => $i->receiptTitle() ?: 'Оплата по ссылке',
            $i->isDocument() => 'Оплата по счёту '.$i->label(),
            default => 'Оплата '.\App\Billing\PayOffer::what($i),
        };
    }

    /** Кто платит — словами для строки: «вы», имя покупателя или человека. */
    public function payerLabel(?User $viewer = null): string
    {
        if ($this->payer_kind === PayerKind::Self) {
            return $viewer && $viewer->id === $this->created_by ? 'вы' : ($this->creator?->name ?? 'менеджер');
        }

        return $this->payer_name ?: $this->payerUser?->name ?: 'покупатель';
    }
}
