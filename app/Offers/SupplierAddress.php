<?php

namespace App\Offers;

use App\Mail\Account;
use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\Thread;
use App\Workflow\Actor;
use App\Workflow\Outcome;
use App\Workflow\Stage;
use App\Workflow\Track;

/**
 * Куда писать поставщику по машине — одна дверь для окна письма (`MailController::compose`) и автомата («не актуально»,
 * `TellSupplierNotActual`, 19.11.2026): ответом на его последнее письмо в ветках «Предложений» (а пока он не писал — на наше
 * последнее ему), кому — контакт «Реализация» вендора, иначе ответственный по убытку, иначе общий адрес по продаже; копии —
 * его «всегда в копии»; с какого ящика — ящик вендора, иначе тот, что отвечает на письмо ветки.
 */
final class SupplierAddress
{
    /** Письмо, на которое отвечать. */
    public static function letter(Offer $offer): ?Message
    {
        $threads = Thread::where('offer_id', $offer->id)->whereIn('account_id', Account::where('scope', Scope::Offers)->select('id'))->pluck('id');
        if ($threads->isEmpty()) {
            return null;
        }
        $letters = Message::whereIn('thread_id', $threads)->with(['account.replyAccount', 'addresses', 'thread'])->orderByDesc('date_at')->orderByDesc('id')->get();

        // Его последнее письмо, а пока он не писал — наше последнее ему (28.10.2026): «Подтверждаем актуальность» ответом
        // на «Выражаем интерес», одной веткой «Re: …», а не новым письмом, которое у страховой потеряется.
        // Не на автоответ «отсутствую» (11.12.2026): его адрес — не тот, кому пишем.
        return $letters->first(fn (Message $m) => $m->direction === Direction::In && $m->isFromVendor() && ! $m->isAutomatic())
            ?? $letters->first(fn (Message $m) => $m->direction === Direction::Out && $m->message_id);
    }

    /** Кому: «Реализация» вендора главнее ответственного по убытку (Альфа — implementation@, 08.10.2026). */
    public static function to(Offer $offer): ?string
    {
        $offer->loadMissing('vendor.contacts');

        return $offer->vendor?->saleTo() ?? $offer->contact_email ?? $offer->vendor?->saleAddressee();
    }

    /** @return list<string> */
    public static function cc(Offer $offer): array
    {
        $offer->loadMissing('vendor.contacts');

        return $offer->vendor?->ccEmails(sale: true) ?? [];
    }

    /**
     * Письмо о нашем решении купить («Выражаем интерес» и письмо шага после согласия менеджера: «Подтверждаем актуальность») у
     * поставщика с общим адресом «Реализации» — только ему и его «всегда в копии», без участников переписки (24.12.2026, Андрей:
     * «когда спрашиваем подтверждение менеджера, нежелательно, чтобы добавлялся адрес филиала», «филиалу лучше не знать о наших
     * действиях»). Остальные письма держат всех, как были (`Composer::reply`). Другое письмо или адреса «Реализации» нет — null.
     *
     * @return array{to: string, cc: string}|null
     */
    public static function central(Offer $offer, mixed $template): ?array
    {
        $offer->loadMissing('vendor.contacts');
        $to = $offer->vendor?->saleTo();
        if (! $to || ! ctype_digit((string) $template) || ! (InterestLetter::isTemplate($template) || self::afterConsent($offer, (int) $template))) {
            return null;
        }

        return ['to' => $to, 'cc' => implode(', ', array_filter(self::cc($offer), fn ($e) => mb_strtolower($e) !== mb_strtolower($to)))];
    }

    /** Шаблон письма, которое уходит сразу после согласия менеджера, — в маршруте этой машины. */
    private static function afterConsent(Offer $offer, int $template): bool
    {
        $workflow = $offer->position(Track::Sale)?->stage?->workflow_id;

        return $workflow && Stage::where('workflow_id', $workflow)->with('exits.to')->get()->filter(fn (Stage $s) => $s->asksConsent())
            ->flatMap(fn (Stage $s) => $s->exits)
            ->contains(fn (Outcome $x) => $x->actor === Actor::Manager && ! $x->isRetreat() && $x->to?->template_id === $template);
    }

    /** С какого ящика: ящик вендора, иначе отвечающий за ящик ветки, иначе deal@ «Предложений». */
    public static function account(Offer $offer, ?Message $parent): ?Account
    {
        return $offer->vendor?->mailAccount?->sender() ?? $parent?->account?->sender()
            ?? Account::where('scope', Scope::Offers)->sending()->orderBy('id')->first();
    }
}
