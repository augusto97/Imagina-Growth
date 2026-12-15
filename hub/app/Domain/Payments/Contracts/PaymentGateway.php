<?php

declare(strict_types=1);

namespace App\Domain\Payments\Contracts;

use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Data\VerifiedAccount;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use Illuminate\Http\Request;

/**
 * Una pasarela de pago con las llaves del propio negocio (0.51.0): Mercado Pago o Wompi. Todas las llamadas salen con un
 * tiempo máximo corto y las fallas se vuelven `PaymentGatewayException` con un motivo que se puede mostrar.
 */
interface PaymentGateway
{
    /**
     * Revisa las llaves pegadas y dice de quién es la cuenta.
     *
     * @param  array<string, string>  $credentials
     *
     * @throws PaymentGatewayException
     */
    public function verify(array $credentials): VerifiedAccount;

    /**
     * Crea el enlace de pago en la pasarela.
     *
     * @return array{external_id: string, url: string}
     *
     * @throws PaymentGatewayException
     */
    public function createLink(PaymentAccount $account, PaymentLink $link, string $notifyUrl): array;

    /**
     * El pago de un aviso, consultado otra vez con la llave del negocio (null si el aviso no es de un pago, la firma no
     * sirve o la pasarela no lo encuentra).
     *
     * @throws PaymentGatewayException
     */
    public function fromWebhook(PaymentAccount $account, Request $request): ?GatewayPayment;

    /**
     * El pago aprobado de un enlace, buscado en la pasarela (cuando el aviso no llegó). Null si aún no lo pagan.
     *
     * @throws PaymentGatewayException
     */
    public function find(PaymentAccount $account, PaymentLink $link): ?GatewayPayment;

    /**
     * Desactiva el enlace en la pasarela (si la pasarela lo permite; si no, no hace nada).
     *
     * @throws PaymentGatewayException
     */
    public function cancel(PaymentAccount $account, PaymentLink $link): void;
}
