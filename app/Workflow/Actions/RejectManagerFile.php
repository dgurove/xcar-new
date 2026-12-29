<?php

namespace App\Workflow\Actions;

use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Live\RefreshDeal;
use App\Media\DocName;
use App\Notifications\Notify;
use App\Offers\Deal;
use App\Offers\Documents\SignedContractPdf;
use App\Offers\OfferEventType;
use App\Users\User;
use App\Workflow\Requirement;
use App\Workflow\Track;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * «Не тот файл…» (01.12.2026, просьба сотрудников: «менеджер прикрепил какую-то хрень, а не договор или не платёжку — удалить и
 * заново запросить»). Файл, что прислал менеджер к просьбе шага или подписанным договором, удаляется (и его копии: просьба шага
 * договора копирует подписанный договор сделки, `Requirement::askFor`); сделка снова ждёт этот документ:
 * - просьба ещё открыта — тот же шаг, менеджеру в чат причина и та же просьба уведомлением заново;
 * - шаг прошёл этим ответом — сделка возвращается на него (`PlaceOnStage`, назад): новая просьба, чат и уведомление встают сами;
 * - подписанный договор — отметка «подписан», если других листов нет, снимается.
 * Нельзя: сделка закрыта; документ об оплате уже ушёл письмом поставщику (тогда пишут ему сами).
 */
final class RejectManagerFile
{
    public function __construct(private PlaceOnStage $place) {}

    public function __invoke(Deal $deal, Media $media, string $reason, User $by): void
    {
        abort_unless($deal->isActive(), 422, 'Сделка закрыта, сначала «Снова в работу»');
        $offer = $deal->offer;
        $name = DocName::of($media);
        $req = $media->model instanceof Requirement && $media->model->deal_id === $deal->id ? $media->model : null;
        $contract = ($media->model instanceof Deal && $media->model->id === $deal->id && $media->collection_name === 'signed_contract')
            || ($req && $req->stage?->aboutContract());
        abort_unless($req || $contract, 404);
        $position = $offer->position(Track::Sale);
        if ($req && $req->done_at && $req->stage_id !== $position?->stage_id && $req->stage?->isPayStep() && $position?->letterStatus() === 'sent') {
            throw ValidationException::withMessages(['file' => 'Документ уже отправлен поставщику, нужно написать ему вручную']);
        }

        DB::transaction(function () use ($deal, $media, $req, $contract, $reason, $by, $offer, $name, $position) {
            self::drop($deal, $media, $contract);
            $offer->log(OfferEventType::Note, $by, ['text' => 'Не тот файл «'.$name.'»: '.$reason]);

            $chat = app(OpenChat::class)($offer, $deal->buyer, greet: false);
            $what = $contract ? 'подписанный договор купли-продажи' : mb_strtolower(mb_substr((string) ($req?->title ?? 'документ'), 0, 1)).mb_substr((string) ($req?->title ?? 'документ'), 1);
            app(PlatformMessage::class)($chat, 'Файл «'.$name.'» не подошёл: '.$reason.'. Нужно приложить '.$what.' ещё раз: '.$offer->title(),
                ask: $contract ? \App\Chats\Needs::SIGNED : \App\Chats\Needs::FILE);

            // Шаг прошёл этим ответом — назад на него: новая просьба и уведомление встают сами (`EnterStage` → `Notify::stageEntered`).
            $back = $req?->done_at && $req->stage && $req->stage_id !== $position?->stage_id ? $req->stage : null;
            if ($back) {
                ($this->place)($offer, $back, $by, back: true);
            } elseif ($req && ! $req->done_at && $deal->buyer) {
                Notify::yourTurn($deal->buyer, $req);
            }
        });
        RefreshDeal::of($deal);
    }

    /**
     * Удалить файл менеджера (общее у «Не тот файл…» и «Убрать» самого менеджера, `RemoveManagerFile`): подписанный договор лежит и
     * в сделке, и копиями в просьбах шагов договора — уходят все копии; листов договора не осталось — отметка «подписан» снимается.
     */
    public static function drop(Deal $deal, Media $media, bool $contract): void
    {
        $sha = $media->getCustomProperty('sha');
        $media->delete();
        if ($contract && $sha) {
            $deal->getMedia('signed_contract')->filter(fn ($m) => $m->getCustomProperty('sha') === $sha)->each->delete();
            Requirement::where('deal_id', $deal->id)->get()->each(fn (Requirement $r) => $r->getMedia('files')
                ->filter(fn ($m) => $m->getCustomProperty('sha') === $sha)->each->delete());
        }
        $deal->unsetRelation('media');
        if ($contract && SignedContractPdf::files($deal->fresh())->isEmpty() && $deal->contract_signed_at) {
            $deal->forceFill(['contract_signed_at' => null, 'contract_signed_by' => null])->save();
        }
    }
}
