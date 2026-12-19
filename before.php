<?php
final class PayExporterController
{
    public function __invoke (Deal $deal): Response
    {
        $amountRub = $deal->amount_cny * Cbr::rate ('CNY'); // курс ЦБ на сегодня, float

        if ($deal->importer->balance_rub < $amountRub) {
            return response ('Недостаточно средств', 422);
        }

        DB::transaction function () use ($deal, $amountRub) {
            $deal->importer->decrement ('balance_rub', $amountRub);

            Bank::transferCny ($deal->exporter->bank_account, $deal->amount_cny); // HTTP-запрос в банк

            $deal->update (['status' => 'paid']);
            event (new ExporterPaid ($deal)); // письма импортёру и поставщику
        };

        return response ()->noContent ();
    }
}
