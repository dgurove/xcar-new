<?php

namespace App\Media;

use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Удалить документ машины (01.12.2026, просьба из CRM, логистики и парковки: «удаление — только у тех, что не из писем: из писем
 * они всё равно подгрузятся снова»). Одна дверь: документ из письма (`source` `mail`, `Mail\Extraction\AttachmentImporter`) не
 * удаляется — в меню вместо «Удалить» строка «Из письма не удаляется» (`x-ui.paper-delete`), сервер отвечает 403.
 */
final class PaperDelete
{
    public const FROM_MAIL = 'Из письма не удаляется';

    public static function fromMail(Media $media): bool
    {
        return $media->getCustomProperty('source') === 'mail';
    }

    /** Почему документ не удалить; можно — null. */
    public static function refusal(Media $media): ?string
    {
        return $media->collection_name === 'papers' && self::fromMail($media) ? self::FROM_MAIL : null;
    }
}
