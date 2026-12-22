<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use Illuminate\Http\Request;

/**
 * La firma de los avisos de Mercado Pago, para los cobros de un negocio (`MercadoPagoGateway`) y los de la plataforma
 * (`Billing\Gateways\MercadoPagoBilling`): `x-signature: ts=…,v1=…`, HMAC-SHA256 de
 * `id:{data.id};request-id:{x-request-id};ts:{ts};` sin las partes que falten y con el `data.id` alfanumérico en minúsculas.
 */
final class MercadoPagoSignature
{
    public static function valid(Request $request, string $secret): bool
    {
        $parts = [];
        foreach (explode(',', (string) $request->header('x-signature', '')) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parts[strtolower(trim($key))] = trim($value);
        }
        $ts = $parts['ts'] ?? '';
        $v1 = strtolower($parts['v1'] ?? '');
        if (! ctype_digit($ts) || preg_match('/^[0-9a-f]{64}$/', $v1) !== 1) {
            return false;
        }
        $dataId = (string) ($request->query('data_id') ?? '');
        if (ctype_alnum($dataId)) {
            $dataId = strtolower($dataId);
        }
        $requestId = trim((string) $request->header('x-request-id', ''));
        $manifest = ($dataId !== '' ? 'id:'.$dataId.';' : '').($requestId !== '' ? 'request-id:'.$requestId.';' : '').'ts:'.$ts.';';

        return hash_equals(hash_hmac('sha256', $manifest, $secret), $v1);
    }

    /**
     * El formato IPN (`?topic=…&id=…`, sin `data.id`): la copia que manda `notification_url` además del Webhook. La
     * documentación dice que no se puede validar con la clave secreta.
     */
    public static function isIpn(Request $request): bool
    {
        return $request->query('topic') !== null && $request->query('id') !== null
            && $request->query('data_id') === null && $request->input('data.id') === null;
    }
}
