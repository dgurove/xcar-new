<?php

namespace App\Park\Console;

use App\Mail\Account;
use App\Mail\Candidate;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\Thread;
use App\Park\City;
use App\Park\CityGuess;
use App\Park\Vehicle;
use App\Park\VehicleState;
use Illuminate\Console\Command;

/**
 * Признаки города по прошлым письмам парковки (21.12.2026, `City::marks`): ветке — `mark_city_id`, живой ТС без парковки и
 * решения человека и открытой цепочке — город заново (`CityGuess`). Без `--apply` только показывает, что изменится.
 */
class CityMarksCommand extends Command
{
    protected $signature = 'park:city-marks {--apply : записать, а не только показать}';

    protected $description = 'Признаки города в письмах парковки: ветки, ТС и цепочки';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        City::unscoped(function () use ($apply) {
            $accounts = Account::where('scope', Scope::Park)->pluck('id');
            $marked = 0;
            $seen = [];
            Message::whereIn('account_id', $accounts)->whereNotNull('thread_id')
                ->whereIn('thread_id', Thread::whereNull('mark_city_id')->select('id'))
                ->with('attachments')->orderBy('id')
                ->chunkById(300, function ($messages) use ($apply, &$marked, &$seen) {
                    foreach ($messages as $m) {
                        if (isset($seen[$m->thread_id]) || ! ($marks = City::marksOf($m))) {
                            continue;
                        }
                        $seen[$m->thread_id] = true;
                        $marked++;
                        $t = Thread::find($m->thread_id);
                        $this->line("ветка {$t->id} «".mb_substr((string) $t->subject, 0, 70).'» → '.City::name($marks[0]));
                        $apply && $t->forceFill(['mark_city_id' => $marks[0]])->saveQuietly();
                    }
                });

            $vehicles = 0;
            Vehicle::whereIn('state', [VehicleState::Expected->value, VehicleState::Stored->value])->whereNull('yard_id')
                ->where(fn ($q) => $q->whereNull('city_source')->orWhereNotIn('city_source', CityGuess::FIRM))
                ->get()->each(function (Vehicle $v) use ($apply, &$vehicles) {
                    [$city, $source] = CityGuess::vehicle($v);
                    if ($city === ($v->city_id === null ? null : (int) $v->city_id) && $source === $v->city_source) {
                        return;
                    }
                    $vehicles++;
                    $this->line("ТС {$v->id}: ".(City::name($v->city_id) ?? 'не уверены')." ({$v->city_source}) → ".(City::name($city) ?? 'не уверены')." ({$source})");
                    $apply && $v->recity();
                });

            $chains = 0;
            Candidate::where('scope', Scope::Park)->whereNull('vehicle_id')->whereNull('closed_at')
                ->where(fn ($q) => $q->whereNull('city_source')->orWhere('city_source', '!=', CityGuess::MANUAL))
                ->with('messages.attachments')->get()->each(function (Candidate $c) use ($apply, &$chains) {
                    [$city, $source] = CityGuess::letters($c->messages, $c->vendor_id);
                    if ($city === ($c->city_id === null ? null : (int) $c->city_id) && $source === $c->city_source) {
                        return;
                    }
                    $chains++;
                    $this->line("цепочка {$c->id}: ".(City::name($c->city_id) ?? 'не уверены')." ({$c->city_source}) → ".(City::name($city) ?? 'не уверены')." ({$source})");
                    $apply && $c->forceFill(['city_id' => $city, 'city_source' => $source])->saveQuietly();
                });

            $this->info(($apply ? 'записано' : 'изменится').": веток {$marked}, ТС {$vehicles}, цепочек {$chains}".($apply ? '' : '; с --apply запишет'));
        });

        return self::SUCCESS;
    }
}
