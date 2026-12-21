<?php

namespace App\Notifications;

use App\Billing\Invoice;
use App\Mail\Candidate;
use App\Mail\Extraction\Intent;
use App\Mail\Message;
use App\Park\Pass;
use App\Park\Request;
use App\Park\Vehicle;
use App\Support\Ago;
use App\Support\Money;
use App\Support\Plural;
use App\Support\Surface;
use App\Telegram\Text;
use App\Users\User;
use Carbon\CarbonInterface;

/**
 * Уведомление парковки: письмо, назначение, срок, простой, оплаты — категории «Заявки и письма» (`park`) и «Оплаты»
 * (`park_money`), метка по ТС, ссылка на хост парковки. Управляющему (роль «Парковка») то, где нужен он сам, приходит и в
 * Telegram (`telegram`). Заявки, письма и сроки — только управляющим своего города; администраторам парковки — «управляющий
 * принял / выдал» (`handled`), просрочка и простой (владелец 09.10.2026). В Telegram админам — только `NotifyOwner(park)`.
 */
final class ParkNotice extends Notice
{
    public function __construct(private string $title, private ?string $text, private string $path, private ?int $vehicleId = null, private bool $critical = false,
        private string $category = 'park', private bool $telegram = true, private ?string $batch = null, private ?string $line = null,
        private bool $quiet = false) {}

    public function quiet(): bool
    {
        return $this->quiet;
    }

    /** Простой и «управляющий принял / выдал» администраторам — пачкой (`Batch`, 27.10.2026): по одному на ТС — спам. */
    public function batchKey(): ?string
    {
        return $this->batch;
    }

    public function batchLine(): string
    {
        return $this->line ?? $this->title;
    }

    public static function letter(Candidate $c): self
    {
        $v = fn (string $f) => $c->extracted[$f]['value'] ?? null;

        return (new self('Письмо на приём '.$c->title(), implode(', ', array_filter([$v('vendor'), $v('insured_phone')])), '/requests/from-mail'))->variant('letter', 'Письмо на приём');
    }

    /** Заявку завела почта (`AutoRequest`): марку и VIN, которых нет в письме, дочитывают документы. */
    public static function arrived(Request $r): self
    {
        $v = $r->vehicle;

        return (new self($r->type->label().' '.$v->titleWithYear(), implode(', ', array_filter([$v->vendor?->name, $v->ref, $r->contact_phone])), '/cars/'.$v->id, $v->id))->variant('arrived', 'Заявка на приём или выдачу');
    }

    public static function mail(Vehicle $v, Message $m): self
    {
        // Заголовок — смысл письма («Вендор ждёт документы или фото»), а не тема; у дела — шаг «Нужно ответить». Ответ не
        // нужен — только строкой ленты (07.11.2026, владелец: «глуши»; управляющие открывали 3 %).
        $intent = Intent::tryFrom((string) $m->intent);
        $title = $intent && $intent->needsReply() ? $intent->title() : 'Письмо';

        return (new self($title.' '.$v->titleWithYear(), ($m->from_name ?: $m->from_email).', '.($m->subject ?: 'без темы'), '/cars/'.$v->id, $v->id,
            telegram: $intent?->needsReply() ?? false, quiet: ! $intent?->needsReply()))->variant('mail', 'Письмо по ТС');
    }

    public static function sold(Vehicle $v, ?Message $m = null): self
    {
        $who = trim(($v->pickup_name ?? '').' '.($v->pickup_phone ?? ''));

        return (new self('На выдачу '.$v->titleWithYear(), $who ? 'Заберёт '.$who : ($m?->subject ?: null), '/cars/'.$v->id, $v->id))->variant('sold', 'На выдачу');
    }

    /** Письмо страховой «продано, заберёт …» по машине с живым пропуском нашей сделки — кому отдавать, решают люди. */
    public static function insurerSoldDeal(Vehicle $v, Pass $pass): self
    {
        return (new self('Страховая продала ТС сделки XCAR '.$v->titleWithYear(), 'По пропуску сделки ждём '.$pass->name.', нужно сверить со сделкой до выдачи', '/cars/'.$v->id, $v->id, critical: true))->variant('insurer-sold-deal', 'Страховая продала ТС сделки');
    }

    /** Отчёт о приёме не ушёл (`Park\Report`, 29.10.2026): тому, кто отправлял, со звуком — в деле «Повторить». */
    public static function reportFailed(Vehicle $v, string $reason): self
    {
        return (new self('Отчёт не ушёл '.$v->titleWithYear(), $reason, '/cars/'.$v->id, $v->id, critical: true))->variant('report-failed', 'Отчёт не ушёл');
    }

    /** Получатель по сделке XCAR сменился (`SyncParkRelease`): прежний пропуск погашен, заберёт другой. */
    public static function receiverChanged(Vehicle $v): self
    {
        return (new self('Сменился получатель '.$v->titleWithYear(), 'Заберёт '.trim(($v->pickup_name ?? '').' '.($v->pickup_phone ?? '')).', по сделке XCAR', '/cars/'.$v->id, $v->id))->variant('receiver-changed', 'Сменился получатель');
    }

    public static function closing(CarbonInterface $month, int $count, float $sum): self
    {
        return (new self('Не '.Plural::of($count, ['отправлен', 'отправлены', 'отправлены']).' '.$count.' '.Plural::of($count, ['счёт или акт', 'счёта и акта', 'счетов и актов']).' за '.mb_strtolower($month->translatedFormat('F')).' на '.Money::rub($sum), 'Нужно проверить и отправить', '/money/closing?month='.$month->format('Y-m'),
            category: 'park_money'))->variant('closing', 'Счета и акты');
    }

    /** Управляющий принял или выдал ТС — администраторам парковки строкой в ленте: сведения, а не дело (07.11.2026). */
    public static function handled(Vehicle $v, User $by, bool $released): self
    {
        // Без «Имя принял: машина» (11.12.2026, владелец: «двоеточие — это нейрослоп», имя — строкой ниже; пола в CRM нет).
        return (new self(($released ? 'Выдана с парковки ' : 'Принята на парковку ').$v->titleWithYear(), implode(', ', array_filter([$by->shortName(), $v->vendor?->name, $v->yard?->name, $v->ref])),
            '/cars/'.$v->id, $v->id, telegram: false, batch: 'park-handled', line: $v->titleWithYear().($released ? ' выдана, ' : ' принята, ').$by->shortName(), quiet: true))->variant('handled', 'Принял или выдал');
    }

    /** Покупатель заполнил анкету: прочитать ответ страховой и подтвердить. */
    public static function buyerForm(Vehicle $v, string $name, CarbonInterface $on): self
    {
        return (new self('Покупатель заполнил анкету '.$v->titleWithYear(), $name.', заберёт '.Ago::day($on), '/cars/'.$v->id, $v->id))->variant('buyer-form', 'Анкета покупателя');
    }

    public static function dropoffForm(Vehicle $v, string $name, ?CarbonInterface $on): self
    {
        return (new self('Собственник заполнил анкету '.$v->titleWithYear(), $name.($on ? ', привезёт '.Ago::day($on) : ''), '/cars/'.$v->id, $v->id))->variant('dropoff-form', 'Анкета собственника');
    }

    /** Просроченный счёт парковки — управляющему: письмо плательщику он пишет сам, автописьма нет. */
    public static function overdue(Invoice $i): self
    {
        return (new self(($i->isOwed() ? 'Мы просрочили ' : 'Просрочен счёт ').$i->label().', '.$i->party->name, Money::rub($i->remaining()),
            '/money/invoices/'.$i->id, $i->vehicle_id, true, 'park_money'))->variant('overdue', 'Просрочен счёт парковки');
    }

    public function label(): string
    {
        return $this->variantLabel() ?? 'Парковка';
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
        return Surface::Park->url($this->path);
    }

    public function category(): string
    {
        return $this->category;
    }

    public function critical(): bool
    {
        return $this->critical;
    }

    /** Важное — только критичное (назначено, срок вышел, просрочка): письма и продажи — карточкой без звука, как раньше. */
    public function important(): bool
    {
        return $this->critical;
    }

    public function toTelegram(): ?array
    {
        if (! $this->telegram) {
            return null;
        }
        // Чем ТС узнать (24.11.2026, менеджер: «какой из? их два»): госномер, VIN, убыток — если текст его ещё не назвал.
        $v = $this->vehicleId ? Vehicle::withoutGlobalScopes()->find($this->vehicleId) : null;
        $codes = $v ? Text::codes($v->plate, $v->vin, $v->ref && ! str_contains((string) $this->text, $v->ref) ? $v->ref : null) : null;

        return ['title' => $this->title, 'lines' => [$codes, $this->text ?: null], 'button' => 'Открыть'];
    }

    /** В Telegram парковка пишет только управляющему (роль «Парковка»); админам хватает ленты, владельцу — `NotifyOwner`. */
    public function via(User $user): array
    {
        $via = parent::via($user);

        return $user->isParking() ? $via : array_values(array_diff($via, [TelegramChannel::class]));
    }
}
