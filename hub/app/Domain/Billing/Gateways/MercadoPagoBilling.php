<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Payments\Gateways\MercadoPagoGateway;
use App\Domain\Payments\Gateways\MercadoPagoSignature;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Los planes por Mercado Pago (0.74.0, modulos.md M21), con el Access Token de la plataforma.
 *
 * - **Suscripción sin plan** (`POST /preapproval`, `status: pending`): la persona la autoriza en `init_point`. Se cobra en
 *   la moneda de la cuenta de Mercado Pago (en Colombia, COP) con tarjeta de crédito o saldo; no hay PSE ni efectivo.
 *   `payer_email` tiene que ser el correo de la cuenta de Mercado Pago de quien paga: si no coincide, el cobro se rechaza.
 *   El año es `frequency: 12` meses. `reason` admite 60 caracteres.
 * - **Cobros** (`/authorized_payments`): `processed` no quiere decir pagado (también cuando agotó los reintentos): manda
 *   `payment.status`. `recycling` es un cobro que se va a reintentar.
 * - **Cancelar** es para siempre. Una pausada (la persona, o Mercado Pago tras un cobro sin pagar) no cobra más.
 * - **Pago suelto**: una preferencia de Checkout Pro con la factura en `external_reference`.
 */
final class MercadoPagoBilling implements BillingGateway
{
    private const BASE = MercadoPagoGateway::BASE;

    /** Los avisos que hay que marcar en «Tus integraciones», con el nombre que muestra Mercado Pago. */
    public const EVENTS = ['Pagos', 'Planes y suscripciones'];

    /** Monedas sin centavos: el valor va entero. */
    private const WHOLE = ['COP', 'CLP'];

    /** Páginas de cobros (de 15) que se leen como mucho. */
    private const MAX_PAGES = 10;

    public function name(): string
    {
        return self::MERCADOPAGO;
    }

    public function configured(): bool
    {
        return self::token() !== null;
    }

    public function charges(string $currency): bool
    {
        return $this->configured() && ($this->account()['currency'] ?? null) === $currency;
    }

    public function test(): bool
    {
        return $this->configured() && ($this->account()['test'] ?? false) === true;
    }

    public function verify(): array
    {
        $token = $this->requireToken();
        $me = $this->call(fn () => $this->http()->get(self::BASE.'/users/me'));
        $account = self::accountFrom($me);
        if ($account === null) {
            throw new BillingGatewayException(__('Esta cuenta de Mercado Pago es de un país que todavía no usamos.'), 'currency');
        }
        Cache::put(self::accountKey($token), $account, now()->addDays(7));

        return $account;
    }

    public function createSubscription(BillingSubscription $subscription, string $returnUrl): array
    {
        $recurring = [
            'frequency' => $subscription->months, 'frequency_type' => 'months',
            'transaction_amount' => self::amount((string) $subscription->amount, $subscription->currency), 'currency_id' => $subscription->currency,
        ];
        if ($subscription->start_at !== null && $subscription->start_at->isFuture()) {
            $recurring['start_date'] = self::date($subscription->start_at->toImmutable());
        }
        $data = $this->call(fn () => $this->http()->withHeaders(['X-Idempotency-Key' => $subscription->publicId()])->post(self::BASE.'/preapproval', [
            'reason' => mb_substr((string) ($subscription->lines[0]['concept'] ?? $subscription->plan_id), 0, 60),
            'external_reference' => $subscription->publicId(),
            'payer_email' => $subscription->payer_email,
            'back_url' => $returnUrl,
            'auto_recurring' => $recurring,
            'status' => 'pending',
        ]));
        $url = $data['init_point'] ?? null;
        if (! is_string($data['id'] ?? null) || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new BillingGatewayException(__('Mercado Pago no devolvió el enlace para autorizar el cobro.'));
        }

        return ['external_id' => (string) $data['id'], 'external_plan_id' => null, 'url' => $url];
    }

    public function subscription(BillingSubscription $subscription): ?GatewaySubscription
    {
        if ($subscription->external_id === null) {
            return null;
        }
        $data = $this->call(fn () => $this->http()->get(self::BASE.'/preapproval/'.rawurlencode((string) $subscription->external_id)), allowMissing: true);
        if ($data === null) {
            return null;
        }

        return new GatewaySubscription(
            id: (string) $subscription->external_id,
            status: match ((string) ($data['status'] ?? '')) {
                'authorized' => GatewaySubscription::ACTIVE,
                'paused' => GatewaySubscription::PAUSED,
                'cancelled' => GatewaySubscription::ENDED,
                default => GatewaySubscription::PENDING,
            },
            nextChargeAt: self::parse($data['next_payment_date'] ?? null),
        );
    }

    public function subscriptionCharges(BillingSubscription $subscription, CarbonImmutable $since): array
    {
        if ($subscription->external_id === null) {
            return [];
        }
        $charges = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $offset = $page * 15;
            $data = $this->call(fn () => $this->http()->get(self::BASE.'/authorized_payments/search', [
                'preapproval_id' => $subscription->external_id, 'limit' => 15, 'offset' => $offset,
            ]));
            $rows = (array) ($data['results'] ?? []);
            foreach ($rows as $row) {
                $charge = is_array($row) ? self::mapCharge($row) : null;
                if ($charge !== null && ($charge->at === null || $charge->at->greaterThanOrEqualTo($since))) {
                    $charges[] = $charge;
                }
            }
            $total = is_array($data['paging'] ?? null) ? (int) ($data['paging']['total'] ?? 0) : 0;
            if ($rows === [] || $offset + 15 >= $total) {
                break;
            }
        }
        usort($charges, fn (GatewayCharge $a, GatewayCharge $b) => ($a->at?->getTimestamp() ?? 0) <=> ($b->at?->getTimestamp() ?? 0));

        return $charges;
    }

    public function cancelSubscription(BillingSubscription $subscription): void
    {
        if ($subscription->external_id === null) {
            return;
        }
        try {
            $this->call(fn () => $this->http()->put(self::BASE.'/preapproval/'.rawurlencode((string) $subscription->external_id), ['status' => 'cancelled']), allowMissing: true);
        } catch (BillingGatewayException $e) {
            // Ya estaba cancelada: «You can not modify a cancelled preapproval».
            if ($e->reason === 'rejected' && $this->subscription($subscription)?->status === GatewaySubscription::ENDED) {
                return;
            }
            throw $e;
        }
    }

    /** Un cobro sin pagar no se suma al siguiente en Mercado Pago: no hay nada que perdonar. */
    public function forgive(BillingSubscription $subscription): void {}

    public function createCheckout(BillingInvoice $invoice, string $returnUrl): array
    {
        $title = __('Factura :number', ['number' => $invoice->number]);
        $data = $this->call(fn () => $this->http()->post(self::BASE.'/checkout/preferences', [
            'items' => [[
                'id' => $invoice->publicId(), 'title' => $title, 'quantity' => 1,
                'unit_price' => self::amount((string) $invoice->total, $invoice->currency), 'currency_id' => $invoice->currency,
            ]],
            'external_reference' => $invoice->publicId(),
            'notification_url' => BillingUrls::webhook(self::MERCADOPAGO),
            'back_urls' => ['success' => $returnUrl, 'pending' => $returnUrl, 'failure' => $returnUrl],
            'auto_return' => 'approved',
        ]));
        $url = $data['init_point'] ?? null;
        if (! is_string($data['id'] ?? null) || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new BillingGatewayException(__('Mercado Pago no devolvió el enlace de pago.'));
        }

        return ['external_id' => (string) $data['id'], 'url' => $url];
    }

    public function invoicePayments(BillingInvoice $invoice, string $checkoutId): array
    {
        $data = $this->call(fn () => $this->http()->get(self::BASE.'/v1/payments/search', [
            'external_reference' => $invoice->publicId(), 'sort' => 'date_created', 'criteria' => 'desc',
            'range' => 'date_created', 'begin_date' => 'NOW-30DAYS', 'end_date' => 'NOW', 'limit' => 30,
        ]));
        $found = [];
        foreach ((array) ($data['results'] ?? []) as $row) {
            $payment = is_array($row) ? self::mapPayment($row) : null;
            if ($payment !== null && $payment->reference === $invoice->publicId()) {
                $found[] = $payment;
            }
        }

        return array_reverse($found);
    }

    public function payment(string $id): ?GatewayCharge
    {
        $data = $this->call(fn () => $this->http()->get(self::BASE.'/v1/payments/'.rawurlencode($id)), allowMissing: true);

        return $data === null ? null : self::mapPayment($data);
    }

    public function subscriptionOfCharge(string $chargeId): ?string
    {
        $data = $this->call(fn () => $this->http()->get(self::BASE.'/authorized_payments/'.rawurlencode($chargeId)), allowMissing: true);

        return is_string($data['preapproval_id'] ?? null) ? $data['preapproval_id'] : null;
    }

    public function authentic(Request $request): bool
    {
        $secret = config('igr-plans.gateways.mercadopago.webhook_secret');

        // Sin la clave secreta entra todo: lo que dice el aviso se vuelve a consultar con nuestro token.
        return ! is_string($secret) || $secret === '' || MercadoPagoSignature::isIpn($request) || MercadoPagoSignature::valid($request, $secret);
    }

    public function event(Request $request): ?GatewayEvent
    {
        $signed = (string) config('igr-plans.gateways.mercadopago.webhook_secret') !== '';
        // Con la clave guardada, la copia IPN (que no se puede validar) no se consulta: llega también firmada.
        if ($signed && MercadoPagoSignature::isIpn($request)) {
            return null;
        }
        $kind = match ((string) ($request->query('type') ?? $request->input('type') ?? $request->query('topic') ?? '')) {
            'subscription_preapproval' => GatewayEvent::SUBSCRIPTION,
            'subscription_authorized_payment' => GatewayEvent::CHARGE,
            'payment' => GatewayEvent::PAYMENT,
            default => null,
        };
        $id = (string) ($request->query('data_id') ?? $request->input('data.id') ?? $request->query('id') ?? '');

        return $kind !== null && preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) === 1 ? new GatewayEvent($kind, $id) : null;
    }

    /** @param array<mixed> $row */
    private static function mapCharge(array $row): ?GatewayCharge
    {
        $status = (string) ($row['status'] ?? '');
        if (! isset($row['id']) || $status === 'scheduled') {
            return null; // Todavía no se cobra.
        }
        $payment = is_array($row['payment'] ?? null) ? $row['payment'] : [];
        $paid = (string) ($payment['status'] ?? '');
        $mapped = match (true) {
            $paid === 'approved' => GatewayCharge::APPROVED,
            in_array($paid, ['refunded', 'charged_back'], true) => GatewayCharge::REVERSED,
            $status === 'recycling' => GatewayCharge::RETRYING,
            in_array($paid, ['pending', 'in_process', 'authorized', 'in_mediation'], true) => GatewayCharge::PENDING,
            $status === 'processed' => GatewayCharge::REJECTED,
            default => null,
        };

        return $mapped === null ? null : new GatewayCharge(
            id: (string) $row['id'], status: $mapped, amount: (string) ($row['transaction_amount'] ?? '0'),
            currency: strtoupper((string) ($row['currency_id'] ?? '')), at: self::parse($row['debit_date'] ?? $row['date_created'] ?? null),
            paymentId: isset($payment['id']) ? (string) $payment['id'] : null,
        );
    }

    /** @param array<mixed> $row */
    private static function mapPayment(array $row): ?GatewayCharge
    {
        if (! isset($row['id'])) {
            return null;
        }
        $type = (string) ($row['payment_type_id'] ?? '');
        $method = in_array($type, ['bank_transfer', 'ticket', 'atm'], true) && is_string($row['payment_method_id'] ?? null) ? (string) $row['payment_method_id'] : $type;

        return new GatewayCharge(
            id: (string) $row['id'],
            status: match ((string) ($row['status'] ?? '')) {
                'approved' => GatewayCharge::APPROVED,
                'rejected', 'cancelled' => GatewayCharge::REJECTED,
                'refunded', 'charged_back' => GatewayCharge::REVERSED,
                default => GatewayCharge::PENDING,
            },
            amount: (string) ($row['transaction_amount'] ?? '0'), currency: strtoupper((string) ($row['currency_id'] ?? '')),
            at: self::parse($row['date_approved'] ?? $row['date_created'] ?? null), paymentId: (string) $row['id'],
            method: $method !== '' ? mb_substr($method, 0, 32) : null,
            reference: is_string($row['external_reference'] ?? null) ? $row['external_reference'] : null,
        );
    }

    /**
     * El país y la moneda de la cuenta: se guardan unos días para no preguntar en cada pantalla.
     *
     * @return array{name: string|null, currency: string|null, test: bool}
     */
    private function account(): array
    {
        $token = self::token();
        if ($token === null) {
            return ['name' => null, 'currency' => null, 'test' => false];
        }
        $cached = Cache::get(self::accountKey($token));
        if (is_array($cached)) {
            /** @var array{name: string|null, currency: string|null, test: bool} $cached */
            return $cached;
        }
        try {
            return $this->verify();
        } catch (BillingGatewayException) {
            $unknown = ['name' => null, 'currency' => null, 'test' => false];
            Cache::put(self::accountKey($token), $unknown, now()->addMinutes(5));

            return $unknown;
        }
    }

    /**
     * @param  array<mixed>  $me
     * @return array{name: string|null, currency: string, test: bool}|null
     */
    private static function accountFrom(array $me): ?array
    {
        $site = MercadoPagoGateway::SITES[(string) ($me['site_id'] ?? '')] ?? null;

        return $site === null ? null : [
            'name' => is_string($me['nickname'] ?? null) ? $me['nickname'] : null,
            'currency' => $site[1],
            // Las suscripciones se prueban con el token de producción de un usuario de prueba.
            'test' => str_starts_with((string) self::token(), 'TEST-') || in_array('test_user', (array) ($me['tags'] ?? []), true),
        ];
    }

    private static function accountKey(string $token): string
    {
        return 'igr:billing:mercadopago:'.substr(hash('sha256', $token), 0, 32);
    }

    private static function token(): ?string
    {
        $token = config('igr-plans.gateways.mercadopago.access_token');

        return is_string($token) && trim($token) !== '' ? trim($token) : null;
    }

    private function requireToken(): string
    {
        return self::token() ?? throw new BillingGatewayException(__('Falta el Access Token de Mercado Pago.'), 'not_configured');
    }

    private static function amount(string $value, string $currency): int|float
    {
        return in_array($currency, self::WHOLE, true) ? (int) round((float) $value) : round((float) $value, 2);
    }

    private static function date(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    private static function parse(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->utc() : null;
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->requireToken())->acceptJson()->asJson()->timeout(10)->connectTimeout(5);
    }

    /**
     * @param  callable(): Response  $send
     * @return ($allowMissing is true ? array<mixed>|null : array<mixed>)
     */
    private function call(callable $send, bool $allowMissing = false): ?array
    {
        try {
            $response = $send();
        } catch (ConnectionException) {
            throw new BillingGatewayException(__('Mercado Pago no respondió: intenta de nuevo en un momento.'), 'unreachable');
        }
        if ($allowMissing && $response->status() === 404) {
            return null;
        }
        if ($response->status() === 401) {
            throw new BillingGatewayException(__('Mercado Pago no aceptó el Access Token de la plataforma.'), 'invalid_keys');
        }
        if ($response->serverError() || $response->status() === 429) {
            throw new BillingGatewayException(__('Mercado Pago no respondió: intenta de nuevo en un momento.'), 'unreachable');
        }
        if ($response->failed()) {
            $message = (string) $response->json('message', '');
            $code = (string) $response->json('code', '').' '.(string) $response->json('error', '').' '.$message;
            throw new BillingGatewayException(match (true) {
                str_contains($code, 'non_compliant') || str_contains($code, 'processing_compliance') => __('Mercado Pago todavía no deja cobrar suscripciones con esta cuenta: hay que completar la verificación de datos de la cuenta que cobra.'),
                str_contains($code, 'Both payer and collector') => __('Con una cuenta de prueba de Mercado Pago solo puede pagar otro usuario de prueba, y al revés.'),
                str_contains($code, 'different site') => __('La cuenta de Mercado Pago con ese correo es de otro país. Usa una del mismo país o paga con PayPal.'),
                $message !== '' => mb_substr($message, 0, 160),
                default => __('Mercado Pago respondió con un error (:status).', ['status' => $response->status()]),
            });
        }
        $data = $response->json();

        return is_array($data) ? $data : [];
    }
}
