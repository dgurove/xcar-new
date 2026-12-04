<?php

namespace App\Mail\Actions;

use App\Mail\Parts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Файл к будущему письму: лежит в outbox на диске cache до отправки, имя получателю — исходное. */
final class StoreOutboxFile
{
    public function __invoke(UploadedFile $file): string
    {
        return $this->put($file->getClientOriginalName(), $file->getContent());
    }

    /** То же для файла, который сделали сами (акт, фото с диска). */
    public function put(string $name, string $contents): string
    {
        // Скобки и «№» остаются (04.12.2026): «УПД (статус 1) № 20260511-01.pdf», «Счет 20261108-01 (ред 1).pdf» уходили
        // страховой как «УПД _статус 1_ _ 20260511-01.pdf».
        $name = mb_substr(trim(preg_replace('/[^\p{L}\p{N}.,_() №-]+/u', '_', $name) ?: 'file', '_ '), 0, 200) ?: 'file';
        $path = 'outbox/'.Str::uuid().'-'.$name;
        Storage::disk(Parts::CACHE_DISK)->put($path, $contents);

        return $path;
    }
}
