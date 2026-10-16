<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\PaymentGatewayUnavailableException;
use App\Exceptions\PaymentReversalException;
use App\Services\Billing\PaymentReversalService;
use Illuminate\Console\Command;

class RefundPaymentCommand extends Command
{
    protected $signature = 'billing:refund
        {document : CNPJ da clínica, com ou sem máscara}
        {--checkout= : Checkout (bill_) do pagamento; sem ele, o último pagamento de período da assinatura vigente (a diferença avulsa de upgrade fica de fora). Pagamento de assinatura já substituída ou de diferença de upgrade só é marcado}';

    protected $description = 'Registra o reembolso de um pagamento de assinatura feito no painel do gateway: cancela a assinatura no gateway e encerra o período pago (a clínica fica cancelada)';

    public function handle(PaymentReversalService $reversals): int
    {
        $checkout = $this->option('checkout');

        try {
            $result = $reversals->refund($this->argument('document'), is_string($checkout) && $checkout !== '' ? $checkout : null);
        } catch (PaymentReversalException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } catch (PaymentGatewayUnavailableException $e) {
            $this->components->error('Nada foi registrado, rode de novo. '.$e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            $result->currentSubscriptionReversed
                ? 'Reembolso do pagamento do checkout %s registrado: período pago encerrado e assinatura cancelada no gateway.'
                : 'Reembolso do pagamento do checkout %s registrado só no pagamento: ele não é cobrança do período vigente (assinatura já substituída ou diferença avulsa de upgrade), e a assinatura continua como estava (operador alertado).',
            $result->payment->gateway_checkout_id,
        ));

        return self::SUCCESS;
    }
}
