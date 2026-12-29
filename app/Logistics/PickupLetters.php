<?php

namespace App\Logistics;

use App\Logistics\Events\TransportMoved;
use App\Mail\Scope;
use App\Mail\Template;
use App\Notifications\DealEventNotice;
use App\Notifications\Notify;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Support\Memo;
use App\Support\OneCar;
use App\Support\ShowMemo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Письма поставщику о вывозе (23.11.2026, разбор писем Совкомбанка: «когда вывоз?», «сообщите за сутки», «пришлите доверенность
 * на представителя», «вывезли? пришлите акт» — висели неразобранными). У вендора с галкой «Письма о вывозе» (`vendors.pickup_letters`)
 * вывоз от владельца даёт два дела:
 * - есть дата вывоза (`Call::agree`, «Перенести» на другой день — снова) — «Сообщить поставщику дату вывоза»: шаблон
 *   «Поставщику: дата вывоза», к письму — постоянные файлы шаблона (доверенность, `Template` медиа `files`);
 * - «Забрал» и акт у нас — «Отправить поставщику акт вывоза»: шаблон «Поставщику: ТС вывезено», к письму — акт и соглашение,
 *   приложенные к машине после вывоза (`Template::PICKUP_ACT`). Акта ещё нет — дела нет (27.12.2026, владелец: «задачей только если
 *   акт вывоза нам прислали; пока не прислали, нечего же отправлять»; `ACT_SQL`), в дорожке «Вывоз» — «Ждём акт» (`waitsAct`).
 * Дело закрывает письмо из окна (скрытое `pickup_letter`, `MailController::send` → `Actions\MarkPickupLetter`; не ушло —
 * дело снова, `MarkPickupLetter::failed`) или «Без письма — сообщили сами». Шаблоны находят по метке вложения (`Template::PICKUP_*`). Видно в дорожке
 * «Вывоз» окна и страницы, у идущей сделки — делом «Написать поставщику» (`Position::pickupLetter`, `NEEDS_US_SQL`), админам —
 * уведомлением, когда дело появилось (`TransportMoved`).
 */
final class PickupLetters
{
    public const DATE = 'Поставщику: дата вывоза';

    public const ACT = 'Поставщику: ТС вывезено';

    /** Шаблоны по умолчанию — заводятся миграцией, дальше правятся в настройках почты. */
    public const LETTERS = [
        'date' => ['name' => self::DATE, 'subject' => '{{ claim_ref }}', 'attach' => Template::PICKUP_DATE,
            'body' => "Здравствуйте!\n\nВывоз {{ car }}, VIN {{ vin }} ({{ claim_ref }}): {{ pickup_at }}, {{ pickup_place }}.\nЗабирает {{ driver }}. Доверенность во вложении."],
        'act' => ['name' => self::ACT, 'subject' => '{{ claim_ref }}', 'attach' => Template::PICKUP_ACT,
            'body' => "Здравствуйте!\n\n{{ car }}, VIN {{ vin }} ({{ claim_ref }}) вывезено {{ picked_at }}. Акт приёма-передачи во вложении."],
    ];

    /** Документ машины — акт или соглашение: прикладывается к письму о вывозе. */
    private const ACT_FILE = '/акт|апп|соглашени|приема|приёма|передач/iu';

    /**
     * Когда нам прислали подписанный акт вывоза `pt` от поставщика `pv`: скан или фото в документах машины с «акт» в названии, не
     * раньше чем за день до вывоза («Забрал» жмут и назавтра). Назвали иначе («WhatsApp Image…») — отправляют или отмечают руками
     * из дорожки «Вывоз» (`waitsAct`). Не он: бланк поставщика (Word), акт осмотра и акт с нашим покупателем — его называют «…акт-Прайм-Светлаков-…»,
     * а с поставщиком — «…акт-Прайм-совком-…» или по номеру дела.
     */
    public const ACT_SQL = "(select max(am.created_at) from media am where am.model_type = 'App\\Cars\\Car' and am.model_id = pt.car_id
        and am.collection_name = 'papers' and am.created_at >= date_trunc('day', pt.picked_at) - interval '1 day' and am.file_name !~* '\.(docx?|rtf|odt|xlsx?)$'
        and concat_ws(' ', am.name, am.file_name) ~* '(^|[^а-яё])(акт|апп)([^а-яё]|$)|при[её]ма.{0,3}передач'
        and concat_ws(' ', am.name, am.file_name) !~* 'акт[^а-яё]{0,3}осмотр'
        and concat_ws(' ', am.name, am.file_name) !~* ('пра(?:й|и[^а-яё]?)м[^а-яёa-z0-9]+(?!' || lower(left(split_part(pv.name, ' ', 1), 6)) || ')[а-яёa-z]'))";

    /**
     * Дело одним условием над вывозом `pt` и машиной `po` (вендор с галкой). Миграция `pickup_letters` закрыла прошлое: дата — у
     * вывозов, чей день прошёл; акт — у забранных раньше недели.
     */
    public const DUE_SQL = 'exists (select 1 from offers po join vendors pv on pv.id = po.vendor_id and pv.pickup_letters
        join transports pt on pt.car_id = po.car_id and pt.id = ('.self::LATEST_SQL.')
        where po.id = offer_positions.offer_id and ((pt.picked_at is not null and pt.supplier_act_at is null and '.self::ACT_SQL.' is not null)
            or (pt.picked_at is null and pt.pickup_at is not null and pt.supplier_told_for is distinct from pt.pickup_at)))';

    /** Вывоз от владельца — последний живой вывоз продажи машины `pt` (как `Offer::pickupTask`): старые дел не дают. */
    public const LATEST_SQL = "select max(t2.id) from transports t2 where t2.car_id = pt.car_id and t2.origin = 'sale' and t2.kind = 'pickup' and t2.state <> 'cancelled'";

    /**
     * Какое письмо ждёт у машины: вид, дело словом, с какого момента, вывоз и адрес окна письма. Нет — null.
     *
     * @return array{kind: string, title: string, since: Carbon, transport: Transport, url: ?string}|null
     */
    public static function due(Offer $offer): ?array
    {
        if (! $offer->vendor?->pickup_letters || ! ($t = $offer->pickupTask) || $t->state === TransportState::Cancelled) {
            return null;
        }
        $kind = self::kindOf($t);
        if (! $kind) {
            return null;
        }
        return [
            'kind' => $kind,
            'title' => $kind === 'act' ? 'Отправить поставщику акт вывоза' : 'Сообщить поставщику дату вывоза',
            'since' => $kind === 'act' ? self::actAt($t) : ($t->agreed_at ?? $t->updated_at),
            'transport' => $t,
            'url' => self::url($offer, $t, $kind),
        ];
    }

    /** Окно письма о вывозе. Шаблон — по метке вложения, а не названию: его правят в настройках почты. */
    public static function url(Offer $offer, Transport $t, string $kind): ?string
    {
        $template = Template::where('scope', Scope::Offers)->where('attach', $kind === 'act' ? Template::PICKUP_ACT : Template::PICKUP_DATE)->orderBy('id')->value('id');

        return $template ? "/work/mail/new?offer={$offer->number}&template={$template}&pickup={$t->id}:{$kind}" : null;
    }

    public static function kindOf(Transport $t): ?string
    {
        return match (true) {
            $t->picked_at !== null => $t->supplier_act_at === null && self::actAt($t) ? 'act' : null,
            $t->pickup_at !== null => $t->supplier_told_for?->equalTo($t->pickup_at) ? null : 'date',
            default => null,
        };
    }

    /** Когда прислали акт этого вывоза; не прислали — null (`ACT_SQL`). */
    public static function actAt(Transport $t): ?Carbon
    {
        if (! array_key_exists('act_at', $t->getAttributes())) {
            $t->setAttribute('act_at', Transport::query()->from('transports as pt')->join('offers as o', 'o.car_id', '=', 'pt.car_id')
                ->join('vendors as pv', 'pv.id', '=', 'o.vendor_id')->where('pt.id', $t->id)->selectRaw(self::ACT_SQL.' as act_at')->value('act_at'));
            $t->syncOriginalAttribute('act_at');
        }

        return ($at = $t->getAttributes()['act_at']) ? Carbon::parse($at) : null;
    }

    /** Вывоз, где машину забрали, а акт ещё не прислали (или не узнали его по названию) — ждём; иначе null. */
    public static function waitsAct(Offer $offer): ?Transport
    {
        $t = $offer->vendor?->pickup_letters ? $offer->pickupTask : null;

        return $t && $t->state !== TransportState::Cancelled && $t->picked_at && ! $t->supplier_act_at && ! self::actAt($t) ? $t : null;
    }

    /**
     * Ждущие письма о вывозе по машинам с идущей сделкой: offer_id → [вид, с какого момента] — строки «Сделок» спрашивают одним
     * запросом (как `ReplyReview::waiting`). @return Collection<int, array{kind: string, since: Carbon}>
     */
    public static function waiting(): Collection
    {
        return Memo::fresh() ? self::waitingRows() : once(fn () => self::waitingRows());
    }

    /** Письмо о вывозе этой машины: на её странице — запросом по ней, в списке — из общего. @return array{kind: string, since: Carbon}|null */
    public static function waitingFor(int $offerId): ?array
    {
        return (OneCar::is($offerId) ? ShowMemo::get('pickup-letter:'.$offerId, fn () => self::waitingRows($offerId)) : self::waiting())->get($offerId);
    }

    /** @return Collection<int, array{kind: string, since: Carbon}> */
    private static function waitingRows(?int $offerId = null): Collection
    {
        return Transport::query()->from('transports as pt')->join('offers as o', 'o.car_id', '=', 'pt.car_id')
            ->join('vendors as pv', 'pv.id', '=', 'o.vendor_id')->where('pv.pickup_letters', true)
            ->when($offerId, fn ($q) => $q->where('o.id', $offerId))
            ->whereRaw('pt.id = ('.self::LATEST_SQL.')')
            ->whereExists(fn ($q) => $q->from('deals as d')->whereColumn('d.offer_id', 'o.id')->whereRaw(Deal::ACTIVE_D))
            ->where(fn ($q) => $q->where(fn ($a) => $a->whereNotNull('pt.picked_at')->whereNull('pt.supplier_act_at')->whereRaw(self::ACT_SQL.' is not null'))
                ->orWhere(fn ($d) => $d->whereNull('pt.picked_at')->whereNotNull('pt.pickup_at')
                    ->whereRaw('pt.supplier_told_for is distinct from pt.pickup_at')))
            ->selectRaw('o.id as offer_id, pt.*, '.self::ACT_SQL.' as act_at')->get()
            ->mapWithKeys(fn (Transport $t) => [(int) $t->offer_id => ['kind' => self::kindOf($t) ?? 'date',
                'since' => ($t->picked_at ? self::actAt($t) : null) ?? $t->agreed_at ?? $t->updated_at]]);
    }

    /**
     * Вывозы, чьё письмо поставщику ждёт, у любой машины, не только в сделке (24.11.2026, вкладка «Сообщить поставщику» раздела
     * «Вывоз» — `Admin\PickupController`): черновик Совкомбанка вывозят до продажи. @return list<int>
     */
    public static function dueTransportIds(?string $kind = null): array
    {
        // `$kind` — только акты (`act`) или только дата (`date`).
        $act = fn ($a) => $a->whereNotNull('pt.picked_at')->whereNull('pt.supplier_act_at')->whereRaw(self::ACT_SQL.' is not null');
        $date = fn ($d) => $d->whereNull('pt.picked_at')->whereNotNull('pt.pickup_at')->whereRaw('pt.supplier_told_for is distinct from pt.pickup_at');
        $load = fn () => Transport::query()->from('transports as pt')->join('offers as o', 'o.car_id', '=', 'pt.car_id')
            ->join('vendors as pv', 'pv.id', '=', 'o.vendor_id')->where('pv.pickup_letters', true)
            ->whereRaw('pt.id = ('.self::LATEST_SQL.')')
            ->where(fn ($q) => match ($kind) {
                'act' => $q->where($act),
                'date' => $q->where($date),
                default => $q->where($act)->orWhere($date),
            })
            ->pluck('pt.id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        return Memo::fresh() ? $load() : once($load);
    }

    /**
     * Ход вывоза (`TransportMoved`): назначили день («Созвонились», «Перенести») или забрали — дело письма появилось, админам
     * уведомление. Задним числом («Уже вывезли», `batch`) — без него.
     */
    public static function moved(TransportMoved $e): void
    {
        if ($e->batch || ! in_array($e->step, ['agreed', 'picked'], true) || ! ($offer = $e->transport->saleOffer())) {
            return;
        }
        $offer->unsetRelation('pickupTask');
        if (($due = self::due($offer)) && $due['kind'] === ($e->step === 'picked' ? 'act' : 'date')) {
            Notify::toDeals(DealEventNotice::pickupLetter($offer, $due['title'], $e->by, $due['transport']));
        }
    }

    /** Подстановки письма о вывозе из вывоза машины от владельца. @return array<string, string> */
    public static function placeholders(Offer $offer): array
    {
        $t = $offer->pickupTask;
        if (! $t) {
            return [];
        }
        // Кто едет: исполнитель (водитель), иначе менеджер, что забирает сам.
        $driver = $t->executor ?? ($t->isSelfPickup() ? $offer->deal?->buyer : null);

        return [
            'pickup_at' => $t->pickup_at ? $t->pickup_at->format('d.m.Y') : '',
            'pickup_place' => (string) ($t->pickup_place ?? $t->from_address ?? ''),
            'driver' => $driver ? trim($driver->name.($driver->phone ? ', +'.ltrim($driver->phone, '+') : '')) : '',
            'picked_at' => $t->picked_at ? $t->picked_at->format('d.m.Y') : '',
        ];
    }

    /**
     * Файлы письма: постоянные файлы шаблона (доверенность), а у письма с актом — акт и соглашение машины с созвона.
     *
     * @return Collection<int, Media>
     */
    public static function files(Offer $offer, Template $template): Collection
    {
        $files = $template->getMedia('files');
        if ($template->attach === Template::PICKUP_ACT && ($t = $offer->pickupTask) && $offer->car) {
            $from = $t->agreed_at ?? $t->created_at;
            // Бланки поставщика (Word) к письму не идут (27.12.2026): уходит подписанное.
            $files = $files->concat($offer->car->getMedia('papers')->filter(fn (Media $m) => $m->created_at?->gte($from->copy()->subDay())
                && ! preg_match('/\.(docx?|rtf|odt)$/i', (string) $m->file_name) && ! self::withBuyer($offer, $m)
                && preg_match(self::ACT_FILE, (string) ($m->getCustomProperty('title') ?: $m->name ?: $m->file_name)) === 1));
        }

        return $files->filter(fn (Media $m) => is_file($m->getPath()))->values();
    }

    /** Акт или соглашение Прайма с нашим покупателем — поставщику не уходит (то же правило, что в `ACT_SQL`). */
    private static function withBuyer(Offer $offer, Media $m): bool
    {
        $vendor = preg_quote(mb_strtolower(mb_substr(explode(' ', (string) $offer->vendor?->name)[0], 0, 6)), '/');

        return preg_match('/пра(?:й|и[^а-яё]?)м[^а-яёa-z0-9]+(?!'.$vendor.')[а-яёa-z]/iu', $m->name.' '.$m->file_name) === 1;
    }
}
