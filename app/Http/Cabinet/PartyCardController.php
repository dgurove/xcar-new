<?php

namespace App\Http\Cabinet;

use App\Billing\Jobs\ReadCard;
use App\Billing\Party;
use App\Media\Actions\RotatePhoto;
use App\Media\PhotoIngest;
use App\Media\Thumb;
use App\Offers\Actions\SyncDealInvoices;
use Illuminate\Http\Request;

/**
 * Карточка организации файлами (27.11.2026, менеджеры xcar и сотрудники CRM: «как с паспортом — просто приложить файлы с карточкой
 * организации с реквизитами, хоть pdf, хоть docx, хоть фотки, несколько»): у покупателя-ИП и организации — коллекция `card`
 * контрагента. Приложили — поля реквизитов не обязательны (`PartyRules::passport(files:)`), вносим мы во вкладке «Проверить
 * реквизиты» подгруппой «Заполнить из файлов» (`Party::cardOnly`, `DealTabs`). Доступ — как у скана паспорта.
 * Ответ — заново нарисованный блок файлов (`x-billing.card-files`), его ставит `card_files_controller`.
 * Распознавание (30.11.2026, владелец: «как у паспорта»): любая загрузка и удаление ставят `ReadCard` (все файлы вместе), шторка
 * опрашивает `live` и заполняет поля; «Распознать заново» и поворот фото — прочитанное поверх вписанного (`over`).
 */
class PartyCardController
{
    /** Фото (и HEIC с айфона), PDF и Word — до 30 МБ каждый. */
    public const FILE = ['file', 'max:30720', 'mimetypes:image/jpeg,image/png,image/webp,image/heic,image/heif,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/zip,application/octet-stream'];

    public function store(Request $request, Party $party, PhotoIngest $ingest, PassportScanController $scan, SyncDealInvoices $invoices)
    {
        $me = $request->user();
        abort_unless(PassportScanController::staff($me, $party) || $party->managedBy($me), 404);
        $request->validate(['files' => ['required', 'array', 'max:20'], 'files.*' => self::FILE],
            ['files.required' => 'Выберите файлы', 'files.*.max' => 'Файл больше 30 МБ', 'files.*.mimetypes' => 'Нужен PDF, Word или фото']);
        foreach ($request->file('files') as $file) {
            str_starts_with((string) $file->getMimeType(), 'image/')
                ? $ingest->fromUpload($party, 'card', $file, ['by' => $me->id])
                : $party->addMedia($file)->usingFileName(self::safeName($file->getClientOriginalName()))
                    ->withCustomProperties(['by' => $me->id, 'sha' => hash_file('sha256', $file->getRealPath())])->toMediaCollection('card');
        }
        $scan->resync($party->fresh(), $me, $invoices);
        self::read($party->fresh());

        return $this->block($request, $party->fresh());
    }

    public function destroy(Request $request, Party $party, int $media, PassportScanController $scan, SyncDealInvoices $invoices)
    {
        $me = $request->user();
        abort_unless(PassportScanController::staff($me, $party) || $party->managedBy($me), 404);
        $party->getMedia('card')->firstWhere('id', $media)?->delete() ?? abort(404);
        $scan->resync($party->fresh(), $me, $invoices);
        self::read($party->fresh());

        return $this->block($request, $party->fresh());
    }

    /** «Распознать заново»: все файлы снова, прочитанное — поверх вписанного. */
    public function reread(Request $request, Party $party)
    {
        $me = $request->user();
        abort_unless(PassportScanController::staff($me, $party) || $party->managedBy($me), 404);
        abort_if($party->getMedia('card')->isEmpty(), 404);
        self::read($party, over: true);

        return response()->json(self::state($party->fresh()));
    }

    /** Повернуть фото карточки (нажатия подряд — одним запросом, `turns` по часовой) и прочитать заново поверх вписанного. */
    public function rotate(Request $request, Party $party, int $media, RotatePhoto $rotate)
    {
        $me = $request->user();
        abort_unless(PassportScanController::staff($me, $party) || $party->managedBy($me), 404);
        $file = $party->getMedia('card')->firstWhere('id', $media);
        abort_unless($file && str_starts_with((string) $file->mime_type, 'image/'), 404);
        $rotate($file, RotatePhoto::turns($request));
        Thumb::forget("thumb-m{$file->id}");
        $path = $file->refresh()->getPath();
        is_file($path) && $file->setCustomProperty('sha', hash_file('sha256', $path));
        $file->setCustomProperty('turned', true)->save();
        self::read($party->fresh(), over: true);

        return response()->json(self::state($party->fresh()));
    }

    /** Что прочитано: состояние файлов и поля. */
    public function live(Request $request, Party $party)
    {
        $me = $request->user();
        abort_unless(PassportScanController::staff($me, $party) || $party->managedBy($me), 404);

        return response()->json(self::state($party));
    }

    /**
     * Реквизиты текстом (30.11.2026, владелец: реквизиты ООО прислали сообщением в WhatsApp, «какой паспорт, это юрлицо»): тот же разбор,
     * что у файлов карточки (`CardText`, ЕГРЮЛ по ИНН, справочник БИК — `ReadCard::verify`), ответ — как у `live`; в поля ставит
     * `card_files_controller#paste`, сохраняет форма. Ничего не пишет.
     */
    public function text(Request $request, Party $party)
    {
        $me = $request->user();
        abort_unless(PassportScanController::staff($me, $party) || $party->managedBy($me), 404);
        $text = (string) $request->validate(['text' => ['required', 'string', 'max:20000']])['text'];
        $read = ReadCard::verify(\App\Billing\Requisites\CardText::parse($text));

        return response()->json(['files' => [], 'reading' => false] + $read);
    }

    /** Поставить чтение карточки: файлы — «читаем», одна задача на все. */
    private static function read(Party $party, bool $over = false): void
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

    /** @return array{files: array<int, array{state: string, v: ?int}>, reading: bool, fields: array, checked: array, differs: array, ip: bool} */
    public static function state(Party $party): array
    {
        $files = $party->load('media')->getMedia('card');
        $done = $files->first(fn ($m) => $m->getCustomProperty('read') === 'done');
        $fields = (array) ($done?->getCustomProperty('fields') ?? []);

        return [
            'files' => $files->mapWithKeys(fn ($m) => [$m->id => ['state' => (string) $m->getCustomProperty('read', 'none'), 'v' => $m->updated_at?->timestamp]])->all(),
            'reading' => $files->contains(fn ($m) => $m->getCustomProperty('read') === 'reading'),
            'fields' => $fields,
            'checked' => (array) ($done?->getCustomProperty('checked') ?? []),
            'differs' => (array) ($done?->getCustomProperty('differs') ?? []),
            'ip' => strlen((string) ($fields['inn'] ?? '')) === 12,
        ];
    }

    private function block(Request $request, Party $party)
    {
        return response(view('components.billing.card-files', ['party' => $party, 'key' => (string) $request->input('key', 'card')])->render());
    }

    private static function safeName(string $name): string
    {
        $name = preg_replace('/[^\pL\pN._ -]+/u', '', $name) ?: 'file';

        return mb_substr($name, -120);
    }
}
