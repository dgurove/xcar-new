<?php

namespace App\Offers\Actions;

use App\Chats\ManagerSays;
use App\Chats\Needs;
use App\Live\RefreshDeal;
use App\Notifications\DealEventNotice;
use App\Notifications\Notify;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Users\User;
use App\Workflow\Actions\AttachRequirementFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Ещё документ об оплате после пройденного шага оплаты (18.12.2026, Freelander 0810/046/01208/25: поставщик подтвердил оплату, а
 * потом попросил платёжное поручение с ФИО плательщика — менеджеру было некуда его приложить). Одна дверь у сделки на сайте
 * («Приложить ещё» в «Счёте поставщика», `Cabinet\DealController::payProofDoc`) и у «Это платёжка» в чате (`FileToDeal::payment`).
 *
 * Документ ложится в ту же просьбу шага оплаты (`Deal::paidProof`) — шаг не трогаем; «PDF для страховой» и вложение письма
 * «Документ об оплате» (`PaymentProofPdf`) берут его сами. Сотрудникам: строка «Истории», сообщение менеджера в чате с файлом (из
 * чата файл уже там) и громкое уведомление «Новый документ об оплате» — переслать поставщику.
 */
final class AddPaymentProof
{
    public const NOT_NOW = 'Сейчас оплату не ждём: документ об оплате прикладывают на шаге оплаты';

    public function __construct(private AttachRequirementFiles $attach) {}

    /** Готовый документ (`PhotosPdf`: фото и файлы одним PDF под названием человека). `chat` — файл уже в чате его сообщением. */
    public function __invoke(Deal $deal, UploadedFile $doc, User $by, bool $chat = false): Media
    {
        $requirement = $deal->paidProof() ?? throw ValidationException::withMessages(['file' => self::NOT_NOW]);
        $before = $requirement->getMedia('files')->pluck('id');
        ($this->attach)($requirement, $doc, named: true);
        $media = $requirement->fresh()->getMedia('files')->whereNotIn('id', $before)->last()
            ?? throw ValidationException::withMessages(['file' => 'Документ не сохранился, нужно ещё раз']);
        $offer = $deal->offer;
        $manager = ManagerSays::own($by) && $deal->buyer_id === $by->id;

        // Просили «Попросить новый документ» (`AskPaymentProof`) — ответ ей цитатой, просьба закрыта.
        $asked = Needs::open($deal, Needs::PROOF);

        DB::transaction(function () use ($deal, $offer, $by, $media, $chat, $manager, $asked) {
            // Из чата строку «Истории» пишет `FileToDeal` («Документ об оплате из чата перенесён в сделку»), и файл уже в чате.
            if (! $chat) {
                $offer->log(OfferEventType::Note, $by, ['text' => 'Новый документ об оплате приложил '.$by->shortName()]);
                // Сам менеджер с сайта — его сообщением с файлом: в чате видно, что и когда.
                $manager && ManagerSays::post($offer, $by, 'Приложил новый документ об оплате', $asked, media: [$media]);
            }
            // Сотрудник за менеджера — площадка отвечает на просьбу «приложили сами»; менеджер сам — только отметка.
            Needs::done($deal, Needs::PROOF, $by, 'Документ об оплате приложили сами');
            DB::afterCommit(fn () => Notify::toDeals(DealEventNotice::paymentProofAdded($deal, $by), $by));
        });
        RefreshDeal::of($deal);

        return $media;
    }
}
