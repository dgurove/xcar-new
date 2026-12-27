<?php

namespace App\Offers;

use App\Mail\Direction;
use App\Mail\Extraction\Intent;
use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\FillFromLetter;
use App\Workflow\Outcome;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;

/**
 * «Ждём письмо поставщика» перед «Согласием менеджера» (15.11.2026, Т-Страхование, ПСБ, РСХБ, ЗЕСТ; владелец: «ждать письма,
 * потому что менеджеру для принятия решения нужен VIN, а он только в письме, которое мы ждём»; вопрос менеджеру по Kaiyi
 * AUT-26-881707 без письма Т-Страхования ушёл зря). Т-Страхование присылает «Предлагаем принять участие в оценке ТС» с VIN.
 * Само дальше не идёт (владелец: «как и у АльфаСтрахования, по нажатию кнопки сотрудником, а не сразу»): письма нет — ход
 * поставщика; есть (пришло до «Принять» — `Listeners\MarkSupplierLetterWait` при входе, после — `OnMessage`) — ход наш, у шага
 * «Спросить менеджера» (исход к согласию, `x-route.path`).
 */
final class SupplierLetterWait
{
    public const STAGE = 'Ждём письмо поставщика';

    public const EXIT = 'Письмо поставщика пришло';

    /** Письма поставщика по машине `offers` — его ящик или пересылка сотрудника, не автоответ (SQL-зеркало `letter`). */
    private const LETTERS_SQL = "from mail_messages wm join mail_threads wt on wt.id = wm.thread_id where wt.offer_id = offers.id and wm.direction = 'in'
        and wm.outside and coalesce(wm.intent, '') not in ('".Intent::Auto->value."', '".Intent::Bounce->value."')";

    /** Когда поставщик впервые написал по машине `offers`. */
    public const FIRST_SQL = '(select min(wm.date_at) '.self::LETTERS_SQL.')';

    /**
     * Предложение без сделки, по которому ждём письма поставщика (27.12.2026, владелец по 49 машинам Т-Страхования в «Есть подтверждения»:
     * «когда письмо придёт — тогда будем думать, кому их отдать; а пока письма нет, нет смысла кому-то в сделку отдавать; назвать „Ждём
     * поставщика“, и чтобы это не было задачами»): поставщик присылает письмо до сделки (`vendors.waits_letter`), а его ещё нет. По шагу
     * маршрута не судим: копия маршрута Т-Страхования встаёт любому поставщику без своего (`Vendor::saleWorkflow`), и машины, заведённые
     * не из почты, ждали бы вечно. Отдал сам через b2b (`partner_claimed_at`) — ждать нечего.
     */
    public const OFFER_SQL = "(offers.partner_claimed_at is null and exists (select 1 from vendors wv where wv.id = offers.vendor_id and wv.waits_letter)
        and not exists (select 1 ".self::LETTERS_SQL.'))';

    public static function exitOf(Stage $stage): ?Outcome
    {
        return $stage->loadMissing('exits')->exits->firstWhere('label', self::EXIT);
    }

    /** Письмо поставщика об этой машине — его ящик или пересылка сотрудника, когда бы ни пришло. */
    public static function letter(Offer $offer): ?Message
    {
        $threads = Thread::where('offer_id', $offer->id)->select('id');

        return Message::whereIn('thread_id', $threads)->where('direction', Direction::In->value)->orderBy('date_at')->get()
            ->first(fn (Message $m) => ($m->isFromVendor() || $m->isForwardedByStaff()) && ! Intent::silent($m->intent) && FillFromLetter::about($offer, $m));
    }

    /**
     * Сделка маршрута с ожиданием письма поставщика (Т-Страхование) ещё не дошла до нашего ответа: стоит на ожидании, на
     * согласии или на «Письме о покупке», которое не ушло. Переоценке по их письму тогда свой «Ответ поставщику» не нужен —
     * ответом будет это письмо с новой закупочной (`RepriceFlow::answer`, 15.11.2026).
     */
    public static function beforeOurLetter(Offer $offer): bool
    {
        $position = $offer->position(Track::Sale);
        $stage = $position?->stage;
        if (! $stage || ! self::waits($stage->workflow_id)) {
            return false;
        }

        return self::exitOf($stage) || $stage->asksConsent()
            || ($stage->isLetterStep() && in_array($position->letterStatus(), ['unsent', 'failed', 'bounced'], true));
    }

    /**
     * Есть ли в маршруте шаг ожидания письма. В вебе — раз на маршрут за запрос (списки сделок спрашивали строкой на строку,
     * 20.12.2026); в очереди и командах — заново: `once` там не сбрасывается до перезапуска воркера.
     */
    private static function waits(int $workflowId): bool
    {
        $exists = fn () => Stage::where('workflow_id', $workflowId)->where('name', self::STAGE)->exists();

        return app()->runningInConsole() ? $exists() : once($exists);
    }

    /** Сделка ждёт письма, а оно есть — ход наш: «Спросить менеджера». Отметили — true. */
    public static function mark(Offer $offer): bool
    {
        $position = $offer->unsetRelation('positions')->position(Track::Sale);
        if (! $position?->stage || ! self::exitOf($position->stage) || $position->waits_for === WaitsFor::Us
            || ! $offer->deal?->isActive() || ! self::letter($offer)) {
            return false;
        }
        $position->update(['waits_for' => WaitsFor::Us, 'deadline_at' => null, 'reminded_at' => null, 'overdue_at' => null]);

        return true;
    }
}
