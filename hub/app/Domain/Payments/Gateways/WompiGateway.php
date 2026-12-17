<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use App\Domain\Payments\Contracts\PaymentGateway;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Data\VerifiedAccount;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Wompi (Colombia, COP) con las llaves del negocio (0.51.0). El enlace es un link de pago de un solo uso
 * (`POST /payment_links` con la llave privada; se paga en `https://checkout.wompi.co/l/{id}`). El aviso
 * `transaction.updated` llega a la URL de eventos que el negocio pega en Wompi y se revisa con su secreto de eventos
 * (`signature.checksum`: SHA-256 de los valores de `signature.properties`, el `timestamp` y el secreto); la transacción
 * se consulta otra vez (`GET /transactions/{id}` con la llave privada) y solo cuenta si es de un enlace de esa cuenta
 * (`payment_link_id`).
 * Las llaves dicen el ambiente: `pub_prod_`/`prv_prod_` (producción) o `pub_test_`/`prv_test_` (pruebas).
 */
final class WompiGateway implements PaymentGateway
{
    public const PRODUCTION = 'https://production.wompi.co/v1';

    public const SANDBOX = 'https://sandbox.wompi.co/v1';

    public const CHECKOUT = 'https://checkout.wompi.co/l/';

    public function verify(array $credentials): VerifiedAccount
    {
        $public = trim((string) ($credentials['public_key'] ?? ''));
        $private = trim((string) ($credentials['private_key'] ?? ''));
        $events = trim((string) ($credentials['events_secret'] ?? ''));
        $mode = self::modeOf($public);
        if ($mode === null || ! preg_match('/^pub_(prod|test)_[A-Za-z0-9]{8,120}$/', $public)) {
            throw new PaymentGatewayException(__('La llave pública de Wompi empieza por pub_prod_ (o pub_test_ para pruebas).'), 'invalid_keys');
        }
        if (! preg_match('/^prv_'.($mode === 'production' ? 'prod' : 'test').'_[A-Za-z0-9]{8,120}$/', $private)) {
            throw new PaymentGatewayException(__('La llave privada de Wompi empieza por prv_prod_ y debe ser del mismo ambiente que la pública.'), 'invalid_keys');
        }
        if (! preg_match('/^'.($mode === 'production' ? 'prod' : 'test').'_events_[A-Za-z0-9]{8,120}$/', $events)) {
            throw new PaymentGatewayException(__('El secreto de eventos de Wompi empieza por prod_events_ (Mi cuenta → Secretos para integración técnica).'), 'invalid_keys');
        }
        $base = $mode === 'production' ? self::PRODUCTION : self::SANDBOX;
        // El comercio de la llave pública (`/merchants/info` con `x-merchant-public-key`; `/merchants/{llave}` quedó sin
        // soporte desde el 31 de octubre de 2026).
        $info = $this->call(fn () => $this->http(null)->withHeaders(['x-merchant-public-key' => $public])->get($base.'/merchants/info'), allowMissing: true);
        if ($info === null) {
            throw new PaymentGatewayException(__('Wompi no reconoce esa llave pública.'), 'invalid_keys');
        }
        $merchant = is_array($info['data'] ?? null) ? $info['data'] : [];
        // La llave privada se prueba con una consulta que la pide: una transacción que no existe responde 404 con una
        // llave buena y 401 con una mala.
        $this->call(fn () => $this->http($private)->get($base.'/transactions/igr-check'), allowMissing: true);
        $currencies = array_map('strtoupper', array_map('strval', (array) ($merchant['accepted_currencies'] ?? ['COP'])));

        return new VerifiedAccount(
            externalId: (string) ($merchant['id'] ?? ''),
            name: is_string($merchant['name'] ?? null) ? (string) $merchant['name'] : (is_string($merchant['legal_name'] ?? null) ? (string) $merchant['legal_name'] : null),
            currency: in_array('COP', $currencies, true) ? 'COP' : ($currencies[0] ?? 'COP'), country: 'CO', mode: $mode,
        );
    }

    public function createLink(PaymentAccount $account, PaymentLink $link, string $notifyUrl): array
    {
        $base = self::base($account);
        $private = $this->key($account, 'private_key');
        $data = (array) ($this->call(fn () => $this->http($private)->post($base.'/payment_links', [
            'name' => mb_substr($link->concept, 0, 64),
            'description' => $link->concept,
            'single_use' => true,
            'collect_shipping' => false,
            'currency' => $link->currency,
            'amount_in_cents' => (int) round((float) $link->amount * 100),
            'expires_at' => ($link->expires_at ?? now()->addDays(3))->utc()->format('Y-m-d\TH:i:s\Z'),
            'sku' => $link->publicId(),
        ]))['data'] ?? []);
        $id = $data['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new PaymentGatewayException(__('Wompi no devolvió el enlace.'));
        }

        return ['external_id' => $id, 'url' => self::CHECKOUT.rawurlencode($id)];
    }

    public function authentic(PaymentAccount $account, Request $request): bool
    {
        $payload = $request->json()->all();
        $secret = $account->credential('events_secret');

        // Los eventos que no son de una transacción no consultan nada; los de una transacción, con el checksum bueno.
        return ($payload['event'] ?? null) !== 'transaction.updated' || ($secret !== null && self::validChecksum($payload, $secret));
    }

    public function fromWebhook(PaymentAccount $account, Request $request): ?GatewayPayment
    {
        $payload = $request->json()->all();
        if (($payload['event'] ?? null) !== 'transaction.updated') {
            return null;
        }
        $secret = $account->credential('events_secret');
        if ($secret === null || ! self::validChecksum($payload, $secret)) {
            return null;
        }
        $id = (string) data_get($payload, 'data.transaction.id', '');
        if (! preg_match('/^[A-Za-z0-9-]{1,64}$/', $id)) {
            return null;
        }

        return $this->transaction($account, $id);
    }

    public function find(PaymentAccount $account, PaymentLink $link): ?GatewayPayment
    {
        // Wompi no documenta cómo buscar las transacciones de un enlace: el pago llega solo con el evento (que Wompi
        // reintenta a los 30 minutos, a las 3 horas y a las 24 horas).
        return null;
    }

    public function cancel(PaymentAccount $account, PaymentLink $link): void
    {
        // Wompi no documenta cómo desactivar un enlace: sigue abierto hasta que vence. Si lo pagan, el pago igual se
        // registra (`SettlePaymentLink`).
    }

    /**
     * El checksum de un evento de Wompi: SHA-256 de los valores de `signature.properties` (rutas dentro de `data`), el
     * `timestamp` y el secreto de eventos, en ese orden.
     *
     * @param  array<mixed>  $payload
     */
    public static function validChecksum(array $payload, string $secret): bool
    {
        $properties = data_get($payload, 'signature.properties');
        $checksum = data_get($payload, 'signature.checksum');
        $timestamp = $payload['timestamp'] ?? null;
        if (! is_array($properties) || $properties === [] || ! is_string($checksum) || ! is_scalar($timestamp)) {
            return false;
        }
        $chain = '';
        foreach ($properties as $path) {
            $value = is_string($path) ? data_get($payload['data'] ?? [], $path) : null;
            if (! is_scalar($value)) {
                return false;
            }
            $chain .= is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return hash_equals(hash('sha256', $chain.$timestamp.$secret), strtolower($checksum));
    }

    private function transaction(PaymentAccount $account, string $id): ?GatewayPayment
    {
        $base = self::base($account);
        $private = $this->key($account, 'private_key');
        $data = $this->call(fn () => $this->http($private)->get($base.'/transactions/'.rawurlencode($id)), allowMissing: true);
        $row = is_array($data['data'] ?? null) ? $data['data'] : null;
        if ($row === null || ! isset($row['id'])) {
            return null;
        }
        $status = match ((string) ($row['status'] ?? '')) {
            'APPROVED' => 'approved',
            'PENDING' => 'pending',
            'DECLINED', 'VOIDED', 'ERROR' => 'rejected',
            default => 'other',
        };
        $at = is_string($row['finalized_at'] ?? null) ? CarbonImmutable::parse((string) $row['finalized_at']) : null;

        return new GatewayPayment(
            id: (string) $row['id'], status: $status,
            amount: number_format(((int) ($row['amount_in_cents'] ?? 0)) / 100, 2, '.', ''),
            currency: strtoupper((string) ($row['currency'] ?? 'COP')),
            method: is_string($row['payment_method_type'] ?? null) ? (string) $row['payment_method_type'] : null,
            paidAt: $at,
            linkExternalId: is_string($row['payment_link_id'] ?? null) ? (string) $row['payment_link_id'] : null,
        );
    }

    private static function modeOf(string $public): ?string
    {
        return match (true) {
            str_starts_with($public, 'pub_prod_') => 'production',
            str_starts_with($public, 'pub_test_') => 'test',
            default => null,
        };
    }

    private static function base(PaymentAccount $account): string
    {
        return $account->mode === 'test' ? self::SANDBOX : self::PRODUCTION;
    }

    private function key(PaymentAccount $account, string $name): string
    {
        return $account->credential($name) ?? throw new PaymentGatewayException(__('Faltan las llaves de Wompi.'), 'invalid_keys');
    }

    private function http(?string $key): PendingRequest
    {
        $request = Http::acceptJson()->asJson()->timeout(10)->connectTimeout(5);

        return $key !== null ? $request->withToken($key) : $request;
    }

    /**
     * La respuesta en JSON, o la falla con su motivo (null con `allowMissing` si no existe).
     *
     * @param  callable(): Response  $send
     * @return ($allowMissing is true ? array<mixed>|null : array<mixed>)
     */
    private function call(callable $send, bool $allowMissing = false): ?array
    {
        try {
            $response = $send();
        } catch (ConnectionException) {
            throw new PaymentGatewayException(__('Wompi no respondió: intenta de nuevo en un momento.'), 'unreachable');
        }
        if ($allowMissing && $response->status() === 404) {
            return null;
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new PaymentGatewayException(__('Wompi no aceptó las llaves: revisa que sean las de producción y del mismo comercio.'), 'invalid_keys');
        }
        if ($response->failed()) {
            $msg = $response->json('error.reason') ?? $response->json('error.type');
            throw new PaymentGatewayException(is_string($msg) && $msg !== '' ? mb_substr($msg, 0, 160) : __('Wompi respondió con un error (:status).', ['status' => $response->status()]));
        }
        $data = $response->json();

        return is_array($data) ? $data : [];
    }
}
