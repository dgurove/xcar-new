<?php

namespace App\Offers\Console;

use App\Cars\Car;
use App\Mail\Direction;
use App\Mail\Message;
use App\Offers\Deal;
use App\Offers\ManagerView;
use App\Offers\SupplierPhones;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Реестр номеров поставщиков по всем письмам (03.12.2026, `Offers\SupplierPhones`): подписи, номера у адреса поставщика и повторы
 * по разным машинам. Без `--apply` — отчёт: сколько номеров по поставщикам, в каких машинах они стоят контактом владельца и **каким
 * менеджерам уже ушли** (контакт показан, пункт показа, сообщение в чате сделки). С `--apply` — реестр и `letter_phones`
 * записываются, машины чистятся (`SupplierPhones::add` → `purge`). Показы и сообщения чата не трогает — только называет.
 */
class SupplierPhonesCommand extends Command
{
    protected $signature = 'offers:supplier-phones {--apply} {--details : номера и машины строками}';

    protected $description = 'Номера сотрудников поставщиков из писем: реестр, отчёт об утёкших менеджерам';

    public function handle(): int
    {
        $found = [];      // номер → [vendor, source, message]
        $sightings = [];  // номер → [car_id => message_id]
        $rows = [];       // letter_phones
        $n = 0;
        Message::query()->where('direction', Direction::In)->whereNotNull('thread_id')->with(['account', 'thread.offer', 'thread.vehicle'])
            ->chunkById(300, function ($messages) use (&$found, &$sightings, &$rows, &$n) {
                foreach ($messages as $m) {
                    $n++;
                    if (! $m->isFromVendor() || $m->isAutomatic()) {
                        continue;
                    }
                    $car = $m->thread?->offer?->car_id ?? $m->thread?->vehicle?->car_id;
                    $vendor = $m->thread?->offer?->vendor_id ?? $m->thread?->vehicle?->vendor_id;
                    $signed = SupplierPhones::ofLetter($m);
                    foreach ($signed as $p) {
                        $found[$p] ??= ['vendor' => $vendor, 'source' => SupplierPhones::SIGNATURE, 'message' => $m->id, 'from' => $m->from_email];
                    }
                    foreach (SupplierPhones::ownWords($m, $signed) as $p) {
                        $rows[] = ['message_id' => $m->id, 'phone' => $p, 'car_id' => $car];
                        $car && $sightings[$p][$car] = ['vendor' => $vendor, 'message' => $m->id, 'from' => $m->from_email];
                    }
                }
                $this->output->write("\r  писем: {$n}");
            });
        $this->newLine();
        foreach ($sightings as $p => $cars) {
            if (count($cars) >= SupplierPhones::REPEAT_CARS && ! isset($found[$p])) {
                $first = reset($cars);
                $found[$p] = ['source' => SupplierPhones::REPEAT] + $first;
            }
        }
        $staff = \App\Users\User::staffContacts()['phones'];
        $found = array_diff_key($found, array_flip($staff));
        $known = SupplierPhones::all();
        $phones = array_unique([...array_keys($found), ...array_keys($known)]);
        $vendors = DB::table('vendors')->pluck('name', 'id');

        $this->info('Номеров поставщиков: '.count($phones).' (из писем новых '.count(array_diff_key($found, $known)).', уже известных '.count($known).')');
        foreach (collect($found)->groupBy(fn ($f) => $vendors->get((int) $f['vendor']) ?? 'поставщик не известен')->sortByDesc(fn ($g) => $g->count()) as $name => $g) {
            $this->line("  {$name}: ".$g->count().' ('.$g->countBy('source')->map(fn ($c, $s) => (SupplierPhones::SOURCES[$s] ?? $s).' '.$c)->implode(', ').')');
        }

        // Машины, где такой номер стоит контактом владельца, и кому из менеджеров он ушёл.
        $cars = [];
        foreach ($phones as $p) {
            foreach (SupplierPhones::cars($p) as $car) {
                $cars[$car->id]['car'] = $car;
                $cars[$car->id]['phones'][] = $p;
            }
        }
        $leaks = [];
        foreach ($cars as $id => $c) {
            foreach (Deal::query()->whereHas('offer', fn ($q) => $q->where('car_id', $id))->with(['buyer', 'offer'])->get() as $deal) {
                if ($deal->buyer && ManagerView::sees($deal, ManagerView::CONTACT)) {
                    $leaks[] = [$deal, $c['phones'], 'контакт показан '.$deal->manager_sees[ManagerView::CONTACT]];
                }
            }
        }
        // Показы менеджеру и сообщения в чатах с менеджерами с этими номерами — где бы ни стояли.
        $match = fn (?string $text) => array_values(array_filter($phones, fn ($p) => in_array(substr($p, 1), array_map(fn ($x) => substr((string) Phone::normalize($x), 1), \App\Mail\Extraction\Patterns::phones((string) $text)), true)));
        foreach (DB::table('deal_disclosures')->orderBy('id')->get(['id', 'deal_id', 'items', 'created_at']) as $d) {
            $hit = $match(collect(json_decode((string) $d->items, true))->where('kind', '!=', 'file')->pluck('value')->implode("\n"));
            if ($hit && ($deal = Deal::with(['buyer', 'offer'])->find($d->deal_id))) {
                $leaks[] = [$deal, $hit, 'показ '.substr((string) $d->created_at, 0, 16)];
            }
        }
        $chatHits = 0;
        DB::table('chat_messages as m')->join('chats as c', 'c.id', '=', 'm.chat_id')->whereNotNull('m.text')->where('m.author_kind', 'staff')
            ->select('m.id', 'm.text', 'm.created_at', 'c.offer_id', 'c.user_id')->orderBy('m.id')
            ->chunk(2000, function ($msgs) use ($match, &$leaks, &$chatHits) {
                foreach ($msgs as $msg) {
                    if (! preg_match('/\d{3}/', (string) $msg->text) || ! ($hit = $match($msg->text))) {
                        continue;
                    }
                    $chatHits++;
                    $deal = $msg->offer_id ? Deal::with(['buyer', 'offer'])->where('offer_id', $msg->offer_id)->where('buyer_id', $msg->user_id)->latest('id')->first() : null;
                    $deal && $leaks[] = [$deal, $hit, 'сообщение в чате '.substr((string) $msg->created_at, 0, 16)];
                }
            });

        $this->info('Машин с таким номером в контактах владельца: '.count($cars));
        $byDeal = collect($leaks)->groupBy(fn ($l) => $l[0]->id);
        $this->info('Сделок, где номер уже ушёл менеджеру: '.$byDeal->count().' (сообщений чата: '.$chatHits.')');
        foreach ($byDeal as $list) {
            $deal = $list[0][0];
            $nums = collect($list)->flatMap(fn ($l) => $l[1])->unique()->map(fn ($p) => Phone::format($p).' '.($vendors->get((int) ($found[$p]['vendor'] ?? 0)) ?? ($known[$p] ?? '')))->implode('; ');
            $this->line("  сделка {$deal->id}, {$deal->offer?->claim_ref} {$deal->offer?->title()}, менеджер {$deal->buyer?->name}: {$nums}; "
                .collect($list)->pluck(2)->unique()->implode(', '));
        }
        if ($this->option('details')) {
            foreach ($found as $p => $f) {
                $this->line('  '.Phone::format($p).' — '.($vendors->get((int) $f['vendor']) ?? '?').', '.SupplierPhones::SOURCES[$f['source']].', письмо '.$f['message'].' от '.$f['from']);
            }
        }

        if (! $this->option('apply')) {
            $this->comment('Без --apply ничего не записано');

            return self::SUCCESS;
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('letter_phones')->insertOrIgnore($chunk);
        }
        $added = 0;
        foreach ($found as $p => $f) {
            $added += (int) SupplierPhones::add($p, $f['vendor'], $f['source'], Message::find($f['message']));
        }
        // Номера, что и так известны (контакты вендоров, филиалы, b2b), — из машин тоже.
        $purged = 0;
        foreach (array_keys($known) as $p) {
            $purged += SupplierPhones::purge($p);
        }
        $this->info("Записано в реестр: {$added}, почищено машин по известным номерам: {$purged}");

        return self::SUCCESS;
    }
}
