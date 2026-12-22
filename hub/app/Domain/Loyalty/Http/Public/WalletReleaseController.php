<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Http\Public;

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Loyalty\Actions\RedeemWallet;
use App\Domain\Loyalty\Actions\ReleaseWalletHolds;
use App\Domain\Loyalty\Actions\WalletCoupons;
use App\Domain\Loyalty\Jobs\ReleaseWalletCoupon;
use App\Domain\Sites\Models\Site;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * `POST /v1/s/wallet/release` (0.78.0, api-connector.md §5.5): la tienda no pudo aplicar el cupón de saldo que acaba de
 * pedir y el cliente no tiene que esperar 24 horas. Dos formas:
 *
 * - `{code}`: el plugin ya apagó el cupón en la tienda. El saldo vuelve en esta misma respuesta.
 * - `{customer_ref, cart_token}`: el plugin no alcanzó a recibir el cupón (se cortó la espera). El hub lo busca, lo apaga
 *   en la tienda y después devuelve el saldo (`ReleaseWalletCoupon`).
 *
 * Repetir el aviso no devuelve dos veces: el saldo reservado se cierra una sola vez (`settle:{id}`).
 */
final class WalletReleaseController
{
    public function __invoke(Request $request, ReleaseWalletHolds $holds): JsonResponse
    {
        /** @var Site $site */
        $site = $request->attributes->get('igr_site');
        $body = json_decode($request->getContent(), true);
        $text = fn (string $key, int $max): string => is_array($body) && is_string($body[$key] ?? null) && strlen(trim($body[$key])) <= $max ? trim($body[$key]) : '';
        $code = $text('code', 64);
        $ref = $text('customer_ref', 80);
        $cart = $text('cart_token', 64);
        if ($code === '' && ($ref === '' || $cart === '')) {
            return response()->json(['ok' => false, 'error' => ['code' => 'invalid_args']], 422);
        }

        $query = CouponIssued::query()->where('site_id', $site->id)->where('source_type', 'wallet');
        if ($code === '') {
            $contactId = ContactIdentity::query()->where('type', 'customer_ref')->where('value', $site->id.':'.$ref)->value('contact_id');
            $coupon = is_string($contactId) ? $query->where('contact_id', $contactId)->where('source_id', mb_substr($cart, 0, 40))
                ->where('status', 'active')->where('created_at', '>', now()->subHours(RedeemWallet::HOLD_HOURS))->latest('created_at')->first() : null;
            if ($coupon !== null) {
                ReleaseWalletCoupon::dispatch($site->workspace_id, $coupon->id);
            }

            return response()->json(['ok' => true, 'released' => false], 202);
        }

        $coupon = $query->where('code', strtoupper($code))->first();
        if ($coupon === null) {
            return response()->json(['ok' => false, 'error' => ['code' => 'not_found']], 404);
        }
        try {
            // El mismo turno que «Usar saldo»: así otro clic no recibe un cupón que se está apagando.
            $released = Cache::lock(RedeemWallet::lockKey((string) $coupon->contact_id), 20)->block(2, function () use ($coupon, $holds): bool {
                $holds->releaseCoupon($coupon, off: true);
                $hold = WalletCoupons::debit($coupon);

                return $hold === null || WalletCoupons::closing($hold)?->status === 'reversed';
            });
        } catch (LockTimeoutException) {
            return response()->json(['ok' => false, 'error' => ['code' => 'busy']], 409);
        }

        // Un pedido (por pagar o pagado) lo está usando: el saldo sigue su curso con ese pedido.
        return $released ? response()->json(['ok' => true, 'released' => true]) : response()->json(['ok' => false, 'error' => ['code' => 'in_use']], 409);
    }
}
