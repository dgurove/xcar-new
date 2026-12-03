<?php

namespace App\Chats;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Файлы вложением в сообщение чата из документов сделки (`PlatformMessage` — счёт страховой, `ManagerSays` — подписанный договор,
 * документ об оплате): копия на закрытом диске под именем, каким его видит человек.
 */
final class ChatFiles
{
    /** @param  iterable<Media|array{name: string, body: string, mime?: string}>  $media */
    public static function copy(Message $message, iterable $media): void
    {
        $chatId = $message->chat_id;
        foreach ($media as $m) {
            // Файл, собранный на лету (PDF нашего счёта, 25.11.2026): `['name' => …, 'body' => …]`.
            if (is_array($m)) {
                $path = 'chats/'.$chatId.'/'.Str::uuid().'.'.(pathinfo($m['name'], PATHINFO_EXTENSION) ?: 'pdf');
                Storage::disk('private')->put($path, $m['body']);
                $message->files()->create(['name' => mb_substr($m['name'], 0, 255), 'mime' => $m['mime'] ?? 'application/pdf', 'size' => strlen($m['body']), 'path' => $path]);

                continue;
            }
            if (! is_file($m->getPath())) {
                continue;
            }
            $path = 'chats/'.$chatId.'/'.Str::uuid().'.'.(pathinfo($m->file_name, PATHINFO_EXTENSION) ?: 'pdf');
            Storage::disk('private')->put($path, file_get_contents($m->getPath()));
            // Имя — как его видит менеджер («Счёт поставщика от 10.11.2026.pdf»), а не имя файла со сканера.
            $ext = pathinfo($m->file_name, PATHINFO_EXTENSION);
            $name = trim((string) $m->name) ?: $m->file_name;
            $name = $ext && ! str_ends_with(mb_strtolower($name), '.'.mb_strtolower($ext)) ? $name.'.'.$ext : $name;
            $message->files()->create(['name' => mb_substr($name, 0, 255), 'mime' => $m->mime_type ?: 'application/pdf', 'size' => $m->size, 'path' => $path]);
        }
    }
}
