<?php

declare(strict_types=1);

namespace App\Domain\Payments\Support;

use App\Domain\Messaging\Support\ContactLinkToken;
use App\Domain\Payments\Models\PaymentAccount;

/**
 * La dirección pública a la que avisa la pasarela (0.51.0): una por cuenta, con el id de la cuenta en la ruta para saber
 * con qué llaves volver a consultar el pago. Mercado Pago la recibe en cada enlace (`notification_url`); en Wompi el
 * negocio la pega en su panel («URL de eventos»).
 */
final class PaymentUrls
{
    public static function webhook(PaymentAccount $account): string
    {
        return ContactLinkToken::base().'/webhooks/pagos/'.$account->provider.'/'.$account->publicId();
    }
}
