<?php

namespace App\Chats\Actions;

use App\Billing\Actions\AttachPaymentSlip;
use App\Billing\Actions\StorePartyCard;
use App\Billing\Actions\StorePassportScan;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Chats\AuthorKind;
use App\Chats\Chat;
use App\Chats\ChatFiles;
use App\Chats\File;
use App\Chats\Message;
use App\Http\Cabinet\PassportScanController;
use App\Media\DocumentRefused;
use App\Media\PhotosPdf;
use App\Offers\Actions\AddPaymentProof;
use App\Offers\Actions\AttachSignedContract;
use App\Offers\Actions\OpenBuyerDraft;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\OfferEventType;
use App\Users\User;
use App\Workflow\Actions\AnswerRequirement;
use App\Workflow\Actions\AttachRequirementFiles;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Asks;
use App\Workflow\Requirement;
use App\Workflow\Track;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Файл чата сделки — в сделку (10.12.2026, владелец по 6492/046/03535/26: «менеджер прислал фотки в чат, пришлось вручную скачивать
 * и отправлять, это не дело»). Одна дверь для «Это…» в просмотре файла чата (сотрудник и сам менеджер) и для окна менеджеру при
 * отправке («Это паспорт / реквизиты / договор / платёжка», `x-chat.doc-ask`). Файл чата остаётся в чате, в сделку ложится копия
 * через прежние двери: скан паспорта (`StorePassportScan`), карточка организации (`StorePartyCard`), подписанный договор
 * (`AttachSignedContract::byHolder`), документ об оплате (`AttachPaymentSlip::put` или просьба шага оплаты). Чем лёг — на файле
 * (`chat_files.deal_as`, плашка на фото); тот же вид второй раз не кладём.
 *
 * Покупателя по договору нет — паспорт и реквизиты ложатся в черновик покупателя (`OpenBuyerDraft`), как плиткой вида: поля
 * заполнит распознавание, а покупателем он станет, когда его сохранят — ответ ведёт в сделку с открытой шторкой черновика
 * (`?buyer=new`, `cabinet.deals.buyer-draft`).
 */
final class FileToDeal
{
    /** Вид → слово меню и плашки. */
    public const KINDS = [
        'passport' => 'Паспорт',
        'reg' => 'Прописка',
        'card' => 'Реквизиты организации',
        'contract' => 'Договор',
        'payment' => 'Документ об оплате',
    ];

    /** Плашка на фото: «Паспорт в сделке». */
    public const MARKS = [
        'passport' => 'Паспорт',
        'reg' => 'Прописка',
        'card' => 'Реквизиты',
        'contract' => 'Договор',
        'payment' => 'Документ об оплате',
    ];

    /** Вид, что берёт все файлы сообщения одним документом: страницы договора, чека, карточки — одним сообщением. */
    private const WHOLE = ['card', 'contract', 'payment'];

    /**
     * Сделка чата, куда класть: чат площадки по машине с менеджером (не личка, не обращение), его сделка по этой машине идёт
     * (`Deal::forManager`, не закрыта). Иначе — null: ни «Это…», ни окон при отправке.
     */
    public static function dealOf(?Chat $chat): ?Deal
    {
        if (! $chat || ! $chat->offer_id || $chat->manager_id || ! $chat->user_id) {
            return null;
        }
        $deal = Deal::where('offer_id', $chat->offer_id)->where('buyer_id', $chat->user_id)->whereNull('cancelled_at')->latest('id')->first();

        return $deal && $deal->isLive() && $deal->holderEditable() ? $deal : null;
    }

    /** Кто может разложить файлы сообщения: сотрудник сделок (вторая сторона чата) — любые, менеджер — только свои. */
    public static function allows(Chat $chat, Message $message, ?User $user): bool
    {
        if (! $user || $message->isDeleted() || $message->chat_id !== $chat->id) {
            return false;
        }
        if ($chat->isCounterpart($user)) {
            return true;
        }

        return $chat->user_id === $user->id && $message->author_id === $user->id && $message->author_kind === AuthorKind::Participant;
    }

    /**
     * @param  Collection<int, File>  $files  файлы одного сообщения: выбранный в просмотре или все, что отправил менеджер
     * @return array{toast: string, open: ?string}
     */
    public function __invoke(Deal $deal, Collection $files, string $as, User $by): array
    {
        if (! isset(self::KINDS[$as])) {
            throw ValidationException::withMessages(['as' => 'Неизвестный вид документа']);
        }
        if ($files->isEmpty()) {
            throw ValidationException::withMessages(['file' => 'Файла нет']);
        }
        // Договор, чек и карточка — страницами одного сообщения: все его файлы одним документом.
        if (in_array($as, self::WHOLE, true)) {
            $files = File::where('message_id', $files->first()->message_id)->orderBy('id')->get();
        }
        $fresh = $files->reject(fn (File $f) => $f->deal_as === $as)->values();
        if ($fresh->isEmpty()) {
            return ['toast' => 'Уже в сделке', 'open' => null];
        }
        $uploads = $fresh->map(fn (File $f) => ChatFiles::upload($f))->filter()->values()->all();
        if (! $uploads) {
            throw ValidationException::withMessages(['file' => 'Файл не нашёлся']);
        }
        $deal->loadMissing(['offer', 'buyer']);
        try {
            $open = match ($as) {
                'passport', 'reg' => $this->passport($deal, $uploads, $as, $by),
                'card' => $this->card($deal, $uploads, $by),
                'contract' => $this->contract($deal, $uploads, $by),
                'payment' => $this->payment($deal, $uploads, $by),
            };
        } catch (DocumentRefused $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        File::whereKey($fresh->pluck('id'))->update(['deal_as' => $as, 'deal_at' => now()]);
        $deal->offer->log(OfferEventType::Note, $by, ['text' => self::MARKS[$as].' из чата '.match ($as) { 'reg' => 'перенесена', 'card' => 'перенесены', default => 'перенесён' }.' в сделку']);

        return ['toast' => self::MARKS[$as].' в сделке', 'open' => $open];
    }

    /**
     * Скан паспорта: покупатель по договору — его контрагент (страница нового заменяет прежнюю), нет — черновик покупателя.
     * Организации паспорт не кладём.
     *
     * @param  list<UploadedFile>  $uploads
     */
    private function passport(Deal $deal, array $uploads, string $as, User $by): ?string
    {
        foreach ($uploads as $file) {
            if (! str_starts_with((string) $file->getMimeType(), 'image/') && $file->getMimeType() !== 'application/pdf') {
                throw ValidationException::withMessages(['file' => 'Паспорт принимается фото или PDF']);
            }
        }
        [$party, $draft] = $this->buyer($deal, $by, person: true);
        app(StorePassportScan::class)($party, $as === 'reg' ? 'reg' : 'main', $uploads, $by);
        app(PassportScanController::class)->resync($party->fresh(), $by, app(SyncDealInvoices::class));

        return $draft ? $this->draftUrl($deal, $by) : null;
    }

    /**
     * Карточка организации: покупатель — ИП или организация — его контрагент, иначе черновик организации (вид по ИНН поправит
     * чтение, `ReadCard::kindByInn`).
     *
     * @param  list<UploadedFile>  $uploads
     */
    private function card(Deal $deal, array $uploads, User $by): ?string
    {
        [$party, $draft] = $this->buyer($deal, $by, person: false);
        app(StorePartyCard::class)($party, $uploads, $by);
        app(PassportScanController::class)->resync($party->fresh(), $by, app(SyncDealInvoices::class));

        return $draft ? $this->draftUrl($deal, $by) : null;
    }

    /** @param  list<UploadedFile>  $uploads */
    private function contract(Deal $deal, array $uploads, User $by): ?string
    {
        if (! AttachSignedContract::allows($deal)) {
            throw ValidationException::withMessages(['file' => 'К этой сделке договор не приложить']);
        }
        $doc = app(PhotosPdf::class)->upload($uploads, 'Договор купли-продажи', $deal->offer->title());
        app(AttachSignedContract::class)->byHolder($deal, $by, [$doc['file']], named: true, fromChat: true);

        return null;
    }

    /**
     * Документ об оплате — как «Это чек об оплате» под фото (`Cabinet\DealController::chatFiles`) и «Приложить за менеджера»
     * (`Admin\PaymentProofController`): наш счёт документом (Р.О.С., ПРАЙМ) — к заявке; иначе — в просьбу шага оплаты и его ответ
     * «Оплатил, документ приложен» (сотрудник — за менеджера); шаг оплаты уже пройден — ещё документ к той же оплате
     * (`AddPaymentProof`). Оплату не ждали вовсе — ошибка словами.
     *
     * @param  list<UploadedFile>  $uploads
     */
    private function payment(Deal $deal, array $uploads, User $by): ?string
    {
        $requirement = $deal->openRequirement()->with('stage.exits')->first();
        $stage = $requirement?->stage ?? $deal->offer->position(Track::Sale)?->stage;
        // Шаг оплаты пройден, а поставщик просит новый документ (18.12.2026) — ещё лист к той же оплате, шаг не трогаем.
        if ($deal->paidProof() && ! AttachPaymentSlip::billFor($deal, $stage)) {
            app(AddPaymentProof::class)($deal, app(PhotosPdf::class)->upload($uploads, 'Документ об оплате', $deal->offer->title())['file'], $by, chat: true);

            return null;
        }
        if ($gap = $deal->signingCityGap($stage)) {
            throw ValidationException::withMessages(['file' => $gap]);
        }
        $doc = fn () => app(PhotosPdf::class)->upload($uploads, 'Документ об оплате', $deal->offer->title())['file'];
        if ($bill = AttachPaymentSlip::billFor($deal, $stage)) {
            app(AttachPaymentSlip::class)->put($bill, $by, $doc());

            return null;
        }
        if (! $requirement || $requirement->asks !== Asks::Document || ! $requirement->stage?->isPayStep()) {
            throw ValidationException::withMessages(['file' => AddPaymentProof::NOT_NOW]);
        }
        app(AttachRequirementFiles::class)($requirement, $doc(), named: true);
        $move = $deal->proofMove($requirement->stage);
        if (! $move) {
            return null;
        }
        if ($by->id === $deal->buyer_id) {
            // Файлы уже в чате — ответ в чат без вложения (`StepAsk::answer`).
            app(AnswerRequirement::class)($requirement->fresh(), $move, $by, [], ['chat' => true]);
        } else {
            DB::transaction(function () use ($deal, $move, $by) {
                Requirement::closeOpen($deal, $move->stage_id, ['exit' => $move->label, 'closed_by' => 'staff', 'by' => $by->id]);
                app(TakeExit::class)($deal->offer, $move, Actor::Manager, $by, ['for' => 'manager']);
            });
        }

        return null;
    }

    /**
     * Контрагент покупателя для скана: выбранный по договору (паспорт — физлицо или ИП, карточка — ИП или организация), иначе
     * черновик (`OpenBuyerDraft`). Покупатель не того вида и сменить нельзя — ошибка словами.
     *
     * @return array{0: Party, 1: bool} контрагент и «это черновик»
     */
    private function buyer(Deal $deal, User $by, bool $person): array
    {
        $contract = DealContract::for($deal)->loadMissing(['buyer.party', 'draftParty']);
        $fits = fn (?PartyKind $k) => $person
            ? in_array($k, [PartyKind::Person, PartyKind::Entrepreneur, PartyKind::SelfEmployed], true)
            : in_array($k, [PartyKind::Company, PartyKind::Entrepreneur], true);
        if ($contract->buyer) {
            $party = $contract->buyer->party ?? Party::forUser($contract->buyer);
            if ($fits($party->kind)) {
                return [$party, false];
            }
            if ($person) {
                throw ValidationException::withMessages(['file' => 'Покупатель оформлен организацией, паспорт ему не нужен']);
            }
        }
        $draft = $contract->draftParty;
        if ($draft && $fits($draft->kind)) {
            return [$draft, true];
        }
        // Черновик организации с карточкой паспортом не перекрашиваем; физлицо с паспортом и карточка — это ИП.
        if ($person && $draft?->getMedia('card')->isNotEmpty()) {
            throw ValidationException::withMessages(['file' => 'Покупатель в сделке оформлен организацией, паспорт ему не нужен']);
        }
        $kind = $person ? 'person' : ($draft?->getMedia('passport')->isNotEmpty() ? 'ip' : 'company');
        app(OpenBuyerDraft::class)($deal, $kind);

        return [DealContract::for($deal)->fresh()->draftParty, true];
    }

    /** Сделка с открытой шторкой черновика покупателя: менеджеру — его сделка на сайте, сотруднику — машина в CRM. */
    private function draftUrl(Deal $deal, User $by): string
    {
        $path = $by->id === $deal->buyer_id ? $deal->href() : '/offers/'.$deal->offer->number;

        return Chat::carHref($deal->offer, $by, $path).(str_contains($path, '?') ? '&' : '?').'buyer=new';
    }
}
