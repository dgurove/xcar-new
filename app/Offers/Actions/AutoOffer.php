<?php

namespace App\Offers\Actions;

use App\Cars\Brand;
use App\Cars\Identity;
use App\Cars\Vin\Vin;
use App\Mail\Actions\PromoteCandidate;
use App\Mail\Candidate;
use App\Mail\CandidateState;
use App\Mail\Extraction\Code;
use App\Mail\Extraction\Patterns;
use App\Mail\Extraction\QuotationStripper;
use App\Mail\Jobs\ImportThreadFiles;
use App\Mail\Message;
use App\Mail\Scan\AutoScan;
use App\Mail\Scope;
use App\Offers\Intake\OpenDraft;
use App\Offers\LegacyClaim;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\Pricing;
use App\Park\Sale;
use App\Park\Vehicle;
use App\Support\Nav;
use App\Vendors\Vendor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Письмо-предложение на deal@ / offer@ → черновик сам (12.10.2026, владелец: «80 штук прокликивать „Завести“ неудобно,
 * пусть превращаются в черновики, но ТОЛЬКО если система уверена, что это предложение, а не левое письмо»). Дверь та же,
 * что «Завести» (`PromoteCandidate`): поля из писем, ветки к черновику, файлы — `ImportThreadFiles` (вложения, архивы,
 * облако), документы читаются в фоне (`AutoScan`, предмет `o:{id}`), пустые поля встают сами.
 *
 * Порядок — как просил владелец: сначала номер убытка и закупочная (по ним ясно, в какую вкладку встанет строка:
 * «Из таблицы Кати», «Без продажной цены» или «Без закупочной»), черновик с ними сразу — строка появляется, — а файлы и
 * распознанное догружаются на глазах.
 *
 * Не уверены (14.12.2026, владелец: «в раздел „Из писем“ никто никогда не заходит», «должна быть задача для всех») — черновик всё
 * равно заводится, но во вкладку «Неразобранное» (`offers.unsorted_at`, `unsure`): ответ в переписке по сделке вне системы,
 * платёжка, просьба документов, вендор не узнан и прочее ниже. В «Из писем» остаются только история ящика (письмо старше
 * недели), цепочка, по которой черновик удалили руками, и машина на парковке, проданная не через нас (`KEEPS`).
 *
 * Раньше не заводилось — цепочка ждала человека в «Из писем»: вендор не узнан, номера убытка нет (у вендора без номеров —
 * `claim_ref_optional` — нет ни VIN, ни госномера, или машина уже в CRM) или их несколько (письмо о двух машинах), номер в документах письма другой, машины нет (ни VIN, ни марки из справочника), письмо старше недели
 * (история ящика), давняя пересылка с номером не из таблицы Кати (у вендора с вывозом каждой машины — заводится).
 */
final class AutoOffer
{
    /** Письмо старше — не новое предложение, а догнавшая история: решит человек. */
    private const FRESH_DAYS = 7;

    /** Пересланное письмо старше — давняя история: заводим, только если номер в таблице Кати (их Андрей и пересылает). */
    private const FORWARD_DAYS = 30;

    /** Сколько отставших цепочек часы заводят за тик: тик держит слоты и волны, а строки входят по одной, не пачкой. */
    private const CATCH_UP = 5;

    /** Причины, по которым цепочка остаётся в «Из писем», а не идёт в «Неразобранное» (`unsure`). */
    private const KEEPS = ['не ждёт в «Из писем»', 'черновик по ней удалили руками', 'письма вендора нет', 'письмо старше недели', 'ТС на парковке уже на выдачу'];

    public function __construct(private PromoteCandidate $promote, private UpdateOffer $update) {}

    /** Не уверены, что это предложение, но заводим в «Неразобранное»: причина есть и она не из `KEEPS`. */
    public static function unsure(?string $why): bool
    {
        return $why !== null && ! in_array($why, self::KEEPS, true);
    }

    /** Почему цепочка не заводится сама; null — заводится. `$old` — прогон руками: возраст письма не в счёт. */
    public function blocker(Candidate $candidate, bool $old = false): ?string
    {
        if ($candidate->scope !== Scope::Offers || $candidate->state !== CandidateState::New) {
            return 'не ждёт в «Из писем»';
        }
        if (Cache::has(self::declinedKey($candidate->id))) {
            return 'черновик по ней удалили руками';
        }
        $letter = $this->letter($candidate);
        if (! $letter) {
            return 'письма вендора нет';
        }
        if (! $old && $letter->date_at && $letter->date_at->lt(now()->subDays(self::FRESH_DAYS))) {
            return 'письмо старше недели';
        }
        $body = $letter->text_body ?: strip_tags((string) $letter->html_body);
        $why = self::notAnOffer((string) $letter->subject, $body, $letter->attachments->pluck('filename')->all());
        // «Fwd: RE: …», но в цепочке вендор прямо предлагает машину (18.11.2026, Энергогарант Lada Granta У-000-027778/26:
        // «Интересен ли ЛОТ?» — Андрей переслал ответ, цепочка неделю ждала в «Из писем»): это предложение.
        if ($why && ! ($why === 'ответ в переписке' && self::offered($candidate))) {
            return $why;
        }
        if (! $candidate->vendor_id && ! $candidate->value('vendor_id')) {
            return 'вендор не узнан';
        }
        $vendor = Vendor::find($candidate->vendor_id ?: $candidate->value('vendor_id'));
        $codes = $candidate->messages->flatMap(fn (Message $m) => array_filter($m->keys(), fn ($k) => str_starts_with($k, 'code:')))->unique();
        if ($codes->count() > 1 && ! self::splitByCar($candidate, $codes)) {
            return 'в письмах несколько номеров убытка';
        }
        if (! $candidate->code) {
            // У вендора без номеров убытка (ТИТ, 04.11.2026: «Годные остатки Volkswagen Amarok Х139КН750» ждали в «Из писем»)
            // машину держат VIN или госномер; госномер живого предложения — письма к нему, а не второй черновик.
            return $vendor?->claim_ref_optional ? self::unnumbered($candidate) : 'номера убытка нет';
        }
        // 12.10.2026, 511791/2026: Совкомбанк в июньском письме «Вывоз ГОТС по делу 511791» приложил договор и акт по делу
        // 114725-26 — номер встал из темы, машина и VIN из чужих документов. Номер в документах другой — решает человек;
        // разница только в годе («-25» в теме, «-26» в договоре) — то же дело, его год берёт `__invoke` по таблице Кати.
        $docs = self::docClaims($letter);
        $number = self::number($candidate->code);
        // Номер темы есть в таблице Кати — ему верим: в договоре бывает опечатка (564694 вместо 564964).
        $listed = LegacyClaim::where('claim_ref_key', Code::key($candidate->code))->exists();
        // Номер в теме — опечатка вендора, а машина по VIN уже в CRM с номером из документов (18.11.2026, Совкомбанк «Вывоз ГОТС
        // по делу 896536/2026» о Chery 879585/2026): письма ложатся к ней (`__invoke`).
        if ($docs && $number && ! $listed && ! in_array($number, array_map(self::number(...), $docs), true) && ! self::docsOwner($candidate, $docs)) {
            return 'номер убытка в теме и в документах разный';
        }
        // 12.10.2026: Катя переслала июньское письмо, машина продана давно. Давнюю пересылку заводим, только если номер в
        // таблице Кати: её Андрей и пересылает пачкой. У вендора, чьи машины вывозим все (Совкомбанк), — заводим всегда
        // (18.10.2026, владелец: 483511/2024 письмом марта 2025 Катя заводила руками — машина ещё стояла у клиента).
        $sent = self::forwardedAt($letter->text_body ?: strip_tags((string) $letter->html_body));
        if (! $old && $sent && $sent->lt(now()->subDays(self::FORWARD_DAYS)) && ! $listed && ! $vendor?->pickup_on_arrival) {
            return 'давнее пересланное письмо, номера нет в таблице Кати';
        }
        if (! Vin::full((string) $candidate->value('vin')) && ! ($candidate->value('brand') && Brand::known((string) $candidate->value('brand')))) {
            return 'машины нет: ни VIN, ни марки';
        }
        // Та же машина на парковке с заявкой на выдачу — продана не через нас (13.11.2026, `Park\Sale::soldElsewhere`).
        $vin = Vin::full((string) $candidate->value('vin')) ? (string) $candidate->value('vin') : null;
        $parked = Identity::vehicleFor(Vehicle::keyFor((string) $candidate->code) ?: null, $vin);
        if ($parked && Sale::soldElsewhere($parked)) {
            return 'ТС на парковке уже на выдачу';
        }

        return null;
    }

    /**
     * Письмо о нескольких машинах, а цепочки уже разрезаны по машинам (04.11.2026: «110927-26 и 110945-26 Мерседес
     * Актрос + Когель» — тягач и прицеп, у каждой цепочки свой номер и VIN): у этой цепочки свой номер и VIN, остальные
     * номера письма — у соседних цепочек тех же писем. Иначе это одна цепочка на две машины — решает человек.
     *
     * @param  Collection<int, string>  $codes  ключи «code:…» писем цепочки
     */
    private static function splitByCar(Candidate $candidate, Collection $codes): bool
    {
        if (! $candidate->code || ! Vin::full((string) $candidate->value('vin'))) {
            return false;
        }
        $siblings = Candidate::where('id', '!=', $candidate->id)
            ->whereHas('messages', fn ($q) => $q->whereIn('mail_messages.id', $candidate->messages->pluck('id')))
            ->pluck('code')->map(fn ($c) => 'code:'.Code::key($c));

        return $codes->diff([...$siblings, 'code:'.Code::key($candidate->code)])->isEmpty();
    }

    /** Почему цепочка без номера убытка не заводится; null — заводится. */
    private static function unnumbered(Candidate $candidate): ?string
    {
        $vin = Vin::full((string) $candidate->value('vin')) ? (string) $candidate->value('vin') : null;
        $plate = Patterns::plateKey($candidate->value('plate'));
        if (! $vin && ! $plate) {
            return 'номера убытка нет, ни VIN, ни госномера';
        }
        if (! ($candidate->value('brand') && Brand::known((string) $candidate->value('brand'))) && ! $vin) {
            return 'машины нет: ни VIN, ни марки';
        }
        $live = fn () => Offer::whereNotIn('offers.state', [OfferState::Archived, OfferState::Cancelled]);
        if (($vin && Identity::offerByVin($vin)) || ($plate && $live()->whereCar('plate', $plate)->exists())) {
            return 'машина уже в CRM';
        }

        return null;
    }

    /**
     * Письмо похоже на предложение полями, но это переписка (12.10.2026, 154671/2026: «RE: Вывоз ГОТС…», «ПП прикладываю,
     * банк поторопил» — платёжные поручения Совкома Кате; черновик встал в «Без продажной»). Не предложение:
     * - ответ «RE:» / «Ответ:» — своей темой или темой пересланного: по таким и раньше решал человек (из шести «RE:» в
     *   «Из писем» сотрудники завели пять, и это были разные дела);
     * - платёжка: все вложения, кроме картинок подписи, — «ПП …» / «платёжное…». «ПП» в словах письма не признак: у
     *   Совкома это ещё и «акт ПП» — приёма-передачи.
     * Пересылку старого письма не отсекаем: Андрей пересылает пачкой давние предложения по сделкам из таблицы Кати.
     *
     * @param  list<string>  $files
     */
    public static function notAnOffer(string $subject, string $body, array $files): ?string
    {
        // «Fwd: RE: …» — Андрей переслал ответ в переписке: тоже ответ.
        $reply = '/^\s*(?:(?:fwd?|пересл\w*)\s*(?:\[\d+\])?\s*:\s*)*(?:re|ответ|отв)\s*(?:\[\d+\])?\s*:/iu';
        $inner = QuotationStripper::forwardedBody($body);
        $innerSubject = $inner !== null && preg_match('/^\s*(?:Тема|Subject)\s*:\s*(.+)$/umi', $inner, $m) ? $m[1] : '';
        if (preg_match($reply, $subject) || preg_match($reply, $innerSubject)) {
            return 'ответ в переписке';
        }
        $docs = array_values(array_filter($files, fn ($f) => ! preg_match('/^image\d*\.(png|jpe?g|gif)$/i', $f)));
        $payment = '/^\s*(?:ПП|п\/п)(?![\p{L}])|платёжн|платежн/iu';
        if ($docs && count(array_filter($docs, fn ($f) => preg_match($payment, $f))) === count($docs)) {
            return 'письмо о платеже';
        }
        // Просьба прислать бумаги по делу без единого файла (04.11.2026: «Пришлите, пожалуйста, ДКП» по 993145/2025, «запрос
        // документов по вывозу 934000-2025» — встали черновиками без фото, машины давно проданы вне системы): предложение
        // приходит с фото и документами, а это вопрос — ждёт ответа в почте.
        $own = QuotationStripper::ownText($body);
        if (! $docs && preg_match('/запрос\w*\s+(?:документ|лизинга)|(?:пришлите|присла\w+|направ\w+|просьба\s+прислать)[^.\n]{0,40}(?:ДКП|АПП|ДК\b|документ|договор|скан)/iu', $subject."\n".$own)) {
            return 'просят документы, а не предлагают';
        }

        return null;
    }

    /** Вкладка, куда встанет строка: номер в таблице Кати — туда, иначе по закупочной из письма. */
    public function tab(Candidate $candidate): string
    {
        return match (true) {
            LegacyClaim::where('claim_ref_key', Code::key($candidate->code))->exists() => 'legacy',
            max((int) $candidate->value('floor_price'), (int) $candidate->value('max_bid')) >= Pricing::MIN => 'unpriced',
            default => 'nofloor',
        };
    }

    /** Завести (неуверенное — в «Неразобранное»); null — ждёт человека в «Из писем» или письма легли к уже заведённому. */
    public function __invoke(Candidate $candidate, bool $old = false, ?string $unsure = null): ?Offer
    {
        $candidate->refresh()->load('messages');
        // `$unsure` — причина не верить, даже если правила уверены (`offers:unsorted`: черновик по цепочке уже удаляли руками).
        $why = $this->blocker($candidate, $old) ?? $unsure;
        if ($why && ! self::unsure($why)) {
            return null;
        }
        if ($owner = self::docsOwner($candidate, self::docClaims($this->letter($candidate)))) {
            $this->promote->attach($candidate, $owner);
            Nav::forgetStaffCounts();

            return null;
        }
        try {
            [$offer, $outcome] = $this->promote->promote($candidate, null);
        } catch (Throwable $e) {
            Log::info('Предложение из письма не завелось само', ['candidate' => $candidate->id, 'error' => $e->getMessage()]);

            return null;
        }
        // Номер или VIN уже у другого (и `IdentityTaken` внутри «Завести») — письма легли к нему, новой строки нет.
        if ($outcome !== OpenDraft::CREATED) {
            return null;
        }
        if ($why) {
            $offer->forceFill(['unsorted_at' => now(), 'unsorted_why' => mb_substr($why, 0, 120)])->save();
            $offer->log(\App\Offers\OfferEventType::Note, null, ['text' => 'В «Неразобранное», почта не уверена, что это предложение ('.$why.')']);
        }
        // Номер в теме и в договоре разнится только годом, и в таблице Кати — вариант из договора: берём его (12.10.2026,
        // 678776-25 в теме, 678776-26 в договоре и в таблице — черновик встал мимо таблицы, призрак остался).
        if (! LegacyClaim::where('claim_ref_key', $offer->claim_ref_key)->exists()) {
            $fit = collect(self::docClaims($this->letter($candidate)))->first(fn ($c) => LegacyClaim::where('claim_ref_key', Code::key($c))->exists());
            if ($fit) {
                $offer = ($this->update)($offer, ['claim_ref' => $fit], null, ['why' => 'Номер из договора, как в таблице Кати']);
            }
        }
        AutoScan::await($offer);
        // Файлы письма уже на месте (нечего тянуть из ящика) — читать сразу.
        if (! ImportThreadFiles::progressOf($offer)) {
            AutoScan::filesArrived($offer);
        }
        Nav::forgetStaffCounts();

        return $offer;
    }

    /**
     * Подстраховка часов (`offers:tick`): цепочка последнего часа, что должна была завестись при письме, но не завелась
     * (письмо пришло посреди выкладки). Свежие две минуты не трогаем — их заводит само письмо. Не больше `CATCH_UP` за
     * тик: 12.10.2026 после выкладки часы завели разом 44 цепочки, которые Андрей переслал пачкой за час до неё, — тик
     * держался полторы минуты, строки вошли кучей. Старее часа — хвост: его заводит `offers:auto-drafts`.
     */
    public function catchUp(): int
    {
        // Последний час — как раньше, каждый проход; что старше часа и ещё не пройдено (`CAUGHT_UP` — номер цепочки) — тоже,
        // по одному разу, не дальше недели (26.11.2026; было только окно в час: часы простояли дольше — выкладка, перезагрузка,
        // замок — и письма из простоя не становились черновиками никогда).
        $cursor = Cache::get(self::CAUGHT_UP) ?? Candidate::where('created_at', '<', now()->subHour())->max('id') ?? 0;
        $done = 0;
        $passed = $cursor;
        $batch = $this->waiting(fn ($q) => $q->whereBetween('created_at', [now()->subDays(self::FRESH_DAYS), now()->subMinutes(2)])
            ->where(fn ($w) => $w->where('created_at', '>=', now()->subHour())->orWhere('id', '>', $cursor))->limit(self::CATCH_UP));
        foreach ($batch as $candidate) {
            if ($candidate->created_at < now()->subHour()) {
                $passed = max($passed, $candidate->id);
            }
            try {
                $done += (int) (bool) $this($candidate);
            } catch (Throwable $e) {
                report($e);
            }
        }
        Cache::forever(self::CAUGHT_UP, $passed);

        return $done;
    }

    /** Докуда (номер цепочки старше часа) часы прошли «Из писем» (`catchUp`). */
    private const CAUGHT_UP = 'auto-offer:caught-up';

    /** @return Collection<int, Candidate> ждущие цепочки предложений, старые первыми */
    public function waiting(?callable $scope = null): Collection
    {
        return Candidate::where('scope', Scope::Offers)->where('state', CandidateState::New)->when($scope, $scope)->orderBy('id')->get();
    }

    /**
     * Черновик из письма удалили руками («Отменить», корзина): цепочка снова ждёт в «Из писем», и сама больше не
     * заводится — иначе часы завели бы её снова через минуту.
     */
    public static function declined(int $candidateId): void
    {
        Cache::forever(self::declinedKey($candidateId), true);
    }

    /** Удаляли ли руками черновик по цепочке (`declined`). */
    public static function wasDeclined(int $candidateId): bool
    {
        return Cache::has(self::declinedKey($candidateId));
    }

    /** Снять метку «удалили руками» (`offers:unsorted`: цепочку разбирают заново, в «Неразобранное»). */
    public static function undecline(int $candidateId): void
    {
        Cache::forget(self::declinedKey($candidateId));
    }

    private static function declinedKey(int $candidateId): string
    {
        return "auto-offer:declined:{$candidateId}";
    }

    /**
     * Номера дел в именах документов письма: «Договор комиссии 114725-26.docx», «Акт приема-передачи 476135-26.docx».
     *
     * @return list<string> нормальной записью («114725/2026»)
     */
    public static function docClaims(?Message $letter): array
    {
        if (! $letter) {
            return [];
        }

        return $letter->attachments->pluck('filename')
            ->map(fn ($f) => preg_match('/(?:договор|акт)\D*?(\d{4,7}[-\/]\d{2,4})(?!\d)/iu', (string) $f, $m) ? Code::normalize($m[1]) : null)
            ->filter()->unique()->values()->all();
    }

    /** Номер дела без года: «114725/2026» → «114725». */
    /**
     * Живое предложение машины по VIN цепочки, чей номер — в документах письма, а номер темы — другой: тема с опечаткой.
     *
     * @param  list<string>  $docs
     */
    private static function docsOwner(Candidate $candidate, array $docs): ?Offer
    {
        $vin = (string) $candidate->value('vin');
        if (! $docs || ! Vin::full($vin) || ! ($offer = Identity::offerByVin($vin)) || ! ($own = self::number($offer->claim_ref))) {
            return null;
        }
        $theme = self::number($candidate->code);

        return $own !== $theme && in_array($own, array_map(self::number(...), $docs), true) ? $offer : null;
    }

    /** В письмах вендора цепочки — прямое предложение машины: «Интересен ли лот?», «Предлагаем принять участие», «готова к передаче». */
    private static function offered(Candidate $candidate): bool
    {
        return $candidate->messages->contains(fn (Message $m) => ! $m->isOurs() || $m->isForwardedByStaff()
            ? (bool) preg_match('/интересен\s+ли\s+(?:лот|тс|автомобиль)|предлагаем\s+(?:принять\s+участие|приобрести|рассмотреть)|готов\w*\s+к\s+передаче|прошу\s+принять\s+в\s+работу/iu',
                (string) ($m->text_body ?: strip_tags((string) $m->html_body)))
            : false);
    }

    private static function number(?string $claim): ?string
    {
        return preg_match('/^(\d{4,7})(?:\/\d{2,4})?$/', (string) Code::normalize($claim), $m) ? $m[1] : null;
    }

    /** Дата пересланного письма из шапки пересылки («Дата: Четверг, 18 июня 2026, 12:56 +03:00»); не пересылка — null. */
    public static function forwardedAt(string $body): ?Carbon
    {
        $months = ['января' => 1, 'февраля' => 2, 'марта' => 3, 'апреля' => 4, 'мая' => 5, 'июня' => 6, 'июля' => 7, 'августа' => 8, 'сентября' => 9, 'октября' => 10, 'ноября' => 11, 'декабря' => 12];
        if (! preg_match('/(?:Дата|Date|Отправлено|Sent)\s*:[^\n]*?(\d{1,2})\s+('.implode('|', array_keys($months)).')\s+(\d{4})/iu', $body, $m)) {
            return null;
        }

        return Carbon::create((int) $m[3], $months[mb_strtolower($m[2])], (int) $m[1]);
    }

    /** Письмо-предложение: то, с которого цепочка началась, иначе первое входящее. */
    private function letter(Candidate $candidate): ?Message
    {
        return $candidate->message ?? $candidate->messages->first(fn (Message $m) => ! $m->isOurs());
    }
}
