<?php

namespace App\Billing\Jobs;

use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\Passport\PassportScan;
use App\Billing\Passport\PassportText;
use App\Http\Cabinet\PassportScanController;
use App\Mail\Extraction\DocumentText;
use App\Mail\Parts;
use App\Media\Actions\RotatePhoto;
use App\Media\Thumb;
use App\Offers\Actions\SyncDealInvoices;
use App\Users\Role;
use App\Users\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Прочитать скан страницы паспорта и разобрать поля (11.10.2026): текст — `ocr` на нашем сервере (`DocumentText`, кэш по
 * отпечатку), поля — `PassportText`. Итог — в свойствах медиа: `read` (reading | done | failed), `fields`, `checked`
 * (сошлись контрольные цифры зоны). Страница боком — файл поворачивается (`upright`). Шторку паспорта заполняет опрос
 * `/parties/{party}/passport/live`.
 */
final class ReadPassport implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 2;

    public function __construct(public int $mediaId)
    {
        $this->onConnection('database-scan')->onQueue('scan');
    }

    public function handle(): void
    {
        $media = Media::find($this->mediaId);
        if (! $media) {
            return;
        }
        // ИП: скан только лежит (`Party::readsPassport`) — и у задания, поставленного до того, как вид сменили.
        if ($media->model instanceof Party && ! $media->model->readsPassport()) {
            $media->setCustomProperty('read', 'kept')->forgetCustomProperty('over')->save();

            return;
        }
        $read = false;
        DocumentText::read([new PassportScan($media)], function ($file, ?string $text, ?int $turn = null) use ($media, &$read) {
            $read = true;
            $page = $text === null ? $media->getCustomProperty('page') : self::placePage($media, (string) $text);
            $result = $page === 'reg' ? PassportText::registration((string) $text) : PassportText::main((string) $text);
            // Сначала поворот, потом «прочитано»: шторка по «done» берёт миниатюру уже прямой. Повёрнутую руками
            // (`turned`, кнопка у плитки) не крутим: человек видит страницу, модель ориентации на рукописи ошибается.
            $text !== null && $turn && ! $media->getCustomProperty('turned') && self::upright($media, $turn, $text);
            $media->setCustomProperty('read', $text === null ? 'failed' : 'done')
                ->setCustomProperty('fields', $result['fields'])
                ->setCustomProperty('checked', $result['checked'])
                ->save();
        }, $this->timeout - 60);
        if (! $read) {
            $media->setCustomProperty('read', 'failed')->save();
        }
        self::passportName($media);
        self::apply($media->fresh());
    }

    /**
     * Сторож (26.11.2026, паспорт Аракелян: страница с 23.11 «распознаётся» — задание перечитать потерялось при выкладке): страница
     * в `reading` дольше 10 минут читается заново, после двух таких попыток — `failed` («не распознано», поля руками, ход наш).
     * Зовёт `offers:tick`.
     */
    public static function retryStuck(): int
    {
        $n = 0;
        Media::where('collection_name', 'passport')->where('custom_properties->read', 'reading')->where('updated_at', '<', now()->subMinutes(10))
            ->orderBy('id')->limit(20)->get()->each(function (Media $m) use (&$n) {
                $n++;
                if ($m->model instanceof Party && ! $m->model->readsPassport()) {
                    $m->setCustomProperty('read', 'kept')->save();

                    return;
                }
                $tries = (int) $m->getCustomProperty('read_tries', 0);
                if ($tries >= 2) {
                    $m->setCustomProperty('read', 'failed')->save();
                    self::apply($m->fresh());

                    return;
                }
                $m->setCustomProperty('read_tries', $tries + 1)->save();
                self::dispatch($m->id);
            });

        return $n;
    }

    /**
     * Обе страницы дочитаны — прочитанное в данные контрагента (`Party::fillFromScan`, 13.11.2026): не зависит от того, открыта
     * ли форма. «Распознать заново» (`over` у страницы) — поверх вписанного. Данные стали полными — счёт и договор встают сами.
     */
    public static function apply(?Media $media): void
    {
        $party = $media?->model;
        if (! $party instanceof Party) {
            return;
        }
        $party->load('media');
        $pages = $party->getMedia('passport');
        if ($pages->contains(fn (Media $m) => $m->getCustomProperty('read') === 'reading')) {
            return;
        }
        self::settlePages($pages);
        $over = $pages->contains(fn (Media $m) => (bool) $m->getCustomProperty('over'));
        foreach ($pages->filter(fn (Media $m) => $m->getCustomProperty('over')) as $m) {
            $m->forgetCustomProperty('over')->save();
        }
        // Пересчёт — и когда скан ничего не дал (18.11.2026): «паспорт приложен, не распознано» — ход наш (`Deal::invoiceGap` `unread`),
        // и сделка должна встать к нам сразу, а не ждать менеджера.
        $party->fillFromScan($over);
        $user = User::where('party_id', $party->id)->first();
        $by = User::find($media->getCustomProperty('by')) ?? User::withRole(Role::Admin)->orderBy('id')->first();
        if ($user && $by) {
            PassportScanController::resyncFor($user, $by, app(SyncDealInvoices::class));
        }
        // Продавец ДКП собственника (скан из письма страховой, 25.11.2026): договор собирается заново — «данные продавца» уходят сами.
        foreach (\App\Offers\DealContract::with(['seller', 'buyer.party', 'deal.offer', 'deal.buyer'])->where('seller_party_id', $party->id)->get() as $contract) {
            $contract->deal?->isLive() && app(\App\Offers\Actions\SettleContract::class)($contract);
        }
    }

    /**
     * Обе страницы дочитаны — каждая на своей плитке по тексту (15.12.2026, GLC250 2610182329: разворот и прописку прислали разом в
     * чат, задания читали их одновременно, перестановки `placePage` столкнулись, и обе остались «Паспорт» — прописки нет). Прописка —
     * та, где штамп «Зарегистрирован», разворот — другая; не различить (штамп на обеих или ни на одной) — не трогаем. Переехавшая
     * страница перечитывается из кэша текста своим разбором.
     *
     * @param  \Illuminate\Support\Collection<int, Media>  $pages
     */
    private static function settlePages($pages): void
    {
        $read = $pages->filter(fn (Media $m) => $m->getCustomProperty('read') === 'done')->values();
        if ($read->count() !== 2) {
            return;
        }
        $texts = $read->map(fn (Media $m) => Storage::disk(Parts::CACHE_DISK)->get('scantext/'.$m->getCustomProperty('sha').'.txt'));
        if ($texts->contains(fn ($t) => ! is_string($t) || $t === '')) {
            return;
        }
        $stamped = $texts->map(fn (string $t) => (bool) (PassportText::registration($t)['stamped'] ?? false));
        if ($stamped->filter()->count() !== 1) {
            return;
        }
        foreach ($read as $i => $media) {
            $page = $stamped[$i] ? 'reg' : 'main';
            if ($media->getCustomProperty('page') === $page) {
                continue;
            }
            $result = $page === 'reg' ? PassportText::registration($texts[$i]) : PassportText::main($texts[$i]);
            $media->setCustomProperty('page', $page)->setCustomProperty('fields', $result['fields'])
                ->setCustomProperty('checked', $result['checked'])->save();
        }
    }

    /**
     * Какая это страница на самом деле (11.11.2026, владелец: «прикрепляют паспорт и прописку разом — путает порядок,
     * подставляет прописку в паспорт и наоборот, и ничего не распознаёт»): фото из галереи приходят в любом порядке, а плитка
     * бралась по порядку. Разворот узнаётся по зоне внизу (сошлись контрольные цифры) или ФИО, прописка — по штампу с
     * адресом. Лежит не на своей плитке — меняется местами с соседней (та перечитывается под своей: текст в кэше).
     * Обе страницы читаются разом, и обе могут поменять — итог тот же: каждая встаёт туда, что про неё прочитано.
     */
    private static function placePage(Media $media, string $text): string
    {
        $page = (string) $media->getCustomProperty('page');
        $main = PassportText::main($text);
        $isMain = $main['checked'] !== [] || isset($main['fields']['name']);
        // Штамп «Зарегистрирован» — прописка, даже если адрес рукописью не прочитался (адрес-мусор `PassportText` не отдаёт).
        $isReg = ! $isMain && (PassportText::registration($text)['stamped'] ?? false);
        $actual = match (true) {
            $page === 'reg' && $isMain => 'main',
            $page !== 'reg' && $isReg => 'reg',
            default => $page,
        };
        $party = $media->model;
        // Меняем местами один раз на пару (26.11.2026: два скриншота разворота из Word — каждая страница «разворот», они гоняли
        // друг друга, и вторая так и осталась «распознаётся»).
        if ($actual === $page || ! $party instanceof Party || $media->getCustomProperty('swapped')) {
            return $page;
        }
        $other = Media::where('model_type', $media->model_type)->where('model_id', $media->model_id)->where('collection_name', 'passport')
            ->whereKeyNot($media->id)->get()->first(fn (Media $m) => $m->getCustomProperty('page') === $actual);
        $media->setCustomProperty('page', $actual)->setCustomProperty('swapped', true)->save();
        if ($other) {
            $other->setCustomProperty('page', $page)->setCustomProperty('read', 'reading')->setCustomProperty('swapped', true)->save();
            self::dispatch($other->id);
        }

        return $actual;
    }

    /**
     * Страница боком — повернуть сам файл (07.11.2026, владелец: «распозналась как прописка — пусть и переворачивает»): плитка,
     * просмотр и PDF поставщику — прямо. `$turn` — четверти против часовой, на которые `ocr` повернул страницу для
     * лучшего текста. Прочитанное ложится в кэш под новым отпечатком — второй раз не читается.
     */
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

    /**
     * ФИО — со скана, поверх вписанного (07.11.2026, владелец: вписали «Гусейн Максутов», паспорт — «Максутов Гусейн
     * Максутович», осталось вписанное). Буква, в которой OCR ошибся, — по вписанному (`spelled`). У организации ФИО нет.
     * Покупатель, заведённый по одному скану («Новый покупатель»), получает имя аккаунта «Имя Фамилия» с паспорта.
     */
    public static function passportName(Media $media): void
    {
        $party = $media->model;
        $read = trim((string) ($media->getCustomProperty('fields')['name'] ?? ''));
        if (! $party instanceof Party || $party->kind === PartyKind::Company || count(preg_split('/\s+/u', $read)) < 2) {
            return;
        }
        $name = self::spelled($read, (string) $party->name);
        if ($name !== $party->name) {
            $party->update(['name' => $name]);
        }
        // Имя покупателя за ФИО — само сохранение контрагента (`Party::booted` → `SaveBuyerData::renameBuyer`).
    }

    /** Слово паспорта той же длины, что вписанное, и с одной другой буквой — вписанным написанием: «Фусейн» → «Гусейн». */
    public static function spelled(string $read, string $typed): string
    {
        $norm = fn (string $w) => mb_str_split(str_replace('ё', 'е', mb_strtolower($w)));
        $typedWords = array_values(array_filter(preg_split('/\s+/u', trim($typed)) ?: []));
        $out = [];
        $readWords = preg_split('/\s+/u', trim($read));
        foreach ($readWords as $i => $w) {
            $a = $norm($w);
            // Мусор OCR вместо слова («Ффф» вместо «Курочкин», 25.11.2026, паспорт из письма Т-Страхования) — вписанное слово на
            // том же месте, если ФИО той же длины: короче трёх букв или одна буква подряд — не фамилия.
            if (count($readWords) === count($typedWords) && (count($a) < 3 || count(array_unique($a)) === 1)) {
                $out[] = $typedWords[$i];

                continue;
            }
            foreach ($typedWords as $t) {
                $b = $norm($t);
                if (count($a) === count($b) && count(array_diff_assoc($a, $b)) === 1) {
                    $w = mb_convert_case(mb_strtolower($t), MB_CASE_TITLE);
                    break;
                }
            }
            $out[] = $w;
        }

        return implode(' ', $out);
    }

    public function failed(): void
    {
        Media::find($this->mediaId)?->setCustomProperty('read', 'failed')->save();
    }
}
