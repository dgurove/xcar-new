<?php

namespace App\Workflow\Actions;

use App\Chats\ManagerSays;
use App\Live\RefreshDeal;
use App\Media\DocName;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Users\User;
use App\Workflow\Asks;
use App\Workflow\Position;
use App\Workflow\Requirement;
use App\Workflow\Track;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * «Убрать» своего файла менеджером (04.12.2026, владелец: «приложили платёжку или договор — никак не могут убрать, должны видеть, что
 * прикреплено, и убирать / добавлять»; Макаров приложил к Газели не тот договор, шаг тут же прошёл). Файл документа шага его сделки
 * (договор, документ об оплате, любой «приложите документ») или подписанный договор сделки:
 * - просьба ещё открыта — просто убрать;
 * - шаг прошёл этим файлом, а сделка стоит на шаге сразу за ним (никто её дальше не вёл) — убрать; листов у шага не осталось — сделка
 *   назад на этот шаг (`PlaceOnStage`), он снова ждёт документ;
 * - сделку повели дальше или документ об оплате ушёл поставщику письмом — нельзя, пишут в чат (сотрудники — «Не тот файл…»);
 * - лист доложен после пройденного шага (`AddPaymentProof`) — убрать, шаг не трогается.
 * Удаление — общим ядром «Не тот файл…» (`RejectManagerFile::drop`: копии договора, отметка «подписан»). В чат — его сообщением.
 */
final class RemoveManagerFile
{
    public const LATE = 'Уже приняли, убрать можно через чат';

    public const SENT = 'Ушёл поставщику, убрать можно через чат';

    public function __construct(private PlaceOnStage $place) {}

    /** Почему менеджеру нельзя убрать файл; null — можно. Чужой файл — 404. */
    public static function refusal(Deal $deal, Media $media): ?string
    {
        abort_unless(self::belongs($deal, $media), 404);
        if (! $deal->isActive()) {
            return 'Сделка закрыта, убрать можно через чат';
        }
        $position = $deal->offer?->position(Track::Sale);
        foreach (self::holders($deal, $media)->filter->done_at as $req) {
            // Доложен после пройденного шага (`AddPaymentProof`, 18.12.2026): шаг прошёл не им, убрать — ничего не вернуть.
            if (self::addedLater($req, $media)) {
                continue;
            }
            if (! self::justPassed($req, $position)) {
                return self::LATE;
            }
            if ($req->stage?->isPayStep() && $position?->letterStatus() === 'sent') {
                return self::SENT;
            }
        }

        return null;
    }

    /** Убрать — значит вернуть пройденный шаг: у него это единственный лист (текст «Вы уверены?»). */
    public static function returnsStep(Deal $deal, Media $media): bool
    {
        return self::holders($deal, $media)->filter->done_at->contains(fn (Requirement $r) => $r->getMedia('files')->count() < 2);
    }

    public function __invoke(Deal $deal, Media $media, User $by): void
    {
        abort_unless($deal->buyer_id === $by->id, 404);
        if ($why = self::refusal($deal, $media)) {
            throw ValidationException::withMessages(['file' => $why]);
        }
        $offer = $deal->offer;
        $name = \App\Media\WebpJpeg::name(DocName::of($media));
        $holders = self::holders($deal, $media);
        $contract = $media->collection_name === 'signed_contract' || $holders->contains(fn (Requirement $r) => $r->stage?->aboutContract());

        DB::transaction(function () use ($deal, $media, $by, $offer, $name, $holders, $contract) {
            RejectManagerFile::drop($deal, $media, $contract);
            $offer->log(OfferEventType::Note, $by, ['text' => 'Файл «'.$name.'» убрал '.$by->shortName()]);
            ManagerSays::post($offer, $by, 'Убрал файл «'.$name.'»');
            // Шаг прошёл этим документом, а листов у него не осталось — назад на него: снова ждёт документ.
            $back = $holders->filter->done_at->first(fn (Requirement $r) => $r->fresh()->getMedia('files')->isEmpty());
            if ($back?->stage) {
                ($this->place)($offer, $back->stage, $by, back: true);
            }
        });
        RefreshDeal::of($deal);
    }

    /** Файл этой сделки: просьбы шага с документом или подписанный договор. */
    private static function belongs(Deal $deal, Media $media): bool
    {
        if ($media->model_type === Deal::class) {
            return (int) $media->model_id === $deal->id && $media->collection_name === 'signed_contract';
        }

        return $media->model_type === Requirement::class && $media->collection_name === 'files'
            && Requirement::whereKey($media->model_id)->where('deal_id', $deal->id)->where('asks', Asks::Document->value)->exists();
    }

    /**
     * Просьбы, где лежит файл: сама его и (договор) копии того же листа (`Requirement::askFor` копирует подписанный договор сделки).
     *
     * @return Collection<int, Requirement>
     */
    private static function holders(Deal $deal, Media $media): Collection
    {
        $sha = $media->getCustomProperty('sha');

        return Requirement::with(['stage.exits', 'media'])->where('deal_id', $deal->id)->where('asks', Asks::Document->value)->get()
            ->filter(fn (Requirement $r) => $r->getMedia('files')->contains(fn (Media $m) => $m->id === $media->id
                || ($sha && $m->getCustomProperty('sha') === $sha)))
            ->values();
    }

    /** Лист лёг в просьбу позже её ответа (минута запаса: «Приложить» и ответ шага — одним запросом), а до него в ней уже были листы. */
    private static function addedLater(Requirement $req, Media $media): bool
    {
        return (int) $media->model_id === $req->id && $media->created_at && $req->done_at && $media->created_at->gt($req->done_at->copy()->addMinute())
            && $req->getMedia('files')->contains(fn (Media $m) => $m->id !== $media->id && $m->created_at?->lte($req->done_at->copy()->addMinute()));
    }

    /**
     * Шаг прошёл этим ответом, и сделка стоит там, куда её привёл сам ответ: на шаге за ним, вошла тогда же (ответ и вход — одной
     * записью, секунды). Сдвинули после — даже на соседний шаг тем же выходом — уже нельзя.
     */
    private static function justPassed(Requirement $req, ?Position $position): bool
    {
        return $position && $req->stage && $req->stage_id !== $position->stage_id
            && $req->stage->exits->contains(fn ($exit) => $exit->to_stage_id === $position->stage_id)
            && $position->entered_at && abs($position->entered_at->diffInSeconds($req->done_at)) <= 5;
    }
}
