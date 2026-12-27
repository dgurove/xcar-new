<?php

namespace App\Billing\Actions;

use App\Billing\Jobs\ReadCard;
use App\Billing\Party;
use App\Media\PhotoIngest;
use App\Users\User;
use Illuminate\Http\UploadedFile;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Карточка организации файлами (`Http\Cabinet\PartyCardController`): фото — через `PhotoIngest`, PDF и Word — как есть, все в
 * коллекцию `card` контрагента; после — чтение всех файлов одной задачей (`ReadCard`). Одна дверь для шторки данных покупателя
 * и файла из чата сделки (`Chats\Actions\FileToDeal`, 10.12.2026).
 */
final class StorePartyCard
{
    /** Сколько ждём чтения в запросе (`readNow`): PDF и Word с текстом — доли секунды, фото и старый Word — дольше. */
    private const NOW_SECONDS = 12;

    public function __construct(private PhotoIngest $ingest) {}

    /** @param  iterable<UploadedFile>  $files */
    public function __invoke(Party $party, iterable $files, User $by): void
    {
        foreach ($files as $file) {
            $this->put($party, $file, $by);
        }
        self::read($party->fresh());
    }

    /**
     * Одна карточка, прочитанная в самом запросе: данные нужны тут же (заказчик счёта-договора, `IssueFeeContract`). Не прочлась —
     * файл остаётся, недостающее впишут. false — карточка чужая (другой ИНН): ни файла, ни данных из неё у контрагента нет.
     */
    public function readNow(Party $party, UploadedFile $file, User $by): bool
    {
        $media = $this->put($party, $file, $by);
        $mine = rescue(fn () => ReadCard::now($party, $media, self::NOW_SECONDS), true, true);
        $mine || $media->delete();

        return $mine;
    }

    private function put(Party $party, UploadedFile $file, User $by): Media
    {
        return str_starts_with((string) $file->getMimeType(), 'image/')
            ? $this->ingest->fromUpload($party, 'card', $file, ['by' => $by->id])
            : $party->addMedia($file)->usingFileName(self::safeName($file->getClientOriginalName()))
                ->withCustomProperties(['by' => $by->id, 'sha' => hash_file('sha256', $file->getRealPath())])->toMediaCollection('card');
    }

    /** Поставить чтение карточки: файлы — «читаем», одна задача на все. */
    public static function read(Party $party, bool $over = false): void
    {
        $files = $party->getMedia('card');
        if ($files->isEmpty()) {
            return;
        }
        foreach ($files as $m) {
            $m->setCustomProperty('read', 'reading');
            $over && $m->setCustomProperty('over', true);
            $m->save();
        }
        ReadCard::dispatch($party->id);
    }

    private static function safeName(string $name): string
    {
        $name = preg_replace('/[^\pL\pN._ -]+/u', '', $name) ?: 'file';

        return mb_substr($name, -120);
    }
}
