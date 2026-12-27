<?php

namespace App\Billing\Jobs;

use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\Requisites\Banks;
use App\Billing\Requisites\CardText;
use App\Billing\Requisites\Checksum;
use App\Billing\Requisites\Egrul;
use App\Http\Cabinet\PassportScanController;
use App\Mail\Extraction\DocumentText;
use App\Mail\Parts;
use App\Mail\Scan\Paper;
use App\Media\Actions\RotatePhoto;
use App\Media\Thumb;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\DealContract;
use App\Users\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Прочитать карточку организации (30.11.2026, владелец: «распознание как у паспорта, надёжно»): все файлы `card` контрагента
 * вместе (карточка бывает на двух фото) — текст слоем PDF и Word или OCR (`DocumentText`, `.doc` — через LibreOffice), разбор
 * `CardText` (числа по ключу), сверка с ЕГРЮЛ по ИНН (`Egrul`: название, ОГРН, КПП, руководитель) и справочником БИК ЦБ (`Banks`:
 * банк, корр. счёт). Итог — в свойствах каждого файла (`read`, `fields`, `checked` — сошёлся ключ или реестр, `differs` — что
 * в документе не так, как в реестре) и в данных контрагента (`Party::fillFromCard`). Шторку заполняет опрос `/parties/{id}/card/live`.
 */
final class ReadCard implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 2;

    public function __construct(public int $partyId)
    {
        $this->onConnection('database-scan')->onQueue('scan');
    }

    public function handle(): void
    {
        $party = Party::find($this->partyId);
        $files = $party?->getMedia('card') ?? collect();
        if ($files->isEmpty()) {
            return;
        }
        $texts = self::texts($files, $this->timeout - 60);
        self::store($files, $texts, self::parsed($texts));
        self::apply($party->fresh());
    }

    /**
     * Одна карточка в самом запросе (`StorePartyCard::readNow`): реестр уже спросили по введённому ИНН, `$seconds` — предел на чтение.
     * false — в карточке другой ИНН, а введённого в ней нет вовсе (ИНН банка из его строки — не чужая карточка).
     */
    public static function now(Party $party, Media $media, int $seconds): bool
    {
        $files = collect([$media]);
        $texts = self::texts($files, $seconds);
        $read = self::parsed($texts, registry: false);
        $inn = $read['fields']['inn'] ?? null;
        if ($inn && $inn !== $party->inn) {
            if (! str_contains((string) preg_replace('/\D+/', '', implode('', array_filter($texts))), (string) $party->inn)) {
                return false;
            }
            $read['fields'] = ['inn' => $party->inn] + $read['fields'];
            $read['checked'] = array_values(array_diff($read['checked'], ['inn']));
        }
        self::store($files, $texts, $read);
        $party->fillFromCard(only: $media->refresh());

        return true;
    }

    /** Текст каждого файла: старый Word — через LibreOffice, остальное — слоем или OCR. @return array<int, ?string> */
    private static function texts(Collection $files, int $seconds): array
    {
        $end = microtime(true) + $seconds;
        $texts = [];
        $word = $files->filter(fn (Media $m) => preg_match('/\.(doc|rtf|odt)$/i', $m->file_name));
        foreach ($word as $m) {
            $texts[$m->id] = self::office($m, (int) max(1, min(60, $end - microtime(true))));
        }
        DocumentText::read(Paper::wrap($files->reject(fn (Media $m) => array_key_exists($m->id, $texts))), function (Paper $file, ?string $text, ?int $turn = null) use (&$texts) {
            $texts[$file->media->id] = $text;
            $text && $turn && ! $file->media->getCustomProperty('turned') && self::upright($file->media, $turn, $text);
        }, (int) max(1, $end - microtime(true)));

        return $texts;
    }

    /** @param  array<int, ?string>  $texts */
    private static function parsed(array $texts, bool $registry = true): array
    {
        $all = trim(implode("\n", array_filter($texts)));

        return $all === '' ? ['fields' => [], 'checked' => [], 'differs' => []] : self::verify(CardText::parse($all), $registry);
    }

    /** Прочитанное — в свойства каждого файла. */
    private static function store(Collection $files, array $texts, array $result): void
    {
        foreach ($files as $m) {
            $m->refresh()->setCustomProperty('read', blank($texts[$m->id] ?? null) ? 'failed' : 'done')
                ->setCustomProperty('fields', $result['fields'])->setCustomProperty('checked', $result['checked'])
                ->setCustomProperty('differs', $result['differs'])->forgetCustomProperty('read_tries')->save();
        }
    }

    /**
     * Сверка с реестрами: ЕГРЮЛ по ИНН — название, ОГРН, КПП, руководитель (реестр главнее, расхождение — в `differs`), справочник
     * БИК — банк и корр. счёт. Проверенное — в `checked`: ему можно писать поверх вписанного.
     *
     * @param  array{fields: array<string, string>, checked: list<string>}  $read
     * @return array{fields: array<string, string>, checked: list<string>, differs: array<string, string>, ip?: bool}
     */
    public static function verify(array $read, bool $registry = true): array
    {
        $fields = $read['fields'];
        $checked = array_flip($read['checked']);
        $differs = [];
        $take = function (string $key, ?string $value) use (&$fields, &$checked, &$differs) {
            if (blank($value)) {
                return;
            }
            $mine = $fields[$key] ?? null;
            if (filled($mine) && ! self::same($mine, $value)) {
                $differs[$key] = $mine;
            }
            $fields[$key] = $value;
            $checked[$key] = true;
        };
        $bank = isset($fields['bik']) ? Banks::find($fields['bik']) : null;
        $reg = $registry && isset($fields['inn']) ? Egrul::find($fields['inn']) : null;
        // ИНН банка из его строки — не покупателя (04.12.2026, ИП Мирзаев: ЕГРЮЛ по ИНН ТБанка вписал «АО «ТБАНК»» и его директора).
        if ($reg && $bank && self::isBank($reg['name'], $bank['name'])) {
            unset($fields['inn'], $checked['inn']);
            $reg = null;
        }
        $ip = isset($fields['inn']) && strlen($fields['inn']) === 12;
        if ($reg) {
            $ip = $reg['ip'];
            $take('name', $reg['name']);
            $take('ogrn', $reg['ogrn']);
            $ip || $take('kpp', $reg['kpp']);
            $ip || $take('director', $reg['director']);
        }
        if ($ip) {
            // У ИП в поле — ФИО, без «ИП»; КПП и руководителя нет.
            isset($fields['name']) && $fields['name'] = trim(preg_replace('/^(ИП|индивидуальный\s+предприниматель)\s+/ui', '', $fields['name']));
            unset($fields['kpp'], $fields['director'], $differs['kpp'], $differs['director'], $checked['kpp'], $checked['director']);
        }
        if ($bank) {
            $checked['bik'] = true;
            $take('bank_name', $bank['name']);
            unset($differs['bank_name']);
            if ($bank['corr_account']) {
                $take('corr_account', $bank['corr_account']);
            }
            if (isset($fields['account']) && ! Checksum::account($fields['account'], $fields['bik'])) {
                unset($fields['account'], $checked['account']);
            }
        }

        return ['fields' => $fields, 'checked' => array_keys($checked), 'differs' => $differs, 'ip' => $ip];
    }

    /**
     * Реестр по ИНН нашёл банк из справочника БИК: «АО «ТБАНК»» в «АО «ТБанк»», «АО «АЛЬФА-БАНК»» в «ФИЛИАЛ «…» АО «АЛЬФА-БАНК»».
     * Только когда в названии реестра есть «банк» — организацию, чьё имя похоже на банк («Точка»), не трогаем.
     */
    private static function isBank(string $registry, string $bank): bool
    {
        $n = fn (string $s) => preg_replace('/[^\p{L}\p{N}]+/u', '', str_replace(['ё', 'банка'], ['е', 'банк'], mb_strtolower(preg_replace('/\b(ПАО|НАО|АО|ООО|ЗАО|ОАО)\b/u', '', $s))));
        $reg = $n($registry);

        return str_contains($reg, 'банк') && mb_strlen($reg) >= 4 && str_contains($n($bank), $reg);
    }

    /** Одно и то же значение разным видом (кавычки, регистр, пробелы, «ё»). */
    private static function same(string $a, string $b): bool
    {
        // «ИП Фамилия Имя Отчество» из карточки и «Фамилия Имя Отчество» реестра — одно (01.12.2026, ИП Рогозинников).
        $n = fn (string $s) => preg_replace('/[^\p{L}\p{N}]+/u', '', str_replace('ё', 'е', mb_strtolower(preg_replace('/^(ИП|индивидуальный\s+предприниматель)\s+/ui', '', trim($s)))));

        return $n($a) === $n($b);
    }

    /** Прочитанное — в данные контрагента и пересчёт его сделок (как у паспорта, `ReadPassport::apply`). */
    public static function apply(Party $party): void
    {
        $files = $party->getMedia('card');
        if ($files->isEmpty() || $files->contains(fn (Media $m) => $m->getCustomProperty('read') === 'reading')) {
            return;
        }
        $over = $files->contains(fn (Media $m) => (bool) $m->getCustomProperty('over'));
        foreach ($files->filter(fn (Media $m) => $m->getCustomProperty('over')) as $m) {
            $m->forgetCustomProperty('over')->save();
        }
        self::kindByInn($party);
        $party->fillFromCard($over);
        $user = User::where('party_id', $party->id)->first();
        $by = User::find($files->first()->getCustomProperty('by')) ?? \App\Billing\Robot::user();
        if ($user && $by) {
            PassportScanController::resyncFor($user, $by, app(SyncDealInvoices::class));
        }
    }

    /**
     * Черновик покупателя без названия (реквизиты из чата сделки, `Chats\Actions\FileToDeal`, 10.12.2026: по фото не знаем, ИП это
     * или организация, черновик заводится организацией): вид — по ИНН карточки, 12 цифр — ИП, 10 — организация. Заведённого
     * покупателя и вписанное название не трогаем.
     */
    private static function kindByInn(Party $party): void
    {
        if (filled($party->name) || ! in_array($party->kind, [PartyKind::Company, PartyKind::Entrepreneur], true)
            || User::where('party_id', $party->id)->exists() || ! DealContract::where('draft_party_id', $party->id)->exists()) {
            return;
        }
        $file = $party->getMedia('card')->first(fn (Media $m) => $m->getCustomProperty('read') === 'done');
        $inn = preg_replace('/\D+/', '', (string) ($file?->getCustomProperty('fields', [])['inn'] ?? ''));
        $kind = match (strlen($inn)) {
            12 => PartyKind::Entrepreneur, 10 => PartyKind::Company, default => null
        };
        $kind && $kind !== $party->kind && $party->update(['kind' => $kind]);
    }

    /** Сторож: файл в `reading` дольше 10 минут — карточку читаем снова, после двух попыток — `failed`. Зовёт `offers:tick`. */
    public static function retryStuck(): int
    {
        $stuck = Media::where('collection_name', 'card')->where('custom_properties->read', 'reading')->where('updated_at', '<', now()->subMinutes(10))
            ->orderBy('id')->limit(20)->get()->groupBy('model_id');
        foreach ($stuck as $partyId => $files) {
            $tries = (int) $files->first()->getCustomProperty('read_tries', 0);
            foreach ($files as $m) {
                $tries >= 2 ? $m->setCustomProperty('read', 'failed')->save() : $m->setCustomProperty('read_tries', $tries + 1)->save();
            }
            $tries >= 2 ? (($p = Party::find($partyId)) && self::apply($p)) : self::dispatch((int) $partyId);
        }

        return $stuck->count();
    }

    /** Старый Word, RTF, ODT — текстом через LibreOffice (он в образе для просмотра Word); кэш по отпечатку, как у `DocumentText`. */
    private static function office(Media $m, int $seconds = 60): ?string
    {
        $path = $m->getPath();
        if (! is_file($path)) {
            return null;
        }
        $key = 'scantext/'.($m->getCustomProperty('sha') ?: hash_file('sha256', $path)).'.txt';
        $disk = Storage::disk(Parts::CACHE_DISK);
        if ($disk->exists($key)) {
            return (string) $disk->get($key);
        }
        $dir = sys_get_temp_dir().'/xcar-card-'.bin2hex(random_bytes(5));
        @mkdir($dir, 0700, true);
        try {
            Process::timeout($seconds)->env(['HOME' => $dir])->run(['soffice', '--headless', '--convert-to', 'txt:Text (encoded):UTF8', '--outdir', $dir, $path]);
            $out = glob($dir.'/*.txt')[0] ?? null;
            $text = $out ? (string) file_get_contents($out) : null;
        } catch (ProcessTimedOutException) {
            $text = null;
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            @rmdir($dir);
        }
        $text !== null && $disk->put($key, $text);

        return $text;
    }

    /** Фото боком — повернуть сам файл: просмотр и миниатюра прямо (как у паспорта, `ReadPassport::upright`). */
    private static function upright(Media $media, int $turn, string $text): void
    {
        app(RotatePhoto::class)($media, (4 - $turn % 4) % 4);
        $path = $media->getPath();
        if (! is_file($path)) {
            return;
        }
        $sha = hash_file('sha256', $path);
        $media->setCustomProperty('sha', $sha)->save();
        Storage::disk(Parts::CACHE_DISK)->put('scantext/'.$sha.'.txt', $text);
        Thumb::forget("thumb-m{$media->id}");
    }

    public function failed(): void
    {
        Party::find($this->partyId)?->getMedia('card')->each(fn (Media $m) => $m->getCustomProperty('read') === 'reading' && $m->setCustomProperty('read', 'failed')->save());
    }
}
