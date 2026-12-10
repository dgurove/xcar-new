<?php

namespace App\Billing\Actions;

use App\Billing\Jobs\ReadCard;
use App\Billing\Party;
use App\Media\PhotoIngest;
use App\Users\User;
use Illuminate\Http\UploadedFile;

/**
 * Карточка организации файлами (`Http\Cabinet\PartyCardController`): фото — через `PhotoIngest`, PDF и Word — как есть, все в
 * коллекцию `card` контрагента; после — чтение всех файлов одной задачей (`ReadCard`). Одна дверь для шторки данных покупателя
 * и файла из чата сделки (`Chats\Actions\FileToDeal`, 10.12.2026).
 */
final class StorePartyCard
{
    public function __construct(private PhotoIngest $ingest) {}

    /** @param  iterable<UploadedFile>  $files */
    public function __invoke(Party $party, iterable $files, User $by): void
    {
        foreach ($files as $file) {
            str_starts_with((string) $file->getMimeType(), 'image/')
                ? $this->ingest->fromUpload($party, 'card', $file, ['by' => $by->id])
                : $party->addMedia($file)->usingFileName(self::safeName($file->getClientOriginalName()))
                    ->withCustomProperties(['by' => $by->id, 'sha' => hash_file('sha256', $file->getRealPath())])->toMediaCollection('card');
        }
        self::read($party->fresh());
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
