<?php

namespace App\Mail;

/**
 * Почему письмо не ушло — словами везде, где его видит человек: над кнопкой «Отправить» (`compose_send_controller`,
 * 15.11.2026), в письме, у отчёта парковки, в шаге сделки и уведомлении (23.12.2026: у отчёта стоял ответ mail.ru по-английски):
 * ответ почтового сервера («Expected response code 250 but got 550 …») начальнику ничего не говорит. Частые случаи — фразой, своё по-русски
 * (прервалась на выкладке) — как есть, остальное — общей фразой; ответ сервера целиком остаётся в `send_error`.
 */
final class SendError
{
    public static function words(?string $error): ?string
    {
        if ($error === null || trim($error) === '') {
            return null;
        }
        $line = trim((string) strtok($error, "\n"));

        return match (true) {
            // Первым: «450 mailbox unavailable» — это «позже», а не «адреса нет».
            (bool) preg_match('/got code "4\d\d"/', $line) => 'Почтовый сервер временно не принимает письма, можно повторить',
            (bool) preg_match('/\b(550|551|553)\b|mailbox (unavailable|not found)|user unknown|no such user/i', $line) => 'Адрес получателя не существует или закрыт, нужно проверить «Кому»',
            (bool) preg_match('/\b552\b|too large|size limit/i', $line) => 'Письмо слишком большое, нужно убрать часть вложений',
            (bool) preg_match('/\b535\b|authenticat|password/i', $line) => 'Почта не приняла пароль ящика, нужно написать владельцу',
            (bool) preg_match('/timed? ?out|connection (refused|could not)|unable to connect|getaddrinfo/i', $line) => 'Нет связи с почтовым сервером, можно повторить',
            (bool) preg_match('/прервалась/u', $line) => $line,
            (bool) preg_match('/\p{Cyrillic}/u', $line) => mb_substr($line, 0, 200),
            default => 'Почтовый сервер не принял письмо, можно повторить',
        };
    }
}
