<?php

namespace App\Billing\Documents;

use App\Billing\Invoice;
use App\Support\Pdf;

/**
 * Акт об оказании услуг подбора к оплаченному счёту-договору (27.12.2026, `Invoice::hasFeeAct`): номер — номер счёта, дата — день
 * оплаты. Рисуется при каждом открытии, как сам счёт (`InvoicePdf`).
 */
final class FeeActPdf
{
    public function render(Invoice $invoice): string
    {
        $invoice->loadMissing(['party', 'charges', 'deal.offer']);

        return Pdf::render('billing.docs.fee-act', ['invoice' => $invoice, 'self' => $invoice->seller->party()]);
    }

    public static function fileName(Invoice $invoice): string
    {
        return 'Акт '.$invoice->fileNo().'.pdf';
    }

    public function response(Invoice $invoice)
    {
        return InvoicePdf::inline($this->render($invoice), self::fileName($invoice));
    }
}
