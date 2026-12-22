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
     * Revisa las llaves pegadas y dice de quién es la cuenta. Con `$checkMerchant` (al conectar) también revisa que todas
     * las llaves sean del mismo comercio cuando la pasarela pide varias (Wompi); `ConfirmPaymentKeys` solo revisa que la
     * pasarela las acepte.
     *
     * @param  array<string, string>  $credentials
     *
     * @throws PaymentGatewayException
     */
    public function verify(array $credentials, bool $checkMerchant = true): VerifiedAccount;

    /**
     * Crea el enlace de pago en la pasarela. El de una cita (`booking_id`, 0.79.0) no ofrece efectivo donde se puede quitar:
     * tarda más que la hora apartada.
     *
     * @param  string|null  $returnUrl  a dónde vuelve la persona al terminar (0.79.0). Lo que traiga esa dirección no prueba nada: el pago siempre se consulta
     * @return array{external_id: string, url: string}
     *
     * @throws PaymentGatewayException
     */
    public function createLink(PaymentAccount $account, PaymentLink $link, string $notifyUrl, ?string $returnUrl = null): array;

    /**
     * Si el aviso trae la firma de la pasarela (0.67.0, auditoría C5): Wompi con el secreto de eventos; Mercado Pago con
     * la clave secreta de webhooks (`x-signature`) si el negocio la pegó, y sin ella cualquiera pasa (el pago igual se
     * consulta otra vez). Lo que no pasa cuenta por red y no gasta la llave del negocio.
     */
    public function authentic(PaymentAccount $account, Request $request): bool;

    /**
     * El pago de un aviso, consultado otra vez con la llave del negocio (null si el aviso no es de un pago, la firma no
     * sirve o la pasarela no lo encuentra). Un aviso firmado cuyo pago no se puede consultar es `lookup_failed`: hay que
     * pedirle a la pasarela que lo repita.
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
     * Todos los pagos aprobados de un enlace (Mercado Pago deja pagar una compra con dos medios de pago: cada parte es un
     * pago con la misma `external_reference`). Sirve para sumar las partes y para saber si un enlace sigue pagado después
     * de una devolución.
     *
     * @return list<GatewayPayment>
     *
     * @throws PaymentGatewayException
     */
    public function approvedPayments(PaymentAccount $account, PaymentLink $link): array;

    /**
     * Si el enlace tiene un pago en proceso (0.79.0), como un PSE que el banco no ha terminado: la hora apartada se guarda un
     * poco más.
     *
     * @throws PaymentGatewayException
     */
    public function processing(PaymentAccount $account, PaymentLink $link): bool;

    /**
     * Desactiva el enlace en la pasarela para que ya no se pueda pagar.
     *
     * @throws PaymentGatewayException
     */
    public function cancel(PaymentAccount $account, PaymentLink $link): void;
}
