<?php

namespace App\Tasks\Sources;

use App\Offers\DealTabs;
use App\Offers\ReplyKind;
use App\Tasks\Draft;
use App\Tasks\Kind;
use Illuminate\Support\Carbon;

/**
 * Задачи сотрудников по сделкам — из готовой раскладки (`offer_tab_index.todo`, `DealTabs::todoRow`): дело сделки (`Position::todo`)
 * уже посчитано при сборке индекса, второй раз правила не гоняем (прод пять раз падал по памяти, когда их гоняли заново).
 * Одна машина — одно дело: новое дело — новая задача (ключ по делу), прежняя закрывается сделанной.
 */
final class Deals
{
    /**
     * Не задачи сотрудника: «Менеджер не ответил, берёт ли» и «про закупочную» — просрочка менеджера, горит у него (владелец
     * 13.12.2026); реквизиты запросили — ждём менеджера.
     */
    private const MANAGERS = ['price-ask', 'consent', 'requisites-asked'];

    /** Не задача по одной сделке: «Назначить вознаграждение» — пачка на всю вкладку (`Batches`, 16.12.2026). */
    private const BATCHED = ['gap:commission'];

    /** @param  array<int, ?array<string, mixed>>  $todos  машина → дело из индекса @return list<Draft> */
    public static function drafts(array $todos): array
    {
        $out = [];
        foreach ($todos as $offerId => $todo) {
            if ($todo && ($draft = self::draft((int) $offerId, $todo))) {
                $out[] = $draft;
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $todo */
    public static function draft(int $offerId, array $todo): ?Draft
    {
        $key = (string) ($todo['key'] ?? '');
        if ($key === '' || in_array($key, self::MANAGERS, true) || in_array($key, self::BATCHED, true)) {
            return null;
        }
        $kind = self::kind($key, ! empty($todo['quiet']));
        // «Отправить документы» — бумаги, своим видом (27.12.2026): письма ведёт один человек, документы — другой.
        if ($kind === Kind::Letter && ($todo['title'] ?? null) === 'Отправить документы') {
            $kind = Kind::Docs;
        }
        // Не срочное — видно в своей вкладке, не задача (`Kind::DROPPED`).
        if (in_array($kind, Kind::DROPPED, true)) {
            return null;
        }
        $quiet = $kind->quiet() || (! empty($todo['quiet']) && $kind !== Kind::Originals);

        return new Draft(
            key: 'deal:'.$offerId.':'.$key,
            kind: $kind,
            title: self::title($key, (string) ($todo['title'] ?? '')),
            offerId: $offerId,
            dealId: $todo['deal'] ?? null,
            vendorId: $todo['vendor'] ?? null,
            stageId: $todo['stage'] ?? null,
            since: isset($todo['since']) ? Carbon::parse($todo['since']) : null,
            stepDue: isset($todo['deadline']) ? Carbon::parse($todo['deadline']) : null,
            action: is_array($todo['button'] ?? null) ? $todo['button'] : null,
            quiet: $quiet,
            urgent: str_starts_with($key, 'letter-agree:') || $key === 'reply:declined',
        );
    }

    public static function kind(string $key, bool $quiet = false): Kind
    {
        return match (true) {
            str_starts_with($key, 'letter-pickup:') => Kind::PickupLetter,
            str_starts_with($key, 'letter') || $key === 'bounced' => Kind::Letter,
            str_starts_with($key, 'reply') => Kind::Reply,
            $key === 'ask-consent' => Kind::AskConsent,
            in_array($key, ['requisites', 'verify', 'verify:files', 'gap:paid-buyer', 'gap:paid-passport', 'gap:own-buyer', 'gap:unread'], true) => Kind::Requisites,
            $key === 'gap:commission' => Kind::Reward,
            str_starts_with($key, 'gap:paid') => Kind::MoneyIn,
            str_starts_with($key, 'gap:') => Kind::Bill,
            str_starts_with($key, 'stage:Проверка оплаты подбора') => Kind::FeeCheck,
            str_starts_with($key, 'stage:Проверка оплаты') => Kind::PayCheck,
            // «Приложить подписанный договор» у гаража «Себе» — тоже договор (22.12.2026: стояло «Шагом без своего дела»).
            str_starts_with($key, 'contract') || $key === 'stage:Подписанный договор' => Kind::Contract,
            $key === 'contact' => Kind::Contact,
            str_starts_with($key, 'originals') => Kind::Originals,
            in_array($key, ['reprice', 'reprice-answer', 'price-offer'], true) => Kind::Reprice,
            str_starts_with($key, 'extra') => Kind::Extra,
            str_starts_with($key, 'request:') => Kind::Request,
            // Шаг нашей оплаты поставщику (`Stage::paysOut`) — дело тихое (`Position::todo`).
            str_starts_with($key, 'stage:') && $quiet => Kind::Payout,
            default => Kind::Step,
        };
    }

    /**
     * Глаголом и что сделать: в списке задач нет заголовка группы вкладки, поэтому «Прочитать» — «Прочитать ответ поставщика»,
     * письмо — «Написать поставщику: проявить интерес» (владелец 13.12.2026: «непонятно, что именно нужно сделать»).
     */
    public static function title(string $key, string $title): string
    {
        $title = DealTabs::TODO_TITLES[$title] ?? $title;
        $lc = mb_lcfirst($title);

        return match (true) {
            $key === 'bounced' => 'Написать поставщику снова: письмо не дошло',
            str_starts_with($key, 'letter-pickup:') => $title,
            in_array($title, ['Написать поставщику', 'Отправить документы'], true) && str_starts_with($key, 'letter') => $title === 'Отправить документы' ? 'Отправить документы поставщику' : $title,
            str_starts_with($key, 'letter') => 'Написать поставщику: '.$lc,
            $key === 'reply:read' => 'Прочитать ответ поставщика',
            $key === 'reply:show' => 'Показать менеджеру ответ поставщика',
            $key === 'reply:invoice' => 'Поставщик прислал счёт: показать менеджеру',
            $key === 'reply:declined' => 'Поставщик отказал: решить по сделке',
            str_starts_with($key, 'reply') => ReplyKind::ACTIONS[substr($key, 6)] ?? $title,
            $key === 'ask-consent' => 'Спросить менеджера, берёт ли в работу',
            $key === 'price-offer' => 'Решить по новой цене менеджера',
            $key === 'extra-show' => 'Показать менеджеру ответ на доп. просьбу',
            $key === 'verify:files' => 'Заполнить реквизиты из файлов',
            $key === 'gap:unread' => 'Внести данные покупателя: не распознались',
            $key === 'contract:unread' => 'Внести данные для договора: не распознались',
            $key === 'gap:paid-price' => 'Оплата пришла: записать продажу',
            $key === 'gap:paid-buyer' => 'Оплата пришла: указать покупателя',
            $key === 'gap:paid-passport' => 'Оплата пришла: заполнить данные покупателя',
            $key === 'originals-open' => 'Оригиналы: завести документы',
            default => $title,
        };
    }
}
