<?php

namespace App\Offers\Console;

use App\Billing\ChargeKind;
use App\Billing\InvoiceState;
use App\Billing\Vat;
use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\SupplierVat;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * НДС поставщика прошлым машинам (20.11.2026, `Offers\SupplierVat`): письма поставщика и прочитанные вложения (кеш текста, OCR
 * не запускается) машин в продаже и в идущих сделках — самое свежее, где сказан НДС. Без `--apply` — только список: машина,
 * ставка, откуда и кусок текста, какой счёт за ТС перевыставится. Вписанное руками не трогается.
 */
final class SupplierVatCommand extends Command
{
    protected $signature = 'offers:supplier-vat {--apply}';

    protected $description = 'НДС поставщика из писем и документов: список, с --apply — записать';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        // Черновики — нет: НДС нужен счёту за ТС, а их письма разберёт `OnMessage` по ходу. По одной машине — память не копится.
        $ids = Offer::query()->where(fn ($q) => $q->whereIn('state', [OfferState::Gallery, OfferState::Open])
            ->orWhereIn('id', Deal::query()->active()->select('offer_id')))
            ->where(fn ($q) => $q->whereNull('supplier_vat_source')->orWhere('supplier_vat_source', '!=', 'human'))
            ->orderBy('id')->pluck('id');
        $rows = [];
        $held = [];
        foreach ($ids as $id) {
            $offer = Offer::with('vendor')->find($id);
            $found = $this->letter($offer);
            $doc = $offer->carRecord() ? SupplierVat::fromDocuments($offer->carRecord()) : null;
            if ($doc && (! $found || $doc['at']->gt($found['at']))) {
                $found = $doc + ['source' => 'document'];
            }
            if (! $found || ($offer->supplier_vat === $found['rate'] && $offer->supplier_vat_source === $found['source'])) {
                continue;
            }
            $deal = Deal::where('offer_id', $offer->id)->active()->latest('id')->with('contract')->first();
            $invoice = $deal?->isPrime() && $deal->contract?->vat_rate === null
                ? $deal->issuedInvoices()->where('kind', ChargeKind::Sale)->where('state', '!=', InvoiceState::Void)->latest('id')->first() : null;
            $reissue = $invoice && (int) $invoice->vat_rate !== $found['rate'] ? ($invoice->state === InvoiceState::Paid ? 'оплачен '.Vat::label($invoice->vat_rate) : 'перевыставится с '.Vat::label($invoice->vat_rate)) : '';
            $row = [$offer->number, $offer->vendor?->name, $offer->supplier_vat === null ? '—' : Vat::label($offer->supplier_vat), Vat::label($found['rate']),
                ($found['source'] === 'letter' ? 'письмо ' : 'документ ').$found['at']->format('d.m'), Str::limit($found['snippet'] ?? '', 70), $reissue];
            // Идущая сделка — только списком (07.12.2026: прогон стал ночным, а смена НДС на ходу перевыставляет счёт за ТС;
            // письмо и документ по ходу сделки по-прежнему ставят его сами — `OnMessage`, `Collect`).
            // Пусто → «без НДС» счёт не меняет (пустой — и так без НДС): пишется и в сделке.
            // Та же ставка из нового источника (вендор → документ) — тоже: деньги и схема от этого не меняются.
            if ($deal && $offer->supplier_vat !== $found['rate'] && ! ($offer->supplier_vat === null && $found['rate'] === 0)) {
                $held[] = $row;

                continue;
            }
            $rows[] = $row;
            if ($apply) {
                SupplierVat::put($offer, $found['rate'], $found['source'], $found['message_id'], $found['at'], proof: $found['source'] === 'document'
                    ? ['quote' => $found['snippet'], 'file' => $found['file'], 'href' => $found['href']]
                    : ['quote' => $found['snippet'], 'file' => null, 'letter' => '/offers/'.$offer->number.'/letters?at='.$found['message_id'], 'subject' => $found['subject']]);
            }
        }
        // Тип собственника (07.12.2026, `SupplierVat::fromOwner`): где ставки нет, она вендорская или прошлая по собственнику —
        // и черновики, их принимают первыми.
        $owners = Offer::query()->whereIn('state', [OfferState::Draft, OfferState::Gallery, OfferState::Open])
            ->where(fn ($q) => $q->whereNull('supplier_vat_source')->orWhereIn('supplier_vat_source', ['vendor', 'owner']))->orderBy('id')->pluck('id');
        foreach ($owners as $id) {
            $offer = Offer::with('vendor')->find($id);
            if (! ($found = SupplierVat::fromOwner($offer)) || ($offer->supplier_vat === $found['rate'] && $offer->supplier_vat_source === 'owner')) {
                continue;
            }
            $rows[] = [$offer->number, $offer->vendor?->name, $offer->supplier_vat === null ? '—' : Vat::label($offer->supplier_vat), Vat::label($found['rate']), 'собственник', $found['note'], ''];
            if ($apply) {
                SupplierVat::put($offer, $found['rate'], 'owner', null, null, note: $found['note']);
            }
        }
        // Ставки нет нигде — умолчание вендора (грузовым своё, `supplier_vat_heavy`): черновики, галерея, продажа. Идущие сделки —
        // только списком: схему денег на ходу не меняем.
        $deals = [];
        foreach (Offer::query()->whereNull('supplier_vat')->whereNotNull('vendor_id')->orderBy('id')->pluck('id') as $id) {
            $offer = Offer::with('vendor')->find($id);
            $rate = \App\Vendors\Vendor::supplierVat($offer->vendor_id, $offer->isHeavy());
            if ($rate === null) {
                continue;
            }
            $deal = Deal::where('offer_id', $offer->id)->active()->latest('id')->first();
            if ($deal) {
                $deals[] = [$offer->number, $offer->vendor?->name, $offer->title(), Vat::label($rate), $deal->schemeOf()->label()];

                continue;
            }
            if (! in_array($offer->state, [OfferState::Draft, OfferState::Gallery, OfferState::Open], true)) {
                continue;
            }
            $rows[] = [$offer->number, $offer->vendor?->name, '—', Vat::label($rate), 'вендор', Str::limit($offer->title(), 70), ''];
            if ($apply) {
                app(\App\Offers\Actions\UpdateOffer::class)($offer, ['supplier_vat' => $rate, 'supplier_vat_source' => 'vendor', 'supplier_vat_at' => now()], null, ['why' => 'НДС поставщика по вендору']);
            }
        }
        $stale = $this->stale($apply);
        $this->table(['№', 'Вендор', 'Было', 'Стало', 'Откуда', 'Кусок', 'Счёт за ТС'], $rows);
        if ($stale) {
            $this->line('Ставка из письма или документа, которую разбор больше не подтверждает, — не трогаю, проверить руками:');
            $this->table(['№', 'Вендор', 'Ставка', 'Откуда', 'Разбор сейчас'], $stale);
        }
        if ($held) {
            $this->line('Идущие сделки: НДС по письмам и документам другой — не трогаю, решать руками:');
            $this->table(['№', 'Вендор', 'Было', 'Стало', 'Откуда', 'Кусок', 'Счёт за ТС'], $held);
        }
        if ($deals) {
            $this->line('Идущие сделки без ставки — не трогаю, решать руками:');
            $this->table(['№', 'Вендор', 'ТС', 'По вендору', 'Схема'], $deals);
        }
        $this->info(count($rows).($apply ? ' записано' : ' найдено, ничего не записано (--apply — записать)'));

        return self::SUCCESS;
    }

    /**
     * Устаревшие ставки (21.12.2026, 567189/2026: «без НДС» встало из назначения платежа, а исправленный разбор его больше не видит):
     * ставка из письма или документа, которую тот же источник сейчас не даёт. Прогон обязателен после правки `SupplierVat`. С `--apply`
     * — строкой в «Историю» один раз; ставку не меняем: прежней не знаем, решает человек.
     *
     * @return list<array<int, string|int|null>>
     */
    private function stale(bool $apply): array
    {
        $out = [];
        $ids = Offer::query()->whereIn('supplier_vat_source', ['letter', 'document'])->whereIn('state', [OfferState::Draft, OfferState::Gallery, OfferState::Open, OfferState::Sold, OfferState::Garage])->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $offer = Offer::with('vendor')->find($id);
            $rate = (int) $offer->supplier_vat;
            if ($offer->supplier_vat_source === 'letter') {
                $m = $offer->supplier_vat_message_id ? Message::find($offer->supplier_vat_message_id) : null;
                $now = $m ? SupplierVat::fromLetter($m) : null;
                $what = 'письмо '.($offer->supplier_vat_at?->format('d.m') ?? '');
            } else {
                $docs = $offer->carRecord() ? SupplierVat::documents($offer->carRecord()) : [];
                $now = collect($docs)->contains(fn ($d) => $d['rate'] === $rate) ? $rate : ($docs[0]['rate'] ?? null);
                $what = 'документ '.($offer->supplier_vat_at?->format('d.m') ?? '');
            }
            if ($now === $rate) {
                continue;
            }
            $out[] = [$offer->number, $offer->vendor?->name, Vat::label($rate), $what, $now === null ? 'ставки нет' : Vat::label($now)];
            $text = 'НДС поставщика '.($rate ? Vat::label($rate) : 'без НДС').' по '.($offer->supplier_vat_source === 'letter' ? 'письму' : 'документу')
                .' больше не подтверждается, проверить';
            if ($apply && ! $offer->events()->where('type', \App\Offers\OfferEventType::Note)->where('payload->text', $text)->exists()) {
                $offer->log(\App\Offers\OfferEventType::Note, null, ['text' => $text]);
            }
        }

        return $out;
    }

    /** @return array{rate: int, at: \Illuminate\Support\Carbon, message_id: int, source: string, snippet: string, subject: string}|null */
    private function letter(Offer $offer): ?array
    {
        $threads = Thread::where('offer_id', $offer->id)->pluck('id');
        if ($threads->isEmpty()) {
            return null;
        }
        $letters = Message::whereIn('thread_id', $threads)->where('direction', Direction::In)
            ->where(fn ($q) => $q->where('text_body', 'ilike', '%НДС%')->orWhere('html_body', 'ilike', '%НДС%'))
            ->orderByDesc('date_at')->orderByDesc('id')->limit(20)->get();
        foreach ($letters as $m) {
            if (($rate = SupplierVat::fromLetter($m)) !== null) {
                return ['rate' => $rate, 'at' => $m->date_at ?? $m->created_at, 'message_id' => $m->id, 'source' => 'letter',
                    'snippet' => SupplierVat::quote($m->ownText(), $rate), 'subject' => (string) $m->subject];
            }
        }

        return null;
    }
}
