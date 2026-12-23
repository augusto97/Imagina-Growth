<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use App\Domain\Payments\Contracts\PaymentGateway;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Data\VerifiedAccount;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Mercado Pago con el Access Token del negocio (0.51.0). El enlace es una preferencia de Checkout Pro
 * (`POST /checkout/preferences`, su `init_point`) con el id público del enlace del hub en `external_reference` y la
 * dirección de avisos de la cuenta en `notification_url`. El aviso solo trae el id del pago: el pago se consulta otra vez
 * (`GET /v1/payments/{id}`) y solo cuenta si su `external_reference` es un enlace de esa cuenta: así el negocio no
 * configura nada en Mercado Pago más que copiar su Access Token.
 *
 * Firma de los avisos (0.67.0, auditoría C5/B17): si el negocio pega la clave secreta de webhooks de su aplicación
 * (`webhook_secret`, opcional), solo entra el aviso con `x-signature` buena: `ts=…,v1=…`, HMAC-SHA256 de
 * `id:{data.id};request-id:{x-request-id};ts:{ts};` (sin las partes que falten; el `data.id` alfanumérico en minúsculas).
 * Un `notification_url` recibe cada aviso dos veces: como Webhook (`?data.id=…&type=…`, firmado: «siempre incluirá la
 * clave secreta») y como IPN (`?topic=…&id=…`), que según la documentación no se puede validar con la clave. Con la clave
 * pegada, la copia IPN responde 200 sin consultar nada (`isIpn`): el Webhook firmado del mismo pago es el que cuenta.
 * Sin la clave, un ID de pago que Mercado Pago no encuentra se recuerda 10 minutos y no se vuelve a consultar con la llave
 * del negocio.
 *
 * Devoluciones (0.69.9): `refunded` y `charged_back` son `reversed` (el enlace pagado se deshace en
 * `ApplyGatewayPayment`). Dos medios de pago: una compra puede tener varios pagos aprobados con la misma
 * `external_reference`; `approvedPayments` los trae todos para sumarlos. Devolver solo una parte no cambia el estado del pago: lo
 * dice `transaction_amount_refunded` (0.84.0).
 *
 * El enlace de una cita (0.79.0) quita el efectivo (`excluded_payment_types: ticket`: un pago en Efecty tarda más que la hora
 * apartada) y vuelve a la página de la cita (`back_urls` con `auto_return`, solo https: con otra dirección Mercado Pago no
 * acepta la vuelta automática). Avisa también cuando un pago queda pendiente («every time a payment is created or its status
 * is modified (Pending, Rejected, or Approved)»).
 */
final class MercadoPagoGateway implements PaymentGateway
{
    public const BASE = 'https://api.mercadopago.com';

    /** El país y la moneda de cada sitio de Mercado Pago. */
    public const SITES = [
        'MCO' => ['CO', 'COP'], 'MLM' => ['MX', 'MXN'], 'MLA' => ['AR', 'ARS'], 'MLB' => ['BR', 'BRL'],
        'MLC' => ['CL', 'CLP'], 'MPE' => ['PE', 'PEN'], 'MLU' => ['UY', 'UYU'],
    ];

    /** Pagos que se traen como mucho al buscar los de un enlace. */
    public const SEARCH_LIMIT = 50;

    /** Monedas sin centavos: el valor va entero. */
    private const WHOLE = ['COP', 'CLP'];

    public function verify(array $credentials, bool $checkMerchant = true): VerifiedAccount
    {
        $token = trim((string) ($credentials['access_token'] ?? ''));
        if (! preg_match('/^(APP_USR|TEST)-[A-Za-z0-9-]{20,200}$/', $token)) {
            throw new PaymentGatewayException(__('Ese no parece un Access Token de Mercado Pago: empieza por APP_USR-. Cópialo en Tus integraciones → tu aplicación → Credenciales → Producción.'), 'invalid_keys');
        }
        $me = $this->call(fn () => $this->http($token)->get(self::BASE.'/users/me'));
        $site = (string) ($me['site_id'] ?? '');
        [$country, $currency] = self::SITES[$site] ?? [null, null];
        if ($currency === null) {
            throw new PaymentGatewayException(__('Esta cuenta de Mercado Pago es de un país que todavía no usamos.'), 'currency');
        }

        return new VerifiedAccount(
            externalId: (string) ($me['id'] ?? ''),
            name: is_string($me['nickname'] ?? null) ? (string) $me['nickname'] : null,
            currency: $currency, country: $country,
            mode: str_starts_with($token, 'TEST-') ? 'test' : 'production',
        );
    }

    public function createLink(PaymentAccount $account, PaymentLink $link, string $notifyUrl, ?string $returnUrl = null): array
    {
        $price = in_array($link->currency, self::WHOLE, true) ? (int) round((float) $link->amount) : round((float) $link->amount, 2);
        $body = [
            'items' => [[
                'id' => $link->publicId(), 'title' => $link->concept, 'quantity' => 1,
                'unit_price' => $price, 'currency_id' => $link->currency,
            ]],
            'external_reference' => $link->publicId(),
            'notification_url' => $notifyUrl,
            'expires' => true,
            'expiration_date_from' => now()->subMinute()->format('Y-m-d\TH:i:s.vP'),
            'expiration_date_to' => ($link->expires_at ?? now()->addDays(3))->format('Y-m-d\TH:i:s.vP'),
        ];
        if ($link->booking_id !== null) {
            $body['payment_methods'] = ['excluded_payment_types' => [['id' => 'ticket']]];
        }
        if ($returnUrl !== null && str_starts_with($returnUrl, 'https://')) {
            $body += ['back_urls' => ['success' => $returnUrl, 'pending' => $returnUrl, 'failure' => $returnUrl], 'auto_return' => 'approved'];
        }
        $token = $this->token($account);
        $data = $this->call(fn () => $this->http($token)->withHeaders(['X-Idempotency-Key' => $link->publicId()])
            ->post(self::BASE.'/checkout/preferences', $body));
        // `init_point` también con las credenciales de prueba (la documentación pide no usar `sandbox_init_point`).
        $url = $data['init_point'] ?? null;
        if (! is_string($data['id'] ?? null) || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new PaymentGatewayException(__('Mercado Pago no devolvió el enlace.'));
        }

        return ['external_id' => (string) $data['id'], 'url' => $url];
    }

    public function authentic(PaymentAccount $account, Request $request): bool
    {
        $secret = $account->credential('webhook_secret');
        // Sin la clave entra todo (el pago se consulta otra vez); con ella, la copia IPN no trae firma que se pueda revisar
        // y no se procesa (`fromWebhook`): pasa para responderle 200 y que Mercado Pago no la reintente por días.
        if ($secret === null || MercadoPagoSignature::isIpn($request)) {
            return true;
        }

        return MercadoPagoSignature::valid($request, $secret);
    }

    public function fromWebhook(PaymentAccount $account, Request $request): ?GatewayPayment
    {
        // El aviso: `?data.id=…&type=payment` (PHP lo lee como `data_id`) con `{"type":"payment","data":{"id":…}}`, o el
        // aviso viejo `?topic=payment&id=…` (IPN), que solo se consulta si la cuenta no tiene la clave secreta.
        if (MercadoPagoSignature::isIpn($request) && $account->credential('webhook_secret') !== null) {
            return null;
        }
        $type = (string) ($request->query('type') ?? $request->input('type') ?? $request->query('topic') ?? '');
        if ($type !== 'payment') {
            return null;
        }
        $id = (string) ($request->query('data_id') ?? $request->input('data.id') ?? $request->query('id') ?? '');
        if (! preg_match('/^[A-Za-z0-9-]{1,64}$/', $id)) {
            return null;
        }
        $missing = RedisKey::for($account->workspace_id, 'pay:mp:missing:'.$account->id.':'.$id);
        if (Cache::has($missing)) {
            return null;
        }
        $payment = $this->payment($account, $id);
        if ($payment === null) {
            Cache::put($missing, 1, now()->addSeconds(max(60, (int) config('igr-hooks.mercadopago.negative_ttl', 600))));
        }

        return $payment;
    }

    public function find(PaymentAccount $account, PaymentLink $link): ?GatewayPayment
    {
        return $this->approvedPayments($account, $link)[0] ?? null;
    }

    public function approvedPayments(PaymentAccount $account, PaymentLink $link): array
    {
        return array_values(array_filter($this->payments($account, $link), fn (GatewayPayment $p) => $p->approved()));
    }

    public function processing(PaymentAccount $account, PaymentLink $link): bool
    {
        foreach ($this->payments($account, $link) as $payment) {
            if ($payment->status === 'pending') {
                return true;
            }
        }

        return false;
    }

    /** Desde que existe el enlace: una devolución llega hasta meses después y se suma con los demás pagos (0.84.0). Mercado Pago busca un año atrás. */
    private static function searchDays(PaymentLink $link): int
    {
        return min(365, max(30, (int) ceil(($link->created_at ?? now())->diffInDays(now(), true)) + 1));
    }

    /**
     * Los pagos del enlace en cualquier estado, del más nuevo al más viejo.
     *
     * @return list<GatewayPayment>
     */
    private function payments(PaymentAccount $account, PaymentLink $link): array
    {
        $token = $this->token($account);
        $data = $this->call(fn () => $this->http($token)->get(self::BASE.'/v1/payments/search', [
            'external_reference' => $link->publicId(), 'sort' => 'date_created', 'criteria' => 'desc',
            'range' => 'date_created', 'begin_date' => 'NOW-'.self::searchDays($link).'DAYS', 'end_date' => 'NOW', 'limit' => self::SEARCH_LIMIT,
        ]));
        $found = [];
        foreach ((array) ($data['results'] ?? []) as $row) {
            $payment = is_array($row) ? self::map($row) : null;
            if ($payment !== null && $payment->reference === $link->publicId()) {
                $found[$payment->id] = $payment;
            }
        }

        return array_values($found);
    }

    public function cancel(PaymentAccount $account, PaymentLink $link): void
    {
        if ($link->external_id === null) {
            return;
        }
        $token = $this->token($account);
        $external = $link->external_id;
        $this->call(fn () => $this->http($token)->put(self::BASE.'/checkout/preferences/'.rawurlencode($external), [
            'expires' => true, 'expiration_date_to' => now()->format('Y-m-d\TH:i:s.vP'),
        ]));
    }

    private function payment(PaymentAccount $account, string $id): ?GatewayPayment
    {
        $token = $this->token($account);
        $data = $this->call(fn () => $this->http($token)->get(self::BASE.'/v1/payments/'.rawurlencode($id)), allowMissing: true);

        return $data === null ? null : self::map($data);
    }

    /** @param array<mixed> $row */
    private static function map(array $row): ?GatewayPayment
    {
        if (! isset($row['id'])) {
            return null;
        }
        $raw = (string) ($row['status'] ?? '');
        $status = match ($raw) {
            'approved' => 'approved',
            'pending', 'in_process', 'authorized', 'in_mediation' => 'pending',
            'rejected', 'cancelled' => 'rejected',
            // «El pago fue reembolsado al usuario» o «se realizó un contracargo»: estaba aprobado y se devolvió.
            'refunded', 'charged_back' => GatewayPayment::REVERSED,
            default => 'other',
        };
        $type = (string) ($row['payment_type_id'] ?? '');
        $method = in_array($type, ['bank_transfer', 'ticket', 'atm'], true) && is_string($row['payment_method_id'] ?? null) ? (string) $row['payment_method_id'] : ($type !== '' ? $type : null);
        $at = is_string($row['date_approved'] ?? null) ? CarbonImmutable::parse((string) $row['date_approved']) : null;

        return new GatewayPayment(
            id: (string) $row['id'], status: $status,
            amount: (string) ($row['transaction_amount'] ?? '0'), currency: strtoupper((string) ($row['currency_id'] ?? '')),
            method: $method, paidAt: $at,
            reference: is_string($row['external_reference'] ?? null) ? (string) $row['external_reference'] : null,
            providerStatus: $raw !== '' ? mb_substr($raw, 0, 20) : null,
            refunded: Decimal::of((string) ($row['transaction_amount_refunded'] ?? '0')),
        );
    }

    private function token(PaymentAccount $account): string
    {
        return $account->credential('access_token') ?? throw new PaymentGatewayException(__('Falta el Access Token de Mercado Pago.'), 'invalid_keys');
    }

    private function http(string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->asJson()->timeout(10)->connectTimeout(5);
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
            throw new PaymentGatewayException(__('Mercado Pago no respondió: intenta de nuevo en un momento.'), 'unreachable');
        }
        if ($allowMissing && $response->status() === 404) {
            return null;
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new PaymentGatewayException(__('Mercado Pago no aceptó el Access Token: copia otra vez el de producción (Tus integraciones → tu aplicación → Credenciales → Producción) y revisa que la aplicación siga activa.'), 'invalid_keys');
        }
        if ($response->failed()) {
            $msg = $response->json('message');
            throw new PaymentGatewayException(is_string($msg) && $msg !== '' ? mb_substr($msg, 0, 160) : __('Mercado Pago respondió con un error (:status).', ['status' => $response->status()]), $response->serverError() ? 'unreachable' : 'rejected');
        }
        $data = $response->json();

        return is_array($data) ? $data : [];
    }
}
