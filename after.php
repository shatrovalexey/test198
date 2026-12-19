<?php
Декларация.
Проблемы в начальном коде:
* накапливающаяся мелкая неточность при операции с двумя float;
* возможность двойной оплаты по одной сделке;
* вероятность различий статуса проведения оплаты внутри и снаружи.

Суммы стоит хранить и считать в копейках или центах, в общем, в целых числах.
Нет проверки статуса сделки.
Для параллельных задач, есть вероятность двойного проведения оплаты. Нужен ключ уникальности операции транзакции банка. Например по коду сделки.

https://github.com/shatrovalexey/
use Illuminate\Support\Facades\DB;

final class PayExporterController
{
    public function __invoke(Deal $deal): Response
    {
        // суммы в int или deimal
        $amountCny = $deal->amount_cny_cents; // int
        $rate      = Cbr::rate('CNY'); // decimal(10,2)
        $amountRub = $amountCny * $rate;

        // проверка существования непроведённой сделки
        if (
            !Deal::whereKey($deal->id)
                ->where('status', 'unpaid')
                ->update(['status' => 'processing'])
        ) {
            return response('Сделка уже в обработке', 409);
        }

        try {
            $payment = DB::transaction(function () use ($deal, $amountRub, $amountCny) {
                // блокировка для параллельного варианта проверки баланса
                $importer = Importer::whereKey($deal->importer_id)
                    ->lockForUpdate()
                    ->first();

                if ($importer->balance_rub < $amountRub) {
                    throw new InsufficientFunds();
                }

                $payment = PaymentIntent::create([
                    'deal_id' => $deal->id,
                    'amount_rub' => $amountRub,
                    'amount_cny' => $amountCny,
                    'idempotency_key' => "pay-deal-{$deal->id}",
                    'status' => 'pending',
                ]);

                $importer->decrement('balance_rub', $amountRub);

                return $payment;
            });
        } catch (InsufficientFunds) {
            $deal->update(['status' => 'unpaid']);

            return response('Недостаточно средств', 422);
        }

        try {
            Bank::transferCny(
                $deal->exporter->bank_account,
                $deal->amount_cny,
                idempotencyKey: $payment->idempotency_key
            );
        } catch (BankException $e) {
            Log::warning('bank transfer failed, will retry', [
                'payment_id' => $payment->id,
                'error'      => $e->getMessage(),
            ]);
            return response('Платёж в обработке', 202);
        }

        // транзакция снаружи прошла успешно, провести усебя
        $payment->markAsCompleted();
        $deal->update(['status' => 'paid']);

        // если здесь будет что-то не в порядке, то сделка уже проведена с обеих сторон
        event(new ExporterPaid($deal));

        return response()->noContent();
    }
}
