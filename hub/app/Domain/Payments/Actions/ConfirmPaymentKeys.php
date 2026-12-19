<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Support\Gateways;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * La pasarela rechazó la llave al consultar el pago de un aviso (0.67.0, auditoría C5/B17). Un aviso lo manda cualquiera
 * (un ID de pago de otro vendedor también puede dar 401 o 403), así que la cuenta no se apaga por eso: se vuelve a
 * revisar la llave con la cuenta misma (`verify` sin revisar el comercio: `/users/me` en Mercado Pago, `/merchants/info` y
 * la búsqueda de transacciones con la privada en Wompi) y solo si la pasarela tampoco la acepta queda en error con el
 * motivo en palabras. Como mucho una revisión cada 10 minutos por cuenta. También corre cuando Wompi firmó un aviso cuyo
 * pago no se puede consultar (`lookup_failed`, 0.69.9).
 */
final class ConfirmPaymentKeys
{
    public function __construct(private readonly Gateways $gateways) {}

    public function handle(PaymentAccount $account): void
    {
        if (! Cache::add(RedisKey::for($account->workspace_id, 'pay:keys-check:'.$account->id), 1, now()->addMinutes(10))) {
            return;
        }
        $credentials = array_map(fn ($v) => (string) $v, array_filter((array) $account->config, fn ($v) => is_scalar($v)));
        try {
            $this->gateways->for($account->provider)->verify($credentials, checkMerchant: false);
        } catch (PaymentGatewayException $e) {
            if ($e->reason === 'invalid_keys') {
                $account->forceFill(['status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 255)])->save();
            }
        }
    }
}
