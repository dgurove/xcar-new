<?php

namespace App\Billing\Registry;

use App\Mail\Account;
use App\Mail\Actions\StoreOutboxFile;
use App\Mail\Composer;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Реестр за день — письмом бухгалтеру (`xcar.registry.to`) с ящика CRM (`xcar.registry.account`, deal@), как письмо
 * ЮKassa: сводка в тексте, файл xlsx вложением, без подписи. Письмо встаёт в почту CRM — видно, что и когда ушло.
 */
final class SendRegistry
{
    public function __construct(private Composer $composer, private StoreOutboxFile $outbox) {}

    /** @param list<string>|null $to */
    public function __invoke(DailyRegistry $registry, ?array $to = null): void
    {
        $to ??= array_values(array_filter(array_map('trim', explode(',', (string) config('xcar.registry.to')))));
        $account = Account::sending()->where('email', config('xcar.registry.account'))->first();
        if (! $account || ! $to) {
            throw new RuntimeException('Реестр: нет ящика '.config('xcar.registry.account').' или адресов бухгалтера');
        }
        $file = $this->outbox->put($registry->filename(), $registry->xlsx());
        $message = DB::transaction(fn () => $this->composer->create($account, [
            'to' => implode(', ', $to),
            'subject' => 'Реестр платежей и возвратов за '.$registry->day->format('d.m.Y').', ООО «ПРАЙМ»',
            'body' => view('emails.registry', ['registry' => $registry])->render(),
            'files' => [$file],
            'signature' => false,
        ], null, null, dispatch: false));
        $this->composer->dispatch($message);
    }
}
