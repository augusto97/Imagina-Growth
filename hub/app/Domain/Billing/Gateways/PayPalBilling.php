<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Platform\Branding\PlatformBrandStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * Los planes por PayPal (0.74.0, modulos.md M21), con la aplicación REST de la plataforma.
 *
 * - **Suscripción** (`/v1/billing`): producto → plan con el precio exacto → suscripción que la persona aprueba. El plan de
 *   PayPal se reutiliza mientras el precio, la forma de pago y la moneda sean los mismos.
 * - **Cobro fallido**: PayPal lo reintenta cada 5 días, hasta dos veces por ciclo, y después lo suma al siguiente
 *   (`outstanding_balance`). Por eso un cobro puede pagar varias facturas, y al pagar una por fuera hay que ponerlo en cero
 *   (`forgive`).
 * - **Pago suelto** (`/v2/checkout/orders`): la persona aprueba la orden y el hub la cobra (`capture`).
 * - **Avisos**: se validan con PayPal (`verify-webhook-signature`) y el id del webhook, que crea `setupWebhook`.
 * - PayPal no cobra en pesos colombianos: los planes se cobran por su precio en dólares.
 */
final class PayPalBilling implements BillingGateway
{
    public const LIVE = 'live';

    public const SANDBOX = 'sandbox';

    /** Las monedas de la plataforma que PayPal sí maneja (COP no está). */
    private const CURRENCIES = ['USD', 'MXN'];

    /** Los avisos que se piden al crear el webhook. */
    public const EVENTS = [
        'BILLING.SUBSCRIPTION.ACTIVATED', 'BILLING.SUBSCRIPTION.UPDATED', 'BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.SUSPENDED',
        'BILLING.SUBSCRIPTION.EXPIRED', 'BILLING.SUBSCRIPTION.PAYMENT.FAILED', 'PAYMENT.SALE.COMPLETED', 'PAYMENT.SALE.REFUNDED', 'PAYMENT.SALE.REVERSED',
        'CHECKOUT.ORDER.APPROVED', 'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.PENDING', 'PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED',
    ];

    /** Cobros fallidos seguidos antes de que PayPal suspenda la suscripción. */
    private const FAILURE_THRESHOLD = 2;

    public function name(): string
    {
        return self::PAYPAL;
    }

    public function configured(): bool
    {
        return self::key('client_id') !== null && self::key('client_secret') !== null;
    }

    public function charges(string $currency): bool
    {
        return $this->configured() && in_array($currency, self::CURRENCIES, true);
    }

    public function test(): bool
    {
        return self::mode() === self::SANDBOX;
    }

    public function verify(): array
    {
        Cache::forget(self::tokenKey());
        $this->token();

        return ['name' => null, 'currency' => 'USD', 'test' => $this->test()];
    }

    public function createSubscription(BillingSubscription $subscription, string $returnUrl): array
    {
        $plan = $this->plan($subscription);
        $body = [
            'plan_id' => $plan,
            'custom_id' => $subscription->publicId(),
            'application_context' => [
                'brand_name' => mb_substr(PlatformBrandStore::name(), 0, 127),
                'shipping_preference' => 'NO_SHIPPING', 'user_action' => 'SUBSCRIBE_NOW',
                'return_url' => $returnUrl, 'cancel_url' => $returnUrl.(str_contains($returnUrl, '?') ? '&' : '?').'cancelado=1',
            ],
        ];
        if ($subscription->start_at !== null && $subscription->start_at->isFuture()) {
            $body['start_time'] = self::date($subscription->start_at->toImmutable());
        }
        $data = $this->call(fn () => $this->http($subscription->publicId())->post($this->url('/v1/billing/subscriptions'), $body));
        $url = self::link($data, ['approve']);
        if (! is_string($data['id'] ?? null) || $url === null) {
            throw new BillingGatewayException(__('PayPal no devolvió el enlace para autorizar el cobro.'));
        }

        return ['external_id' => $data['id'], 'external_plan_id' => self::accountTag().':'.$plan, 'url' => $url];
    }

    public function subscription(BillingSubscription $subscription): ?GatewaySubscription
    {
        if ($subscription->external_id === null) {
            return null;
        }
        $data = $this->call(fn () => $this->http()->get($this->url('/v1/billing/subscriptions/'.rawurlencode((string) $subscription->external_id))), allowMissing: true);
        if ($data === null) {
            return null;
        }
        $billing = is_array($data['billing_info'] ?? null) ? $data['billing_info'] : [];
        $failed = (int) ($billing['failed_payments_count'] ?? 0) > 0 && is_array($billing['last_failed_payment'] ?? null) ? $billing['last_failed_payment'] : null;

        return new GatewaySubscription(
            id: (string) $subscription->external_id,
            status: match ((string) ($data['status'] ?? '')) {
                'ACTIVE' => GatewaySubscription::ACTIVE,
                'SUSPENDED' => GatewaySubscription::PAUSED,
                'CANCELLED', 'EXPIRED' => GatewaySubscription::ENDED,
                default => GatewaySubscription::PENDING,
            },
            nextChargeAt: self::parse($billing['next_billing_time'] ?? null),
            failedAt: $failed !== null ? (self::parse($failed['time'] ?? null) ?? CarbonImmutable::now()) : null,
            retrying: $failed !== null && is_string($failed['next_payment_retry_time'] ?? null),
        );
    }

    public function subscriptionCharges(BillingSubscription $subscription, CarbonImmutable $since): array
    {
        if ($subscription->external_id === null) {
            return [];
        }
        $data = $this->call(fn () => $this->http()->get($this->url('/v1/billing/subscriptions/'.rawurlencode((string) $subscription->external_id).'/transactions'), [
            'start_time' => self::date($since), 'end_time' => self::date(CarbonImmutable::now()),
        ]), allowMissing: true) ?? [];
        $charges = [];
        foreach ((array) ($data['transactions'] ?? []) as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null)) {
                continue;
            }
            $gross = is_array($row['amount_with_breakdown']['gross_amount'] ?? null) ? $row['amount_with_breakdown']['gross_amount'] : [];
            $charges[] = new GatewayCharge(
                id: $row['id'], status: self::status((string) ($row['status'] ?? '')), amount: (string) ($gross['value'] ?? '0'),
                currency: strtoupper((string) ($gross['currency_code'] ?? '')), at: self::parse($row['time'] ?? null), paymentId: $row['id'], method: self::PAYPAL,
            );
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
            $this->call(fn () => $this->http()->post($this->url('/v1/billing/subscriptions/'.rawurlencode((string) $subscription->external_id).'/cancel'), [
                'reason' => __('El cliente dejó el cobro automático.'),
            ]), allowMissing: true);
        } catch (BillingGatewayException $e) {
            // Ya estaba cancelada, o la persona nunca la aprobó: una sin aprobar no cobra y PayPal no la deja cancelar.
            if ($e->reason === 'rejected' && in_array($this->subscription($subscription)?->status, [GatewaySubscription::ENDED, GatewaySubscription::PENDING], true)) {
                return;
            }
            throw $e;
        }
    }

    public function forgive(BillingSubscription $subscription): void
    {
        if ($subscription->external_id === null) {
            return;
        }
        $this->call(fn () => $this->http()->patch($this->url('/v1/billing/subscriptions/'.rawurlencode((string) $subscription->external_id)), [
            ['op' => 'replace', 'path' => '/billing_info/outstanding_balance', 'value' => ['currency_code' => $subscription->currency, 'value' => '0.00']],
        ]));
    }

    public function createCheckout(BillingInvoice $invoice, string $returnUrl): array
    {
        $data = $this->call(fn () => $this->http()->withHeaders(['Prefer' => 'return=representation'])->post($this->url('/v2/checkout/orders'), [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $invoice->publicId(), 'custom_id' => $invoice->publicId(),
                'description' => mb_substr(__('Factura :number', ['number' => $invoice->number]), 0, 127),
                'amount' => ['currency_code' => $invoice->currency, 'value' => number_format((float) $invoice->total, 2, '.', '')],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => [
                'brand_name' => mb_substr(PlatformBrandStore::name(), 0, 127), 'shipping_preference' => 'NO_SHIPPING', 'user_action' => 'PAY_NOW',
                'return_url' => $returnUrl, 'cancel_url' => $returnUrl.(str_contains($returnUrl, '?') ? '&' : '?').'cancelado=1',
            ]]],
        ]));
        $url = self::link($data, ['payer-action', 'approve']);
        if (! is_string($data['id'] ?? null) || $url === null) {
            throw new BillingGatewayException(__('PayPal no devolvió el enlace de pago.'));
        }

        return ['external_id' => $data['id'], 'url' => $url];
    }

    public function invoicePayments(BillingInvoice $invoice, string $checkoutId): array
    {
        $order = $this->call(fn () => $this->http()->get($this->url('/v2/checkout/orders/'.rawurlencode($checkoutId))), allowMissing: true);
        if ($order === null) {
            return [];
        }
        if (($order['status'] ?? null) === 'APPROVED' && in_array($invoice->status, BillingInvoice::OPEN, true)) {
            $order = $this->call(fn () => $this->http('capture-'.$checkoutId)->withHeaders(['Prefer' => 'return=representation'])
                ->withBody('{}', 'application/json')->post($this->url('/v2/checkout/orders/'.rawurlencode($checkoutId).'/capture')));
        }
        $found = [];
        foreach ((array) ($order['purchase_units'] ?? []) as $unit) {
            if (! is_array($unit) || ! is_array($unit['payments']['captures'] ?? null)) {
                continue;
            }
            $refunded = 0.0;
            foreach ((array) ($unit['payments']['refunds'] ?? []) as $refund) {
                $refunded += is_array($refund) && ($refund['status'] ?? null) === 'COMPLETED' ? (float) ($refund['amount']['value'] ?? 0) : 0.0;
            }
            foreach ($unit['payments']['captures'] as $capture) {
                if (! is_array($capture) || ! isset($capture['id'])) {
                    continue;
                }
                $found[] = new GatewayCharge(
                    // La fila es la de la orden: una orden se cobra una sola vez.
                    id: $checkoutId, status: self::status((string) ($capture['status'] ?? '')), amount: (string) ($capture['amount']['value'] ?? '0'),
                    currency: strtoupper((string) ($capture['amount']['currency_code'] ?? '')), at: self::parse($capture['create_time'] ?? null) ?? CarbonImmutable::now(),
                    paymentId: (string) $capture['id'], method: self::PAYPAL, reference: is_string($unit['reference_id'] ?? null) ? $unit['reference_id'] : $invoice->publicId(),
                    refunded: number_format($refunded, 2, '.', ''),
                );
            }
        }

        return $found;
    }

    public function payment(string $id): ?GatewayCharge
    {
        return null;
    }

    public function subscriptionOfCharge(string $chargeId): ?string
    {
        return null;
    }

    public function subscriptionOfPayment(GatewayCharge $payment): ?string
    {
        return null;
    }

    /** PayPal no busca pagos por fecha con estos permisos: los nuestros se vuelven a mirar uno por uno (`ReconcilePayments`). */
    public function changedPayments(CarbonImmutable $since): iterable
    {
        return [];
    }

    public function chargebackPayments(string $id): array
    {
        return [];
    }

    /** Una orden no cobra sola: si la factura ya no está por pagar, el hub no la captura. */
    public function closeCheckout(string $checkoutId): void {}

    public function authentic(Request $request): bool
    {
        $webhook = self::key('webhook_id');
        $headers = [];
        foreach (['auth_algo' => 'auth-algo', 'cert_url' => 'cert-url', 'transmission_id' => 'transmission-id', 'transmission_sig' => 'transmission-sig', 'transmission_time' => 'transmission-time'] as $key => $header) {
            $value = (string) $request->header('paypal-'.$header, '');
            if ($value === '' || strlen($value) > 1000) {
                return false;
            }
            $headers[$key] = $value;
        }
        $event = (string) $request->getContent();
        if ($webhook === null || ! $this->configured() || ! json_validate($event)) {
            return false;
        }
        // El cuerpo va tal cual llegó: con otro orden o espacios la firma no coincide.
        $body = substr((string) json_encode($headers + ['webhook_id' => $webhook], JSON_UNESCAPED_SLASHES), 0, -1).',"webhook_event":'.$event.'}';
        $data = $this->call(fn () => $this->http()->withBody($body, 'application/json')->post($this->url('/v1/notifications/verify-webhook-signature')));

        return ($data['verification_status'] ?? null) === 'SUCCESS';
    }

    public function event(Request $request): ?GatewayEvent
    {
        $type = (string) $request->input('event_type', '');
        $resource = (array) $request->input('resource', []);
        $order = $resource['supplementary_data']['related_ids']['order_id'] ?? null;
        [$kind, $id] = match (true) {
            str_starts_with($type, 'BILLING.SUBSCRIPTION.') => [GatewayEvent::SUBSCRIPTION, $resource['id'] ?? null],
            // El cobro de una suscripción: dice de cuál es. La devolución solo dice de qué cobro.
            str_starts_with($type, 'PAYMENT.SALE.') => isset($resource['billing_agreement_id'])
                ? [GatewayEvent::SUBSCRIPTION, $resource['billing_agreement_id']]
                : [GatewayEvent::CHARGE, $resource['sale_id'] ?? null],
            $type === 'CHECKOUT.ORDER.APPROVED' => [GatewayEvent::ORDER, $resource['id'] ?? null],
            str_starts_with($type, 'PAYMENT.CAPTURE.') => $order !== null
                ? [GatewayEvent::ORDER, $order]
                // Una devolución habla del reembolso y enlaza el pago (`rel: up`).
                : [GatewayEvent::PAYMENT, self::lastSegment(self::link($resource, ['up'])) ?? ($resource['id'] ?? null)],
            default => [null, null],
        };

        return $kind !== null && is_string($id) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) === 1 ? new GatewayEvent($kind, $id) : null;
    }

    /**
     * Deja el webhook de esta instalación creado en la aplicación de PayPal y devuelve su id. Si ya existe con la misma
     * dirección, usa ese.
     */
    public function setupWebhook(): string
    {
        $url = BillingUrls::webhook(self::PAYPAL);
        $list = $this->call(fn () => $this->http()->get($this->url('/v1/notifications/webhooks')));
        foreach ((array) ($list['webhooks'] ?? []) as $hook) {
            if (is_array($hook) && ($hook['url'] ?? null) === $url && is_string($hook['id'] ?? null)) {
                $id = $hook['id'];
                $this->call(fn () => $this->http()->patch($this->url('/v1/notifications/webhooks/'.rawurlencode($id)), [
                    ['op' => 'replace', 'path' => '/event_types', 'value' => self::eventTypes()],
                ]));

                return $id;
            }
        }
        $created = $this->call(fn () => $this->http()->post($this->url('/v1/notifications/webhooks'), ['url' => $url, 'event_types' => self::eventTypes()]));
        if (! is_string($created['id'] ?? null)) {
            throw new BillingGatewayException(__('PayPal no devolvió el identificador del webhook.'));
        }

        return $created['id'];
    }

    /** @return list<array{name: string}> */
    private static function eventTypes(): array
    {
        return array_map(fn (string $name) => ['name' => $name], self::EVENTS);
    }

    /** El plan de PayPal con ese precio: el de otra suscripción igual, o uno nuevo. */
    private function plan(BillingSubscription $subscription): string
    {
        $known = BillingSubscription::query()->where('provider', self::PAYPAL)->where('test', $this->test())->whereNotNull('external_plan_id')
            ->where('plan_id', $subscription->plan_id)->where('months', $subscription->months)->where('currency', $subscription->currency)
            ->where('amount', $subscription->amount)->where('external_plan_id', 'like', self::accountTag().':%')->latest('id')->value('external_plan_id');
        if (is_string($known)) {
            return substr($known, strlen(self::accountTag()) + 1);
        }
        $product = $this->product();
        $created = $this->call(fn () => $this->http('plan-'.$subscription->publicId())->post($this->url('/v1/billing/plans'), [
            'product_id' => $product,
            'name' => mb_substr((string) ($subscription->lines[0]['concept'] ?? $subscription->plan_id), 0, 127),
            'billing_cycles' => [[
                'frequency' => ['interval_unit' => $subscription->months === 12 ? 'YEAR' : 'MONTH', 'interval_count' => $subscription->months === 12 ? 1 : $subscription->months],
                'tenure_type' => 'REGULAR', 'sequence' => 1, 'total_cycles' => 0,
                'pricing_scheme' => ['fixed_price' => ['value' => number_format((float) $subscription->amount, 2, '.', ''), 'currency_code' => $subscription->currency]],
            ]],
            'payment_preferences' => ['auto_bill_outstanding' => true, 'payment_failure_threshold' => self::FAILURE_THRESHOLD],
        ]));
        if (! is_string($created['id'] ?? null)) {
            throw new BillingGatewayException(__('PayPal no creó el plan.'));
        }

        return $created['id'];
    }

    private function product(): string
    {
        $key = 'igr:billing:paypal:product:'.self::accountTag();
        $known = Cache::get($key);
        if (is_string($known)) {
            return $known;
        }
        $created = $this->call(fn () => $this->http()->post($this->url('/v1/catalogs/products'), ['name' => mb_substr(PlatformBrandStore::name(), 0, 127), 'type' => 'SERVICE']));
        if (! is_string($created['id'] ?? null)) {
            throw new BillingGatewayException(__('PayPal no creó el producto.'));
        }
        Cache::forever($key, $created['id']);

        return $created['id'];
    }

    private static function status(string $status): string
    {
        return match ($status) {
            'COMPLETED', 'PARTIALLY_REFUNDED' => GatewayCharge::APPROVED,
            'REFUNDED' => GatewayCharge::REVERSED,
            'DECLINED', 'FAILED' => GatewayCharge::REJECTED,
            default => GatewayCharge::PENDING,
        };
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $rels
     */
    private static function link(array $data, array $rels): ?string
    {
        foreach ((array) ($data['links'] ?? []) as $link) {
            if (is_array($link) && in_array($link['rel'] ?? null, $rels, true) && is_string($link['href'] ?? null) && str_starts_with($link['href'], 'https://')) {
                return $link['href'];
            }
        }

        return null;
    }

    private static function lastSegment(?string $url): ?string
    {
        return $url !== null ? basename((string) parse_url($url, PHP_URL_PATH)) : null;
    }

    private static function mode(): string
    {
        return config('igr-plans.gateways.paypal.mode') === self::SANDBOX ? self::SANDBOX : self::LIVE;
    }

    private static function key(string $name): ?string
    {
        $value = config('igr-plans.gateways.paypal.'.$name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** Corto y sin revelar la llave: los planes y productos son de una cuenta y un modo. */
    private static function accountTag(): string
    {
        return substr(hash('sha256', self::mode().'|'.self::key('client_id')), 0, 10);
    }

    private static function tokenKey(): string
    {
        return 'igr:billing:paypal:token:'.self::accountTag();
    }

    private function url(string $path): string
    {
        return ($this->test() ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com').$path;
    }

    private function token(): string
    {
        $id = self::key('client_id');
        $secret = self::key('client_secret');
        if ($id === null || $secret === null) {
            throw new BillingGatewayException(__('Faltan las llaves de PayPal. Pégalas en Plataforma → Ajustes → Cobros en línea.'), 'not_configured');
        }
        $cached = Cache::get(self::tokenKey());
        if (is_string($cached)) {
            return Crypt::decryptString($cached);
        }
        $data = $this->call(fn () => Http::withBasicAuth($id, $secret)->asForm()->acceptJson()->timeout(10)->connectTimeout(5)
            ->post($this->url('/v1/oauth2/token'), ['grant_type' => 'client_credentials']));
        $token = $data['access_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new BillingGatewayException(__('PayPal no aceptó las llaves. Copia otra vez el Client ID y el Secret en PayPal Developer → Apps & Credentials, del mismo modo (Live o Sandbox), y pégalos en Plataforma → Ajustes → Cobros en línea.'), 'invalid_keys');
        }
        RejectedKeys::forget(self::PAYPAL);
        Cache::put(self::tokenKey(), Crypt::encryptString($token), max(60, (int) ($data['expires_in'] ?? 600) - 300));

        return $token;
    }

    private function http(?string $requestId = null): PendingRequest
    {
        $http = Http::withToken($this->token())->acceptJson()->asJson()->timeout(15)->connectTimeout(5);

        return $requestId !== null ? $http->withHeaders(['PayPal-Request-Id' => $requestId]) : $http;
    }

    private static function date(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private static function parse(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->utc() : null;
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
            throw new BillingGatewayException(__('PayPal no respondió: intenta de nuevo en un momento.'), 'unreachable');
        }
        if ($allowMissing && $response->status() === 404) {
            return null;
        }
        if ($response->status() === 401) {
            Cache::forget(self::tokenKey());
            RejectedKeys::remember(self::PAYPAL);
            throw new BillingGatewayException(__('PayPal no aceptó las llaves: revisa que sean de la misma aplicación y del mismo modo (producción o pruebas).'), 'invalid_keys');
        }
        if ($response->serverError() || $response->status() === 429) {
            throw new BillingGatewayException(__('PayPal no respondió: intenta de nuevo en un momento.'), 'unreachable');
        }
        if ($response->failed()) {
            $detail = $response->json('details.0.description') ?? $response->json('message') ?? $response->json('error_description');
            throw new BillingGatewayException(is_string($detail) && $detail !== '' ? mb_substr($detail, 0, 160) : __('PayPal respondió con un error (:status).', ['status' => $response->status()]));
        }
        $data = $response->json();

        return is_array($data) ? $data : [];
    }
}
