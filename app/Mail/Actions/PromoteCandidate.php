<?php

namespace App\Mail\Actions;

use App\Cars\Brand;
use App\Cars\CarModel;
use App\Cars\Identity;
use App\Cars\Region;
use App\Cars\Settlement;
use App\Cars\Vin\VinAutofill;
use App\Mail\Candidate;
use App\Mail\CandidateState;
use App\Mail\Extraction\Code;
use App\Mail\Scope;
use App\Offers\Intake\DraftSource;
use App\Offers\Intake\OpenDraft;
use App\Offers\Offer;
use App\Offers\Pricing;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Support\Carbon;

/**
 * Кандидат → черновик оффера: поля из писем, вендор по отправителю, все ветки кандидата привязаны —
 * их файлы едут в черновик. Если предложение с тем же убытком или VIN уже есть, второго не будет: письма к нему.
 */
final class PromoteCandidate
{
    public function __construct(private OpenDraft $open, private LinkThread $link) {}

    /**
     * `$by` null — завела почта сама (`Offers\Actions\AutoOffer`), в истории «Заведён из письма». Черновик — одна дверь
     * `OpenDraft`: предложение машины уже есть — письма к нему (архивное — снова черновик, отменённое — как есть).
     */
    public function __invoke(Candidate $candidate, ?User $by): Offer
    {
        return $this->promote($candidate, $by)[0];
    }

    /** @return array{0: Offer, 1: string} предложение и исход `OpenDraft` (`created`, `reopened`, `existing`) */
    public function promote(Candidate $candidate, ?User $by): array
    {
        [$offer, $outcome] = ($this->open)(new DraftSource('mail', $candidate->code, $candidate->value('vin'), $this->data($candidate),
            created: $by ? [] : ['mail' => true], why: 'Из письма', reopenCancelled: false, reopenArchived: $by !== null), $by);
        $candidate->update(['state' => CandidateState::Promoted, 'offer_id' => $offer->id]);
        // Ветки — после заведения: импорт файлов берёт уникальную блокировку в базе, и если прежний импорт этой ветки
        // ещё в очереди (черновик завели, отменили и завели снова), неудачная вставка блокировки обрывала транзакцию.
        $this->linkAll($candidate, $offer);
        // Завёл человек из «Из писем» — цепочку он видел, её письма прочитаны (`ReadSettled`); почта сама — нет.
        if ($by) {
            app(ReadSettled::class)->candidate($candidate);
        }

        return [$offer, $outcome];
    }

    /**
     * Черновик из свёртки писем.
     * Марка — только из справочника (разбор уже сверил её со словарём, новой марки из письма не заводим).
     * Чего письмо не сказало — из VIN (`VinAutofill`: кузов, КПП, привод, топливо, объём, мощность; год — только
     * у марок, которые его кодируют): письмо важнее. Город — из справочника, срок страховой — из «ответить до».
     *
     * @return array<string, mixed>
     */
    public function data(Candidate $candidate): array
    {
        $v = fn (string $f) => $candidate->value($f);
        $brand = $v('brand') ? Brand::known($this->clean($v('brand'))) : null;
        $model = $brand && $v('model') ? CarModel::resolve($brand, $this->clean($v('model'))) : null;
        $vendor = $v('vendor_id') ? Vendor::find($v('vendor_id')) : Vendor::forSender($v('sender'), Scope::Offers);
        $answerBy = $v('answer_by') ? Carbon::parse($v('answer_by')) : null;

        $data = array_filter([
            'brand_id' => $brand?->id,
            'model_id' => $model?->id,
            'year' => $v('year') ? (int) $v('year') : null,
            'vin' => $v('vin'),
            'mileage' => $v('mileage'),
            'fuel' => $v('fuel'),
            'transmission' => $v('transmission'),
            'drive' => $v('drive'),
            'engine_volume' => $v('engine_volume'),
            'engine_power' => $v('engine_power'),
            'color' => $v('color'),
            // «582» вместо суммы — недочитанное письмо, а не закупочная.
            'floor_price' => (int) $v('floor_price') >= Pricing::MIN ? $v('floor_price') : null,
            'owner_price' => $v('owner_price'),
            'inspection_address' => $v('location'),
            // Город письма, а нет его — место из адреса осмотра («Пермский край, д. Ванюки, …»).
            // Село без региона — с регионом из темы («… Самарская обл.»); справочник места не знает вовсе — как написано
            // (`Settlement::orFree`, 18.11.2026, владелец: «лучше регион с ошибкой, чем пустота»).
            'settlement_id' => ($v('city') ? Settlement::named($v('city'))['id'] ?? Settlement::resolve($v('city'), $area = $candidate->extracted['city']['region'] ?? Region::inText((string) $candidate->subject)?->name)['id'] ?? null : null)
                ?? Settlement::inAddress($v('location'))['id'] ?? ($v('city') ? Settlement::orFree($v('city'), $area ?? null)['id'] ?? null : null),
            // Без номера у вендора, у которого так бывает (ТИТ), — «б/н», как вписывают руками; машину держит госномер.
            'claim_ref' => $candidate->code ?? ($vendor?->claim_ref_optional ? Code::NONE : null),
            'plate' => $v('plate'),
            'vendor_id' => $vendor?->id,
            'prices_include_vat' => $v('vat') ?? Vendor::offersVat($vendor?->id),
            'supplier_vat' => $v('vat') === null ? Vendor::supplierVat($vendor?->id) : ($v('vat') ? 22 : 0),
            // Откуда ставка (08.12.2026): по вендору — `vendor` (прежде без источника, и переспрос «Принять» не говорил, откуда она),
            // по письму — с письмом и его датой: свежее письмо или документ сравниваются с ней (`SupplierVat::put`).
            'supplier_vat_source' => $v('vat') === null ? (Vendor::supplierVat($vendor?->id) === null ? null : 'vendor') : 'letter',
            'supplier_vat_message_id' => $v('vat') === null ? null : $candidate->message?->id,
            'supplier_vat_at' => $v('vat') === null ? null : ($candidate->message?->date_at ?? now()),
            'answer_by' => $v('answer_by'),
            'insurer_deadline_at' => $answerBy?->toDateString(),
            // Срок обязывающего предложения — из протокола торгов во вложении (`DocumentFields::binding`).
            'binding_until' => $v('binding_until'),
            'insured_name' => $v('insured_name'),
            'insured_phone' => \App\Offers\SupplierPhones::has((string) $v('insured_phone')) ? null : $v('insured_phone'),
            'flags' => $v('flags') ?: null,
            'holder' => $v('holder'),
            'docs_required' => $v('docs_required') ?: null,
            'contact_name' => $v('contact_name') ?? $candidate->message?->from_name,
            'contact_email' => $v('sender'),
            'description' => $v('photos_url') ? 'Фото: '.$v('photos_url') : null,
        ], fn ($x) => $x !== null && $x !== '');
        if ($data['vin'] ?? null) {
            $byVin = app(VinAutofill::class)->suggest($data['vin'])['values'];
            // Марку сказало письмо, а VIN — другую: модель по VIN к этой марке не подходит.
            if (isset($data['brand_id'], $byVin['brand_id']) && $data['brand_id'] !== $byVin['brand_id']) {
                unset($byVin['model_id']);
            }
            foreach ($byVin as $field => $value) {
                if ($value !== null && ! isset($data[$field])) {
                    $data[$field] = $value instanceof \BackedEnum ? $value->value : $value;
                }
            }
        }

        return $data;
    }

    private function linkAll(Candidate $candidate, Offer $offer): void
    {
        foreach ($candidate->threads() as $thread) {
            if ($thread->offer_id !== $offer->id) {
                ($this->link)($thread, $offer);
            }
        }
        $this->link->forOffer($offer);
    }

    /** Цепочка о машине, что уже в CRM (`AutoOffer::docsOwner`): письма — к ней, цепочка уходит из «Из писем». */
    public function attach(Candidate $candidate, Offer $offer): void
    {
        $candidate->update(['state' => CandidateState::Promoted, 'offer_id' => $offer->id]);
        $this->linkAll($candidate, $offer);
    }

    /** Предложение с тем же убытком (любое, и из архива) или VIN (живое) — `Identity`. */
    public function existing(Candidate $candidate): ?Offer
    {
        return Identity::offerFor(Code::key($candidate->code), $candidate->value('vin'));
    }

    /** Мобильный Mail рвёт «T 7» на два слова и оборачивает в звёздочки. */
    private function clean(string $value): string
    {
        $value = trim((string) preg_replace('/[*_]+/u', '', $value));

        return (string) preg_replace('/\b([A-Za-z])\s+(\d)\b/u', '$1$2', $value);
    }
}
