<?php

use App\Mail\Receiver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Логотипы подписи из пересланных писем (картинка с Content-ID без ссылки из тела, меньше `Receiver::SIGNATURE_BYTES`) —
 * встроенными, как у новых писем: их больше нет среди файлов письма, в «Показать менеджеру» и в Telegram. Такие же картинки,
 * что разбор письма уже положил в документы машины (`source: mail`, менеджеру не показаны), — прочь.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('mail_attachments')->where('is_inline', false)->whereNotNull('content_id')
            ->where('mime', 'like', 'image/%')->where('size', '<', Receiver::SIGNATURE_BYTES)->pluck('message_id', 'id');
        DB::table('mail_attachments')->whereIn('id', $ids->keys())->update(['is_inline' => true]);
        foreach ($ids->unique() as $message) {
            $files = DB::table('mail_attachments')->where('message_id', $message)->where('is_inline', false)->count();
            DB::table('mail_messages')->where('id', $message)->update(['has_attachments' => $files > 0, 'attachments_count' => $files]);
        }
        Media::query()->where('collection_name', 'papers')->where('size', '<', Receiver::SIGNATURE_BYTES)
            ->where('mime_type', 'like', 'image/%')->where('file_name', '~*', '^image[0-9]+\\.(png|jpe?g|gif)$')
            ->where('custom_properties->source', 'mail')->whereNull('custom_properties->managers')
            ->get()->each->delete();
    }

    public function down(): void {}
};
