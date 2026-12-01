<?php

namespace App\Offers\Actions;

use App\Http\Admin\MailController;
use App\Mail\Composer;
use App\Mail\Message;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\SupplierAddress;
use App\Offers\SupplierNudge;
use App\Offers\SupplierNudgeLog;
use App\Users\User;
use App\Workflow\Track;
use Illuminate\Validation\ValidationException;

/**
 * Напомнить поставщику (30.11.2026, `Offers\SupplierNudge`): «Просьба отправить счёт» на «Письме с реквизитами», «Просьба
 * подтвердить оплату» на «Подтверждении оплаты», «Дублирую» и текст письма на «Письме о покупке» (01.12.2026). Запись — в
 * «Историю» и журнал `supplier_nudges`. Ответом в ветку нашего письма шага (реквизиты, документ об оплате) — поставщик
 * видит, о чём речь; письма шага нет — как окно письма (`SupplierAddress`), как `TellSupplierAuction`. Ход шага не меняет: ждём
 * его ответа дальше. Кнопкой — `by` сотрудник (нет адреса — ошибка у кнопки), само (`offers:nudge-suppliers`) — без него (нет
 * адреса — строкой в «Историю»).
 */
final class NudgeSupplier
{
    public function __construct(private Composer $composer) {}

    public function __invoke(Offer $offer, ?User $by = null): ?Message
    {
        $offer->loadMissing('vendor.contacts', 'vendor.mailAccount');
        $position = $offer->unsetRelation('positions')->position(Track::Sale);
        $kind = SupplierNudge::kindOf($position?->setRelation('offer', $offer));
        if (! $kind) {
            return null;
        }
        $values = MailController::placeholders($offer) + ['to' => SupplierAddress::to($offer) ?? '', 'cc' => implode(', ', SupplierAddress::cc($offer))];
        $step = ($id = $position->payload['letter_id'] ?? null) ? Message::with(['account.replyAccount', 'addresses', 'thread'])->find($id) : null;
        $parent = $step?->thread?->offer_id === $offer->id ? $step : SupplierAddress::letter($offer);
        $account = SupplierAddress::account($offer, $parent);
        $template = SupplierNudge::template($kind);
        if ($kind === 'purchase') {
            // «Дублирую» и текст нашего письма о покупке (01.12.2026, владелец) — ответом в его ветку, без цитаты: письмо и так целиком.
            $text = SupplierNudge::duplicate($step?->thread?->offer_id === $offer->id ? $step : null);
            if (! $text || ! $parent) {
                if ($by) {
                    throw ValidationException::withMessages(['nudge' => 'Письма о покупке нет в почте, напишите сами']);
                }

                return null;
            }
            $data = $account ? ['body' => \App\Mail\Template::html($text), 'quote' => ''] + $this->composer->replyWith($parent, $account, null, $values) : null;
        } else {
            $data = $account ? ($parent ? $this->composer->replyWith($parent, $account, $template, $values) : $this->composer->fresh($account, $template, $values)) : null;
        }
        // У вендора нет адреса «Реализации», а наше письмо шага уходило кому-то — ему же (адресаты ветки в копии).
        if ($data && blank($data['to']) && filled($data['cc'])) {
            $cc = array_values(array_filter(array_map('trim', explode(',', $data['cc']))));
            $data['to'] = array_shift($cc);
            $data['cc'] = implode(', ', $cc);
        }
        if (! $data || blank($data['to'])) {
            if ($by) {
                throw ValidationException::withMessages(['nudge' => 'Нет адреса поставщика, напишите сами']);
            }
            $offer->log(OfferEventType::Note, null, ['text' => 'Напоминание поставщику не ушло: нет адреса, напишите сами']);

            return null;
        }
        $message = $this->composer->create($account, $data, $parent, $by);
        if ($message->thread && ! $message->thread->offer_id) {
            $message->thread->update(['offer_id' => $offer->id]);
        }
        $offer->log(OfferEventType::Note, $by, ['text' => 'Поставщику: «'.SupplierNudge::ASKS[$kind].'»'.($by ? '' : ', само'), 'letter' => $message->id, 'nudge' => $kind]);
        SupplierNudgeLog::create(['offer_id' => $offer->id, 'deal_id' => $offer->deal_id, 'vendor_id' => $offer->vendor_id, 'kind' => $kind,
            'message_id' => $message->id, 'by_id' => $by?->id, 'sent_at' => now()]);

        return $message;
    }
}
