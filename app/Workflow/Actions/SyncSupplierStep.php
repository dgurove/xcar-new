<?php

namespace App\Workflow\Actions;

use App\Mail\Message;
use App\Offers\Actions\TakeSupplierInvoice;
use App\Offers\Deal;
use App\Offers\Listeners\MarkSupplierLetter;
use App\Offers\Listeners\OnInsurerReply;
use App\Offers\OfferEvent;
use App\Offers\OfferEventType;
use App\Offers\SupplierLetters;
use App\Vendors\DealFormat;
use App\Workflow\Actor;
use App\Workflow\Track;

/**
 * Шаг сделки по письмам — пересчётом, а не одним событием (11.12.2026, владелец по Prado 8392/046/02875/26: счёт Альфы 10.12 не
 * сдвинул «Письмо с реквизитами», напоминание два дня просило счёт; «мы же это исправляли много раз»). Каждое решение раньше
 * принималось один раз — при приходе письма, при отправке нашего, при входе в шаг — и не пересматривалось: наше письмо не узнали в
 * момент отправки (слова «паспорт» тогда не было) — уже никогда; счёт пришёл до выкладки правила — уже никогда. Теперь по
 * состоянию, теми же дверями `SupplierLetters`, по порядку:
 * 1. счёт поставщика по сделке, ещё не проводивший шаг, — шаг проходит «Счёт от поставщика получен» (`OnInsurerReply::invoiceArrived`), даже если
 *    наше письмо шага не узнали: прислали счёт — реквизиты у них есть;
 * 2. наше письмо с реквизитами ушло, а шаг его не узнал (`stepLetter`) — засчитывается (`MarkSupplierLetter::credit`: ответил после
 *    него — сразу «поставщик ответил»); только шаг реквизитов, где письмо узнаётся по смыслу;
 * 3. письмо засчитано, поставщик ответил позже на него, а не на доп. запрос (`SupplierLetters::answersStep`) — ход наш (`OnInsurerReply::mark`).
 * Зовут: наше письмо ушло (`MarkSupplierLetter::sent`), «Реквизиты уже отправлены» (`SkipLetter`), сторож `offers:supplier-steps`
 * раз в 10 минут (он же подхватывает старые письма после выкладки нового правила) и напоминание поставщику перед отправкой.
 * Что сделано — словами (`счёт`, `письмо`, `ответ`), ничего — null; `$apply = false` — только сказать (`--dry`).
 */
final class SyncSupplierStep
{
    public function __invoke(Deal $deal, bool $apply = true): ?string
    {
        $deal->loadMissing('offer.vendor');
        $offer = $deal->offer;
        if (! $deal->isActive() || ! $offer || $offer->vendor?->deal_format === DealFormat::Wholesale) {
            return null;
        }
        $position = $offer->unsetRelation('positions')->position(Track::Sale);
        if (! $position) {
            return null;
        }
        $position->setRelation('offer', $offer);
        $since = $position->entered_at && $position->entered_at->gt($deal->created_at) ? $position->entered_at : $deal->created_at;

        // 1. Счёт — с входа в шаг, а пришли в шаг вперёд — с входа в прошлый (счёт мог прийти там, пока шаг держала доп. просьба);
        // откат и «перевыставить счёт» (`reissue_at`) — только с входа: старый счёт новый шаг не проходит. Счёт, что уже провёл шаг
        // (`letter` в записи входа на этап), — второй раз нет. Письма смотрим, только если у шага есть такой выход: сторож идёт по
        // всем сделкам раз в 10 минут.
        $billable = $position->stage->exitsFor(Actor::Staff, $deal)->contains(fn ($x) => in_array(mb_strtolower(trim($x->label)), TakeSupplierInvoice::EXITS, true));
        if ($billable) {
            $entries = OfferEvent::where('offer_id', $offer->id)->where('type', OfferEventType::StageEntered->value)->where('created_at', '>=', $deal->created_at)
                ->latest('id')->get(['created_at', 'payload'])->filter(fn (OfferEvent $e) => ($e->payload['track'] ?? 'sale') === 'sale')->values();
            $used = $entries->map(fn (OfferEvent $e) => (int) ($e->payload['letter'] ?? 0))->filter()->all();
            $last = $entries->first();
            $forward = $last && ! empty($last->payload['exit']) && empty($last->payload['back']) && ! $deal->reissue_at;
            $from = $forward ? ($entries->get(1)?->created_at ?? $deal->created_at) : $since;
            // «Ответ не нужен» на письме со счётом счёт не отменяет (`handled: false`).
            $invoice = SupplierLetters::replies($offer, $from, handled: false)->first(fn (Message $m) => SupplierLetters::isInvoice($m) && ! in_array($m->id, $used, true));
            if ($invoice && OnInsurerReply::invoiceExit($deal, $invoice)) {
                return ! $apply || app(OnInsurerReply::class)->invoiceArrived($deal, $invoice) ? 'счёт '.$invoice->id : null;
            }
        }
        if (! $position->stage->isLetterStep()) {
            return null;
        }

        // 2. Наше письмо с реквизитами ушло, а шаг его не узнал (список слов стал шире — Prado: «паспорт»). Только шаг реквизитов: там
        // письмо узнаётся по смыслу (`carriesRequisites`); на других шагах любое наше письмо засчиталось бы задним числом — на проде
        // «Лизинг не выдал разрешение» встало бы «Подтверждением покупки». Там письмо засчитывает отправка (`MarkSupplierLetter::sent`).
        if ($position->stage->isRequisitesStep() && in_array($position->letterStatus(), ['unsent', 'failed', 'bounced'], true)
            && ($letter = SupplierLetters::stepLetter($position))) {
            if ($apply) {
                MarkSupplierLetter::credit($position, $offer, $letter);
                $offer->log(OfferEventType::SupplierLetter, $letter->author, ['letter' => $letter->id, 'template_id' => $position->stage->template_id, 'credited' => true]);
            }

            return 'письмо '.$letter->id;
        }

        // 3. Поставщик ответил на засчитанное письмо.
        $letterAt = $position->letterAt();
        if ($position->letterStatus() === 'sent' && $letterAt
            && ($reply = SupplierLetters::replies($offer, $letterAt)->first(fn (Message $m) => SupplierLetters::answersStep($position, $m)))) {
            $apply && OnInsurerReply::mark($deal, $reply);

            return 'ответ '.$reply->id;
        }

        return null;
    }
}
