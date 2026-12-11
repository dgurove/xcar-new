<?php

namespace App\Offers\Actions;

use App\Live\RefreshDeal;
use App\Media\PhotoIngest;
use App\Offers\Deal;
use App\Offers\DealState;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Users\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Подписанный договор, сделанный вне системы (15.11.2026, владелец: «часто договор формируется вручную вне системы —
 * ОБЯЗАТЕЛЬНО возможность и у менеджера в сделке, и у сотрудников в CRM прикрепить подписанный договор, сразу, без
 * необходимости указывать покупателя»; 735163/2026 стояла на «Оплате поставщику», и приложить было некуда — договор
 * принимала только просьба шага «Подписание договора»). Одна дверь сайта (`Cabinet\DealController::signed`) и CRM
 * (`Admin\DealController::signed`): файл — в сделку (`signed_contract`), первый — отметка «договор подписан»
 * (`MarkContractSigned`: покупателя и его данных не просим, стоит на шаге договора — проходит его). Дошла сделка до шага
 * договора потом — файлы встают в его просьбу сами (`Requirement::askFor`).
 */
final class AttachSignedContract
{
    public function __construct(private PhotoIngest $ingest, private MarkContractSigned $mark) {}

    /** Приложить можно всегда, кроме отменённой и аукциона (у аукциона договора с менеджером нет). */
    public static function allows(?Deal $deal): bool
    {
        return $deal !== null && $deal->state !== DealState::Cancelled && ! $deal->isAuction();
    }

    /**
     * Договор от держателя сделки (сайт, файл из чата — `Chats\Actions\FileToDeal`): шаг договора у него открыт — файлы в просьбу шага и
     * сразу ответ «Договор приложен» (18.11.2026, владелец: «убирай чек-лист договора»), иначе — в сделку. Сотрудник — всегда в сделку.
     *
     * @param  list<UploadedFile>  $files
     */
    public function byHolder(Deal $deal, User $by, array $files, bool $named = false, bool $fromChat = false): void
    {
        $requirement = $deal->buyer_id === $by->id ? $deal->openRequirement()->with('stage.exits')->first() : null;
        if ($requirement && $requirement->asks === \App\Workflow\Asks::Document && $requirement->stage?->aboutContract() && ! $requirement->stage->isPayStep()
            && ($move = $deal->soleMove($requirement->stage))) {
            foreach ($files as $file) {
                app(\App\Workflow\Actions\AttachRequirementFiles::class)($requirement, $file, $named);
            }
            app(\App\Workflow\Actions\AnswerRequirement::class)($requirement->fresh(), $move, $by);
            \App\Chats\Needs::done($deal, \App\Chats\Needs::SIGNED, $by, null);

            return;
        }
        $media = [];
        foreach ($files as $file) {
            $media[] = $this($deal, $file, $by, $named);
        }
        // Менеджер приложил договор сам на сайте: в чат сделки его сообщением с файлом (11.12.2026, владелец: «чтобы в чат от его
        // имени отправлялось, что он договор прикрепил»). Из чата файл уже там; ответ шага «Договор приложен» тогда молчит (`MarkContractSigned`).
        if (! $fromChat && $deal->buyer_id === $by->id && \App\Chats\ManagerSays::own($by)) {
            \App\Chats\ManagerSays::post($deal->offer, $by, 'Договор приложен', media: $media);
        }
    }

    /** @param  bool  $named  готовый документ «Приложить» (`PhotosPdf::upload`): под названием человека, как есть */
    public function __invoke(Deal $deal, UploadedFile $file, User $by, bool $named = false): Media
    {
        if (! self::allows($deal)) {
            throw ValidationException::withMessages(['file' => 'К этой сделке договор не приложить']);
        }
        $media = $named ? self::named($deal, $file, $by) : self::store($this->ingest, $deal, $file, $by);
        Offer::find($deal->offer_id)?->log(OfferEventType::Note, $by, ['text' => 'Подписанный договор приложил '.$by->shortName()]);
        if (MarkContractSigned::allows($deal)) {
            ($this->mark)($deal, $by);
            // Отметку ставит свежая строка под замком — эта копия о ней не знает, и второй файл той же отправки снова звал отметку
            // и падал «Отметить договор подписанным сейчас нельзя» (24.11.2026, сделка 351: четыре страницы договора разом).
            $deal->refresh();
        }
        // Просили фото подписанного договора (`Chats\Needs`) — приложили за менеджера: ему в чат, сам — только отметка.
        \App\Chats\Needs::done($deal, \App\Chats\Needs::SIGNED, $by, 'Подписанный договор приложили сами');
        RefreshDeal::of($deal);

        return $media;
    }

    /** Кто приложил — `by` в свойствах файла: строка файла пишет его имя (11.12.2026, `x-route.manager-file`). */
    private static function named(Deal $deal, UploadedFile $file, User $by): Media
    {
        $title = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $ext = strtolower($file->getClientOriginalExtension());
        $taken = $deal->getMedia('signed_contract')->pluck('file_name')->all();
        for ($n = 1; in_array($name = $title.($n > 1 ? ' '.$n : '').'.'.$ext, $taken, true); $n++);

        return $deal->addMedia($file)->usingFileName($name)->usingName($title)->withCustomProperties(['title' => $title, 'by' => $by->id])->toMediaCollection('signed_contract');
    }

    /** Снимок — через `PhotoIngest` (HEIC — в JPEG, размер), остальное — как есть с чистым именем, как файл шага. */
    private static function store(PhotoIngest $ingest, Deal $deal, UploadedFile $file, User $by): Media
    {
        if (str_starts_with((string) $file->getMimeType(), 'image/')) {
            // Имя снимка — то, с каким его загрузили («договор стр2»), а не случайное имя файла на диске (`DocName`).
            $title = mb_substr(trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)), 0, \App\Media\DocName::MAX);

            return $ingest->fromUpload($deal, 'signed_contract', $file, ($title !== '' ? ['title' => $title] : []) + ['by' => $by->id]);
        }
        $name = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);

        return $deal->addMedia($file)->usingFileName((trim(preg_replace('/[^\p{L}\p{N}._-]+/u', '-', $name), '-.') ?: 'dogovor').'.'.strtolower($file->getClientOriginalExtension()))
            ->withCustomProperties(['by' => $by->id])->toMediaCollection('signed_contract');
    }

    /** Убрать файл: отметку «подписан» не снимает (шаги уже пройдены). */
    public static function remove(Deal $deal, Media $media, User $by): void
    {
        abort_unless($media->model_type === Deal::class && (int) $media->model_id === $deal->id && $media->collection_name === 'signed_contract', 404);
        // Копии листа в просьбах шагов договора и отметка «подписан» — тем же ядром, что «Не тот файл…» (04.12.2026: отметка оставалась).
        \App\Workflow\Actions\RejectManagerFile::drop($deal, $media, contract: true);
        Offer::find($deal->offer_id)?->log(OfferEventType::Note, $by, ['text' => 'Файл подписанного договора убрал '.$by->shortName()]);
        RefreshDeal::of($deal);
    }
}
