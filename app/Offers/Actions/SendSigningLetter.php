<?php

namespace App\Offers\Actions;

use App\Http\Admin\MailController;
use App\Mail\Composer;
use App\Mail\Message;
use App\Mail\Template;
use App\Notifications\Notify;
use App\Notifications\RefusalNotice;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Offers\Signing;
use App\Offers\SupplierAddress;
use App\Workflow\Track;

/**
 * Письмо записи на подписание уходит само (01.12.2026, владелец: «менеджер ответил — пишем в страховую», выбрал «уходит само»):
 * сделка вошла на «Запись на подписание» (`Signing::confirmable`) и письмо шага ещё не ушло — ответом в ветку поставщика по машине,
 * адресаты и ящик — как у окна письма (`SupplierAddress`), как `TellSupplierAuction`. Текст:
 * — время выбрано (`signing_at`) или менеджер назвал своё (`signing_wish`) — письмо шага «Поставщику: запись на подписание»;
 * — менеджер назвал дни без часов (`signing_wish.days`, 01.12.2026) — «Поставщику: есть ли время для подписания» (`Template::askTime`);
 * — время поставщика не подошло (`signing_declined`) — «Поставщику: предложите другое время» (`Template::otherTime`).
 * Письмо засчитывается шагу само (`MarkSupplierLetter::sent`). Писать некому или не с чего — письма нет: в «Историю» и сотрудникам
 * громко, в шаге остаётся «Написать». Зовёт задание `Jobs\SendSigningLetter` после входа (`Listeners\SigningLetterOnEntry`).
 */
final class SendSigningLetter
{
    public function __construct(private Composer $composer) {}

    public function __invoke(Deal $deal, int $stageId): ?Message
    {
        $offer = $deal->offer?->unsetRelation('positions');
        $position = $offer?->position(Track::Sale);
        if (! $deal->isActive() || ! $position || $position->stage_id !== $stageId || $position->letterStatus() !== 'unsent'
            || ! Signing::confirmable($position->stage->loadMissing('exits'))) {
            return null;
        }
        $declined = ! $deal->signing_at && ! Signing::named($deal) && Signing::declined($deal)->isNotEmpty();
        if (! $deal->signing_at && ! Signing::named($deal) && ! $declined) {
            return null;
        }
        // Названы дни без часов (01.12.2026) — спрашиваем, есть ли в эти дни время; выбрано время — «Просим записать».
        $askDay = ! $deal->signing_at && Signing::days($deal) !== null;
        $template = match (true) {
            $declined => Template::otherTime(),
            $askDay => Template::askTime(),
            default => Template::find($position->stage->template_id),
        };
        if (! $template) {
            return null;
        }
        $offer->loadMissing('vendor.contacts', 'vendor.mailAccount');
        $values = MailController::placeholders($offer) + ['to' => SupplierAddress::to($offer) ?? '', 'cc' => implode(', ', SupplierAddress::cc($offer))];
        $parent = SupplierAddress::letter($offer);
        $account = SupplierAddress::account($offer, $parent);
        $data = $account ? ($parent ? $this->composer->replyWith($parent, $account, $template, $values) : $this->composer->fresh($account, $template, $values)) : null;
        if (! $data || blank($data['to'])) {
            $offer->log(OfferEventType::Note, null, ['text' => 'Письмо поставщику «'.$template->name.'» не ушло само: нет адреса, напишите сами']);
            Notify::toStaff(new RefusalNotice($offer, 'Не ушло письмо записи на подписание', 'Нет адреса поставщика, напишите сами'));

            return null;
        }
        $message = $this->composer->create($account, $data, $parent, null);
        if ($message->thread && ! $message->thread->offer_id) {
            $message->thread->update(['offer_id' => $offer->id]);
        }
        $offer->log(OfferEventType::Note, null, ['text' => 'Поставщику само: «'.$template->name.'»'.($declined ? '' : ' '.MailController::placeholders($offer)['signing_when']), 'letter' => $message->id]);

        return $message;
    }
}
