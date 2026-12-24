<?php

namespace App\Mail\Jobs;

use App\Cars\Jobs\ReadCarDocs;
use App\Cars\Progress;
use App\Live\Publisher;
use App\Live\Topics;
use App\Mail\Actions\PinThread;
use App\Mail\Attachment;
use App\Mail\Extraction\ArchivePhotoExtractor;
use App\Mail\Extraction\AttachmentClassifier;
use App\Mail\Extraction\AttachmentImporter;
use App\Mail\Extraction\CloudShare;
use App\Mail\Extraction\Intent;
use App\Mail\Scan\AutoScan;
use App\Mail\Thread;
use App\Media\Hidden;
use App\Offers\Events\OfferStateChanged;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Park\Actions\AutoSale;
use App\Park\LettersPurge;
use App\Park\PhotoStage;
use App\Park\Vehicle;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ветка привязана к машине — её файлы в медиатеке этой машины. Одна джоба на
 * все случаи: привязка сама по коду или VIN, руками, «Завести» из кандидата,
 * новое письмо в уже привязанной ветке. Сначала закрепить вложения в blobs
 * (письма страховых — по 30 кадров, из ящика это минуты), потом разобрать:
 * документы в `papers`, фото и архивы в `photos`. Что уже лежит — по
 * отпечатку `sha` — не дублируется. У предложения с ТС парковки файлы — у ТС
 * (машина одна). В оффер, который уже не черновик, кадры ложатся скрытыми: что
 * на сайте — решает сотрудник глазом в полосе.
 */
final class ImportThreadFiles implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Ход до того, как работник взял задачу (`attachNow`). */
    public const QUEUED = 'Прикрепляем фото';

    public int $timeout = 1500;

    public int $tries = 2;

    /** Замок «эта ветка уже стоит» — не дольше задачи: не поставленная не держит его вечно. */
    public int $uniqueFor = 1800;

    /**
     * @param  ?int  $messageId  только одно письмо (пришло в привязанную ветку); null — вся ветка
     * @param  ?int  $expected  сколько кадров ждём (`attachNow`): заглушки в ряду фото с первой секунды
     */
    public function __construct(public int $threadId, public ?int $messageId = null, public ?int $expected = null, public bool $documentsOnly = false)
    {
        $this->onConnection('database-long')->onQueue('files')->afterCommit();
    }

    /**
     * Задача легла в очередь (`JobQueued` — после коммита, откаченная транзакция её не ставит): в ход машины, черновик из
     * письма читается, когда доехали файлы всех веток (`Progress::busy`).
     */
    public function announce(): void
    {
        [$model] = self::target(Thread::find($this->threadId));
        $model && Progress::queue($model, $this->task(), self::QUEUED, $this->expected);
    }

    /**
     * Упала или убита дважды — ход снять и дать подвести итог (26.11.2026): иначе «Прикрепляем фото» держал чтение документов,
     * черновик из письма и «Сразу в продажу» до истечения хода.
     */
    public function failed(?\Throwable $e): void
    {
        [$model] = self::target(Thread::find($this->threadId));
        if ($model) {
            Progress::done($model, $this->task());
            AutoScan::filesArrived($model);
        }
    }

    /** Ключ хода — как замок уникальности: задача всей ветки и задача одного письма не стирают ход друг друга. */
    private function task(): string
    {
        return Progress::MAIL.':'.$this->threadId.':'.($this->messageId ?? 'all');
    }

    /** Замок на ветку и письмо: ждущая джоба одного письма не должна глотать джобу следующего. */
    public function uniqueId(): string
    {
        return $this->threadId.':'.($this->messageId ?? 'all').($this->documentsOnly ? ':docs' : '');
    }

    public function handle(PinThread $pin, AttachmentImporter $importer, Publisher $publish): void
    {
        $thread = Thread::find($this->threadId);
        [$model, $vehicle, $offer, $car] = self::target($thread);
        // У выданной без продажи, чей месяц выдачи закрыт и оплачен (`LettersPurge::due`), файлы из писем уже не хранятся
        // (`PurgeLetters`): письмо их не приносит. До того — как у стоящей: акты нужны для сверки счёта и акта за месяц.
        if (! $model || ($vehicle && ! $offer && LettersPurge::due($vehicle))) {
            // Ход встал при постановке — снять: иначе `AutoScan::finished`, дочитка и `AutoOffer` ждали бы его час.
            $model && Progress::done($model, $this->task());

            return;
        }
        // Черновик у поставщика (partner.xcar.ru): файлы письма сами не ложатся у него на глазах — их принесёт `Partner\Handover`,
        // когда он отдаст цену.
        if (! $vehicle && $offer?->heldByPartner()) {
            // Ход задачи встал при постановке (`announce`) — снять, иначе «Прикрепляем файлы» висит в CRM навсегда.
            Progress::done($model, $this->task());

            return;
        }
        // Возврат документов из ящика (`park:restore-letter-docs`): только документы — фото выданной не нужны, а диск их не
        // выдержит (10 ГБ). Закрепить из ящика и положить в бумаги ТС.
        if ($this->documentsOnly) {
            $attachments = $importer->attachmentsOf(null, $thread->id);
            $docs = collect(app(AttachmentClassifier::class)->classify($attachments)['documents']);
            $pin->only($docs->pluck('id')->all());
            $added = $importer->importDocuments($model, $importer->attachmentsOf(null, $thread->id), 'papers');
            Log::info('Документы выданной из ящика', ['thread' => $thread->id, 'vehicle' => $vehicle?->id, 'documents' => $added]);
            Progress::done($model, $this->task());

            return;
        }
        $task = $this->task();
        // Сколько всего — из прошлого шага, пока свой счёт не начался: заглушки в ряду фото не мигают.
        $report = function (string $stage, ?int $i = null, ?int $n = null) use ($model, $task, $offer) {
            Progress::step($model, $task, $stage, $i, $n);
            // Черновик из письма — строка списка видит ход фото («Забираем фото, 3 из 23»).
            $offer && AutoScan::photoArrived($offer);
        };
        try {
            $report('Забираем файлы из ящика');
            $pin($thread);
            $report('Читаем письмо');
            $attachments = $importer->attachmentsOf($this->messageId, $this->messageId ? null : $thread->id);
            $hidden = $offer ? Hidden::fromLetter($offer) : [];
            // Кадр приёма на парковке — по правилу ТС (виден, пока продажа не на витрине), кадр поставщика — как у предложения.
            $park = $offer && $vehicle ? Hidden::fromLetter($vehicle) : [];
            $properties = $vehicle ? function (Attachment $a) use ($hidden, $park) {
                $stage = self::stageOf($a);

                return $stage + ($stage['stage'] === PhotoStage::Vendor->value ? $hidden : $park);
            } : $hidden;
            $added = $importer->import($model, $attachments, 'photos', 'papers', $properties, $report);
            if ($offer) {
                $cloud = self::cloud($thread, $offer, $importer, $hidden, $report, $this->job?->uuid());
                $added = ['photos' => $added['photos'] + $cloud['photos'], 'documents' => $added['documents'] + $cloud['documents']];
            }
        } finally {
            Progress::done($model, $task);
            if ($offer) {
                // Черновик завела почта — файлы всех веток доехали, теперь документы читаются сами (`AutoScan`).
                AutoScan::filesArrived($offer);
            }
            // Любая машина: письма с документами привязали — прочитать их (`ReadCarDocs`, 07.11.2026).
            $model?->car_id && ReadCarDocs::dispatch((int) $model->car_id);
        }
        // Фото ТС доехали все (задача не упала) — вендор «Сразу в продажу» отправляет её в продажу, если документы прочитаны.
        if ($vehicle && ! $offer) {
            app(AutoSale::class)($vehicle);
        }
        if ($offer) {
            OfferStateChanged::dispatch($offer->fresh());
        }
        if ($car) {
            $publish->refresh(Topics::PARK, ["/cars/{$car->id}"]);
        }
        if ($added['photos'] || $added['documents']) {
            $what = 'Из письма: '.implode(', ', array_filter([$added['photos'] ? "фото: {$added['photos']}" : null, $added['documents'] ? "документов: {$added['documents']}" : null]));
            $offer && $publish->toast(Topics::STAFF, $what, "/offers/{$offer->number}", 'photo');
            $car && $publish->toast(Topics::PARK, $what, "/cars/{$car->id}", 'photo');
        }
    }

    /**
     * «Фото и документы по ссылке» (12.10.2026, Инсайт: облако Nextcloud в письме вместо вложений) — ссылки на облако из
     * писем вендора в ветке (и пересылок сотрудника — `isFromVendor`, 19.10.2026: Андрей переслал Инсайт со своего mail.ru)
     * скачиваются тем же `CloudShare`, что ответы по сделке, и кладутся к предложению: кадры в фото,
     * остальное в документы. Каждая ссылка — один раз на предложение; не скачалась — запись в «Истории», без повтора.
     *
     * @return array{photos: int, documents: int}
     */
    private static function cloud(Thread $thread, Offer $offer, AttachmentImporter $importer, array $photos, callable $report, ?string $owner = null): array
    {
        $added = ['photos' => 0, 'documents' => 0];
        $links = $thread->messages()->get()->filter(fn ($m) => $m->isFromVendor())
            ->flatMap(fn ($m) => CloudShare::links($m->ownText()."\n".$m->replyText(marks: true)))->unique('token');
        foreach ($links as $link) {
            // «Уже брали» — после попытки, а не до (26.11.2026): задачу убили посреди скачивания (выкладка) — повтор берёт ссылку
            // снова; с меткой до скачивания она не скачалась бы никогда. Задача у ветки одна (`ShouldBeUniqueUntilProcessing`).
            $key = 'cloud-import:'.$offer->id.':'.$link['token'];
            // Пока одна задача качает — другая (другое письмо той же ветки) ссылку не берёт: замок на время скачивания. Хозяин
            // замка — сама задача (`uuid` не меняется при повторе): убитую выкладкой и возвращённую замок свой не держит.
            $lock = Cache::lock($key.':run', 1500, $owner);
            if (Cache::has($key) || ! $lock->get()) {
                continue;
            }
            if (Cache::has($key)) {
                $lock->release();

                continue;
            }
            $path = sys_get_temp_dir().'/cloud-'.Str::uuid();
            try {
                $report('Забираем файлы по ссылке из письма');
                $name = app(CloudShare::class)->download($link, $path);
                $got = ArchivePhotoExtractor::isArchiveName($name)
                    ? $importer->importArchive($offer, $path, 'photos', 'papers', $report, [], 'mail', $photos)
                    : ['documents' => (int) $importer->importDocument($offer, 'papers', $name, (string) file_get_contents($path), 'mail'), 'photos' => 0];
                $added = ['photos' => $added['photos'] + ($got['photos'] ?? 0), 'documents' => $added['documents'] + ($got['documents'] ?? 0)];
                $offer->log(OfferEventType::Note, null, ['text' => 'Файлы по ссылке из письма: '.($got === null ? 'архив не открылся' : 'фото '.$got['photos'].', документов '.$got['documents'])]);
            } catch (Throwable $e) {
                Log::warning('Облако из письма не скачалось', ['offer' => $offer->id, 'url' => $link['url'], 'error' => $e->getMessage()]);
                $offer->log(OfferEventType::Note, null, ['text' => 'Файлы по ссылке из письма не скачались: '.$e->getMessage()]);
            } finally {
                @unlink($path);
            }
            Cache::put($key, 1, now()->addDays(60));
            $lock->release();
        }

        return $added;
    }

    /**
     * Чей кадр: письмо страховой — «от страховой», наше — «при приёме», а наш отчёт о выдаче — «при выдаче».
     * `source` отличает приехавшее из письма от снятого в приложении: при выдаче первое стирается, второе остаётся.
     */
    private static function stageOf(Attachment $attachment): array
    {
        $message = $attachment->message;
        $stage = match (true) {
            ! $message?->isOurs() => PhotoStage::Vendor,
            $message->intent === Intent::Released->value => PhotoStage::Release,
            default => PhotoStage::Intake,
        };

        return ['stage' => $stage->value, 'source' => 'mail'];
    }

    /** Что ещё прикрепляется к машине — письма или архив: `{stage, i, n}` или null, если ничего (`Cars\Progress`). */
    public static function progressOf(Offer|Vehicle $model): ?array
    {
        return Progress::of($model, Progress::MAIL, Progress::ARCHIVE);
    }

    /** Заглушек «прикрепляется» в ряду фото: сколько кадров осталось, не больше восьми — остальное скажет строка хода. */
    public static function pending(Offer|Vehicle $model): int
    {
        $p = self::progressOf($model);

        return ($p['n'] ?? null) ? max(0, min(8, $p['n'] - $p['i'])) : 0;
    }

    /**
     * Куда ветка кладёт файлы: машина одна (`Cars\Car`), файлы — её. Ветка ящика парковки — через ТС, со стадией кадра и
     * меткой парковки; ветка предложения — через предложение. Ветка с ТС и чужим предложением — через предложение.
     *
     * @return array{0: Offer|Vehicle|null, 1: ?Vehicle, 2: ?Offer, 3: ?Vehicle}
     */
    public static function target(?Thread $thread): array
    {
        $vehicle = $thread?->vehicle;
        $offer = $thread?->offer ?? $vehicle?->offer;
        if ($vehicle && $thread->offer_id && $thread->offer_id !== $vehicle->offer?->id) {
            $vehicle = null;
        }
        $model = $vehicle ?? $offer;

        return [$model, $vehicle, $offer, $vehicle ?? $offer?->parkVehicle];
    }

    /**
     * Ветку привязали (`LinkThread`): документы, что уже лежат у нас, — сразу, в этом же запросе, человек открывает
     * редактор с ними. Фото (знак, обрезка, сжатие — ~1,5 с на кадр) — задачей своего работника `queue-files`, а пока
     * она идёт, ряд фото показывает заглушки и строку хода (`progressOf`).
     */
    public static function attachNow(Thread $thread): void
    {
        [$model] = self::target($thread->fresh());
        if (! $model) {
            return;
        }
        $importer = app(AttachmentImporter::class);
        $attachments = $importer->attachmentsOf(null, $thread->id);
        try {
            $importer->importDocuments($model, $attachments, 'papers');
        } catch (Throwable $e) {
            Log::warning('Документы письма не прикрепились сразу', ['thread' => $thread->id, 'error' => $e->getMessage()]);
        }
        self::dispatch($thread->id, null, $importer->photosToCome($attachments) ?: null);
    }
}
