<?php

namespace App\Notifications;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\PayMethod;
use App\Billing\Bank\Transaction;
use App\Billing\ChargeKind;
use App\Billing\Invoice;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\PartyName;
use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Offers\Deal;
use App\Support\Ago;
use App\Support\Money;
use App\Users\User;

/**
 * Слова уведомлений об оплате — одна дверь для ленты, пуша и Telegram (22.12.2026, владелец по «Оплата принята 550 000 ₽ / Howo / XCAR»:
 * «кто кому заплатил вообще непонятно, за что и в какой форме»): за что и сколько — заголовком, дальше кто → кому, как пришли деньги,
 * что со счётом. Люди — только с ролью (`manager`, `by`): голое имя читали то как плательщика, то как менеджера; робот — «автоматически»,
 * а не «XCAR». Без двоеточий, имена не склоняются.
 */
final class PaymentLines
{
    /** За что платят, после «оплата»: «за ТС», «за подбор», иначе «по счёту № 12». */
    public static function forWhat(Invoice $i): string
    {
        return match ($i->kind) {
            ChargeKind::Sale => 'за ТС',
            ChargeKind::Selection => 'за подбор',
            ChargeKind::Storage => 'за хранение',
            ChargeKind::Service => 'за услуги',
            default => 'по счёту '.$i->label(),
        };
    }

    /**
     * «ИП Канатаев Илья Александрович → ПРАЙМ»: кто заплатил на самом деле и кому. Настоящий плательщик известен из выписки и у зачёта;
     * он не тот, на кого счёт, — вторая строка «Покупатель …». Иначе — на кого счёт (кто принёс наличные, база не знает).
     *
     * @return list<string>
     */
    public static function route(Invoice $i, ?Payment $p = null): array
    {
        $holder = self::holder($i);
        $payer = $p ? self::payer($p) : null;
        $to = ' → '.$i->seller->short();
        if ($payer === null) {
            return [$holder.$to];
        }
        // Заплатил сам менеджер (зачёт его ссылки, перевод со своего счёта) — с ролью, как и всюду.
        if (($manager = $i->deal?->buyer) && self::key($payer) === self::key($manager->shortName())) {
            $payer = 'Менеджер '.$manager->shortName();

            return self::isManagers($i) ? [$payer.$to] : [$payer.$to, $holder];
        }

        return self::key($payer) === self::key((string) $i->party?->name) ? [$payer.$to] : [$payer.$to, $holder];
    }

    /** На кого счёт, с ролью: «Покупатель …», сам менеджер — «Менеджер …». */
    public static function holder(Invoice $i): string
    {
        $manager = $i->deal?->buyer;

        return self::isManagers($i) ? 'Менеджер '.$manager->shortName() : 'Покупатель '.self::name($i->party);
    }

    /** Менеджер сделки строкой; платит он сам или счёт на него — строка уже есть в `route`. */
    public static function manager(Invoice $i, ?Payment $p = null): ?string
    {
        $said = array_filter(self::route($i, $p), fn ($l) => str_starts_with($l, 'Менеджер '));

        return $said ? null : self::managerOf($i->deal);
    }

    /** Чья сделка: «Менеджер Роман Корабельников», без менеджера — «Аукцион», «Покупатель от поставщика», «Под себя». */
    public static function managerOf(?Deal $deal): ?string
    {
        return match (true) {
            $deal === null => null,
            $deal->buyer !== null => 'Менеджер '.$deal->buyer->shortName(),
            $deal->holderWord() !== null => $deal->holderWord(),
            $deal->ownSale() => 'Под себя',
            default => null,
        };
    }

    /**
     * Кто сделал, с ролью: «Сотрудник Алина Ходасевич»; робот — «Сделано автоматически». Сам менеджер сделки — null, его строка уже есть
     * (`managerOf`).
     */
    public static function by(?User $by, ?Deal $deal = null): ?string
    {
        return match (true) {
            $by === null => null,
            $by->isSystem() => 'Сделано автоматически',
            $deal?->buyer_id === $by->id => null,
            $by->isStaff() => 'Сотрудник '.$by->shortName(),
            $by->isManager() => 'Менеджер '.$by->shortName(),
            default => $by->shortName(),
        };
    }

    /** Как пришли деньги и что осталось: «Наличными, оплачено полностью»; у счёта-документа остаток — в `invoice`. */
    public static function how(Payment $p, ?User $by = null, bool $settled = true): string
    {
        $how = match ($p->source) {
            PaymentSource::Cash => 'Наличными',
            PaymentSource::Bank => 'Переводом на расчётный счёт'.($p->refNumber() && ! $settled ? ', п/п № '.$p->refNumber() : ''),
            PaymentSource::Acquiring => 'По ссылке '.PayMethod::label(AcquiringPayment::where('payment_id', $p->id)->value('method')),
            PaymentSource::Credit => 'Зачётом'.(($credit = self::credit($p)) ? ' по счёту '.$credit->label() : ''),
            PaymentSource::Offset => 'Зачётом',
            default => 'Оплата',
        };
        if ($settled && $p->source === PaymentSource::Bank && self::transaction($p)) {
            $how .= $by?->isSystem() ? ', автоматически по выписке' : ', по выписке';
        }

        return $how.($settled && ! $p->invoice->isDocument() ? ', '.self::rest($p->invoice) : '');
    }

    /** «Счёт № 20261218-05 оплачен полностью» / «Счёт № …, остаток 200 000 ₽»; у подбора без счёта — null (`how`). */
    public static function invoice(Invoice $i): ?string
    {
        if (! $i->isDocument()) {
            return null;
        }

        return 'Счёт '.$i->label().($i->remaining() > 0 ? ', остаток '.Money::rub($i->remaining()) : ' оплачен полностью');
    }

    public static function rest(Invoice $i): string
    {
        return $i->remaining() > 0 ? 'остаток '.Money::rub($i->remaining()) : 'оплачено полностью';
    }

    /**
     * Строки пришедшей оплаты целиком.
     *
     * @return list<string>
     */
    public static function received(Payment $p, ?User $by = null): array
    {
        $i = $p->invoice;
        // Робот уже назван в «автоматически по выписке»; зачёт кладёт тоже он — отдельной строкой не повторяем.
        $who = $by?->isSystem() ? null : self::by($by, $i->deal);

        return array_values(array_filter([...self::route($i, $p), self::how($p, $by), self::invoice($i), self::manager($i, $p), $who]));
    }

    /**
     * Строки заявки «оплатил»: на кого счёт → кому, чем и когда, документ, счёт, менеджер и сотрудник, приложивший за него.
     *
     * @return list<string>
     */
    public static function claimed(Payment $p, ?User $by = null): array
    {
        $i = $p->invoice;
        $how = self::how($p, settled: false).', '.Ago::day($p->paid_at);

        return array_values(array_filter([...self::route($i), $how, match (true) {
            // Приложил сотрудник — «Документ об оплате …» уже в заголовке.
            $p->slip() !== null => $by && $i->deal && $by->id !== $i->deal->buyer_id ? null : 'Документ об оплате приложен',
            $p->source === PaymentSource::Cash => null,
            default => 'Документа об оплате нет',
        },
            $i->isDocument() ? 'Счёт '.$i->label().' на '.Money::rub($i->total) : null, self::manager($i), self::by($by, $i->deal)]));
    }

    /** Имя полностью, заглавные буквы выписки и паспорта — обычными; организация и ИП — сокращённой формой. */
    public static function name(?Party $party): string
    {
        $name = self::tidy((string) $party?->name);

        return $party?->kind === PartyKind::Entrepreneur && ! preg_match('/^ИП\b/u', $name) ? 'ИП '.$name : $name;
    }

    /** Кто заплатил на самом деле — из выписки или счёта, чьи деньги зачли; неизвестно (наличные, СБП, банк-посредник) — null. */
    private static function payer(Payment $p): ?string
    {
        if ($p->source === PaymentSource::Credit) {
            return ($party = self::credit($p)?->party) ? self::name($party) : null;
        }
        $tx = $p->source === PaymentSource::Bank ? self::transaction($p) : null;
        $name = $tx ? $tx->payerName() : '';
        if ($name === '' || preg_match('/банк/iu', $name)) {
            return null;
        }
        // Тот же, на кого счёт, — именем счёта: там форма (ИП, ООО) записана верно.
        $party = $p->invoice->party;
        if ($party && self::key($name) === self::key((string) $party->name)) {
            $name = self::name($party);
        }
        $name = self::tidy($name);

        return preg_match('/\(ИП\)|^ИП\s|^ИНДИВИДУАЛЬНЫЙ ПРЕДПРИНИМАТЕЛЬ\s/iu', (string) $tx->counterparty) && ! preg_match('/^ИП\b/u', $name) ? 'ИП '.$name : $name;
    }

    private static function transaction(Payment $p): ?Transaction
    {
        return Transaction::where('payment_id', $p->id)->first();
    }

    private static function credit(Payment $p): ?Invoice
    {
        return $p->credit_invoice_id ? Invoice::withoutGlobalScope('demo')->with('party')->find($p->credit_invoice_id) : null;
    }

    private static function isManagers(Invoice $i): bool
    {
        $manager = $i->deal?->buyer;

        return $manager && $i->party_id && $manager->party_id === $i->party_id;
    }

    private static function tidy(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (preg_match('/^(ООО|АО|ПАО|ЗАО|ОАО|ИП)\b|общество|предприниматель|["«]/iu', $name)) {
            $name = PartyName::short($name);
            // У ИП — имя обычными буквами, у организации название как записано.
            return preg_match('/^ИП (.+)$/u', $name, $m) ? 'ИП '.self::letters($m[1]) : $name;
        }

        return self::letters($name);
    }

    private static function letters(string $name): string
    {
        return mb_strtoupper($name) === $name ? mb_convert_case(mb_strtolower($name), MB_CASE_TITLE) : $name;
    }

    /** Имя для сравнения: форма ИП снимается до `PartyName::short` — с ней «ИП Канатаев Илья …» и «Канатаев Илья …» были разными людьми. */
    private static function key(string $name): string
    {
        $name = PartyName::short((string) preg_replace('/^ИП\s+/u', '', self::tidy($name)));

        return trim((string) preg_replace(['/[«»"„“”]/u', '/\s+/u'], ['', ' '], str_replace('ё', 'е', mb_strtolower($name))));
    }
}
