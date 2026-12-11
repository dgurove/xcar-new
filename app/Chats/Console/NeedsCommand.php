<?php

namespace App\Chats\Console;

use App\Billing\InvoiceState;
use App\Chats\Chat;
use App\Chats\Message;
use App\Chats\Needs;
use App\Offers\Deal;
use App\Offers\Originals;
use Illuminate\Console\Command;

/**
 * Прежние напоминания менеджеру (до `Chats\Needs`, 11.12.2026) — помечаются, что просят, по своему тексту; уже сделанные —
 * закрываются тихо: ответов задним числом не пишем (массовая отправка будит людей). Список — владельцу.
 */
final class NeedsCommand extends Command
{
    protected $signature = 'chats:needs {--apply : записать}';

    protected $description = 'Прежние напоминания менеджеру в чате: что просят и сделано ли';

    /** Начало текста напоминания → вид просьбы. */
    private const TEXTS = [
        'Поставщик просит реквизиты для счёта' => Needs::BUYER,
        'Для счёта и договора нужно заполнить покупателя' => Needs::BUYER,
        'Нужно фото подписанного договора' => Needs::SIGNED,
        'Нужны оригиналы документов' => Needs::ORIGINALS,
        'Документ об оплате' => Needs::SLIP,
        'Файл «' => Needs::FILE,
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rows = Message::whereNull('ask')->whereNull('author_id')->whereNull('requirement_id')->whereNull('deleted_at')
            ->where('created_at', '>=', now()->subMonths(3))->orderBy('id')->get();
        $done = $open = 0;
        foreach ($rows as $m) {
            $kind = $this->kind((string) $m->text);
            if (! $kind) {
                continue;
            }
            $chat = Chat::find($m->chat_id);
            if (! $chat?->offer_id || ! $chat->user_id || $chat->manager_id) {
                continue;
            }
            $deal = Deal::where('offer_id', $chat->offer_id)->where('buyer_id', $chat->user_id)->latest('id')->first();
            if (! $deal) {
                continue;
            }
            $settled = ! $deal->isActive() || $this->settled($deal, $kind);
            $settled ? $done++ : $open++;
            $this->line(($settled ? 'сделано  ' : 'открыто  ').$m->created_at->format('d.m H:i').'  '.$kind.'  '.($deal->offer?->title() ?? '').'  '.mb_substr((string) $m->text, 0, 70));
            if ($apply) {
                $m->forceFill(['ask' => $kind] + ($settled ? ['need_done_at' => now()] : []))->saveQuietly();
            }
        }
        $this->info("Сделано: {$done}, открыто: {$open}".($apply ? ' — записано' : ' — без --apply ничего не записано'));

        return self::SUCCESS;
    }

    private function kind(string $text): ?string
    {
        foreach (self::TEXTS as $start => $kind) {
            if (str_starts_with($text, $start)) {
                return $kind === Needs::FILE && str_contains($text, 'подписанный договор') ? Needs::SIGNED
                    : ($kind === Needs::SLIP && ! str_contains($text, 'не подошёл') ? null : $kind);
            }
        }

        return str_contains($text, 'Просим оплатить') ? Needs::PAY : null;
    }

    private function settled(Deal $deal, string $kind): bool
    {
        return match ($kind) {
            Needs::BUYER => $deal->contract?->buyer !== null && $deal->buyerGap() === null,
            Needs::SIGNED => $deal->contractSigned() || $deal->getMedia('signed_contract')->isNotEmpty(),
            Needs::PAY => ! $deal->issuedInvoices()->where('state', InvoiceState::Issued)->exists(),
            Needs::ORIGINALS => ! Originals::managerOwes($deal),
            Needs::FILE => $deal->openRequirement()->doesntExist(),
            default => false,
        };
    }
}
