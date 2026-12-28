<?php

namespace App\Offers\Actions;

use App\Mail\Scope;
use App\Mail\Template;
use App\Offers\ExtraRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Новый вариант доп. запроса прямо из шторки «Доп. запрос» окна письма (15.12.2026, владелец: начальнику «влом в кабинет идти»,
 * «он гуманитарий, сложный интерфейс не надо»; добавляют все, кто пишет письма CRM). Пишут одно — что попросить; название строки
 * собирается само (`ExtraRequest::nameOf`), встаёт последним. Такая фраза уже есть — она и возвращается, дубля нет.
 */
final class AddExtraRequest
{
    public function __invoke(string $raw): Template
    {
        $phrase = ExtraRequest::tidy($raw);
        if ($phrase === '') {
            throw ValidationException::withMessages(['phrase' => 'Нужно написать, что попросить']);
        }
        if (mb_strlen($phrase) > 300) {
            throw ValidationException::withMessages(['phrase' => 'Слишком длинно, до 300 знаков']);
        }

        return DB::transaction(function () use ($phrase) {
            // Двое добавили одно и то же одновременно — второй получит первый вариант.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['extra-request-add']);
            $key = fn (string $s) => mb_strtolower(str_replace('ё', 'е', ExtraRequest::tidy($s)));
            $same = Template::requests()->get()->first(fn (Template $t) => $key((string) $t->body) === $key($phrase) || $key((string) $t->name) === $key($phrase));

            return $same ?? Template::create([
                'name' => ExtraRequest::nameOf($phrase), 'body' => $phrase, 'kind' => Template::REQUEST, 'scope' => Scope::Offers,
                'subject' => null, 'intent' => null, 'attach' => null, 'choices' => null, 'interest' => 'list',
                'position' => (int) Template::requests()->max('position') + 1,
            ]);
        });
    }
}
