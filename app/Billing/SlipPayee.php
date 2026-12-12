<?php

namespace App\Billing;

use App\Mail\Extraction\AttachmentText;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Кому ушли деньги по чеку заявки (12.12.2026, владелец по ГАЗ 2824NE 8192/046/06667/26: покупатель оплатил счёт Альфы, чек Сбера —
 * «Получатель АО "АльфаСтрахование", ИНН 7713056834», а его приложили оплатой нашего счёта Р.О.С., и «Поступила» никто не перепроверил).
 * Читаем только текстовый слой PDF (чеки банков из приложений), без OCR: фото чека — молча. Получатель с ИНН не продавца счёта —
 * серой строкой у «Поступила» (`billing_payments.payee_alert`, `x-deal.claim-acts`; это бывает и нормой — владелец: «зачем орать
 * красным»), ИНН — `payee_inn`; ИНН поставщика машины — ещё и «Это оплата поставщику» (`SwapPaymentProof::toSupplier`).
 */
final class SlipPayee
{
    /**
     * Получатель из текста чека: «Получатель АО … ИНН 7713056834» (Сбер), «ИНН получателя 9704056013 Наименование получателя ООО Р.О.С.» (ВТБ).
     *
     * @return array{name: ?string, inn: ?string}|null
     */
    public static function of(string $text): ?array
    {
        $t = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $inn = preg_match('/ИНН\s+получател\w*\s*:?\s*(\d{10}|\d{12})(?!\d)/ui', $t, $m) ? $m[1] : null;
        $name = preg_match('/Наименование\s+получател\w*\s*:?\s*([^\n]{2,120})/ui', $t, $m) ? trim($m[1]) : null;
        // «Получатель» отдельным словом (не «Банк получателя», не «Счёт получателя»): имя — следом, ИНН — ближайший после.
        if (preg_match('/(?<![\p{L}])Получатель(?:\s+платежа)?\s*:?\s*\n?\s*([^\n]{2,120})/u', $t, $m, PREG_OFFSET_CAPTURE)) {
            $name ??= trim($m[1][0]);
            if (! $inn && preg_match('/ИНН\D{0,40}?(\d{10}|\d{12})(?!\d)/u', substr($t, $m[1][1], 300), $i)) {
                $inn = $i[1];
            }
        }
        if ($name !== null) {
            $name = trim((string) preg_replace('/\s+(ИНН|КПП|БИК)\b.*$/u', '', $name), " \"'«»");
        }

        return $inn || $name ? ['name' => $name ?: null, 'inn' => $inn] : null;
    }

    /**
     * Деньги по чеку ушли именно поставщику машины (ИНН его карточки, `vendors.party_id`): только тогда «Это оплата поставщику» переводит
     * сделку напрямую. Получатель кто-то третий — красная строка остаётся, а схему не трогаем.
     */
    public static function toVendor(Payment $payment, \App\Offers\Deal $deal): bool
    {
        $inn = (string) ($deal->offer?->vendor?->party?->inn ?? '');

        return $inn !== '' && $payment->payee_inn === $inn;
    }

    /** Отметить заявку, если по чеку деньги ушли не продавцу счёта; иначе снять отметку. */
    public static function mark(Payment $payment): void
    {
        try {
            $slip = $payment->slip();
            $seller = $payment->invoice?->seller;
            $text = $slip && is_file($slip->getPath()) ? AttachmentText::of($slip->getPath(), $slip->file_name, $slip->mime_type) : null;
            $payee = $text && AttachmentText::readable($text) ? self::of($text) : null;
            $ours = (string) ($seller?->config()['inn'] ?? '');
            // Словами — кому ушло, серой строкой, без «не Р.О.С.» и ИНН (12.12.2026, владелец: «зачем такие скримеры»); ИНН — отдельно,
            // по нему «Это оплата поставщику» (`toVendor`).
            $other = $payee && $payee['inn'] && $ours !== '' && $payee['inn'] !== $ours;
            $alert = $other ? 'Получатель по чеку '.($payee['name'] ?? 'с ИНН '.$payee['inn']) : null;
            if ($payment->payee_alert !== $alert || $payment->payee_inn !== ($other ? $payee['inn'] : null)) {
                $payment->forceFill(['payee_alert' => $alert, 'payee_inn' => $other ? $payee['inn'] : null])->saveQuietly();
            }
        } catch (Throwable $e) {
            Log::warning('Получатель по чеку не прочитан', ['payment' => $payment->id, 'error' => $e->getMessage()]);
        }
    }
}
