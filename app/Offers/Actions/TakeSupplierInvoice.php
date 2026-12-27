<?php

namespace App\Offers\Actions;

use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Offers\ReplyReview;
use App\Offers\SupplierInvoice;
use App\Users\User;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Outcome;
use App\Workflow\Track;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * «Счёт получен» (01.12.2026, владелец по 7806/046/03674/26: Альфа прислала счёт, а в шаге — «Показать счёт менеджеру», хотя по
 * схеме «Через Р.О.С.» счёт выставлен на Р.О.С. и платим его мы): поставщику платит не менеджер (`Deal::paysSupplierSelf` — нет) —
 * файл счёта из письма встаёт счётом поставщика без показа менеджеру (его видит CRM, оплачивает Р.О.С. или ПРАЙМ), шаг «Письмо с
 * реквизитами» проходит «Счёт от поставщика получен», письмо разобрано. Менеджер платит по нашему счёту — он уходит, как обычно.
 */
final class TakeSupplierInvoice
{
    public const EXIT = 'счёт от поставщика получен';

    /** Выходы шага, что значат «счёт пришёл»: после реквизитов и сразу, без них (Альфа, «Подтверждение покупки»). */
    public const EXITS = [self::EXIT, 'поставщик сразу выставил счёт', 'новый счёт получен'];

    public function __construct(private TakeExit $take) {}

    public function __invoke(Deal $deal, User $by): ?Media
    {
        return DB::transaction(function () use ($deal, $by) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            $reviews = ReplyReview::pending()->where('deal_id', $deal->id)->with('message.attachments')->get();
            $letters = $reviews->pluck('message')->filter(fn ($m) => $m && (\App\Offers\SupplierLetters::isInvoice($m) || \App\Offers\LetterTopic::of($m) === \App\Offers\LetterTopic::Invoice));
            if ($letters->isEmpty()) {
                throw ValidationException::withMessages(['invoice' => 'Письма со счётом на разборе нет']);
            }
            $ids = $letters->pluck('id')->all();
            $files = $deal->offer->getMedia('papers')->filter(fn (Media $m) => in_array((int) $m->getCustomProperty('letter'), $ids, true));
            $bill = $files->filter(fn (Media $m) => $m->mime_type === 'application/pdf')->sortByDesc('id')->first() ?? $files->sortByDesc('id')->first();
            if ($bill) {
                SupplierInvoice::mark($bill, managers: $deal->paysSupplierSelf());
            }
            $stage = $deal->offer->unsetRelation('positions')->position(Track::Sale)?->stage;
            $exit = $stage?->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $x) => in_array(mb_strtolower(trim($x->label)), self::EXITS, true));
            if ($exit) {
                ($this->take)($deal->offer, $exit, Actor::Staff, $by, ['letter' => $letters->last()->id]);
            }
            ReplyReview::finish($reviews, $by);
            $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Счёт поставщика из письма '.$letters->last()->date_at->timezone('Europe/Moscow')->format('d.m')
                .($deal->paysSupplierSelf() ? '' : ': платим мы, менеджеру не показан'), 'letter' => $letters->last()->id]);
            DB::afterCommit(fn () => Disclose::publish($deal));

            return $bill;
        });
    }
}
