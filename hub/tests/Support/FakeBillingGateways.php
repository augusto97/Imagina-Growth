<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Mercado Pago y PayPal de mentiras para los cobros de la plataforma (0.74.0), con las formas de su documentación. Guardan
 * sus suscripciones, cobros y órdenes: la prueba mueve ese estado («la persona autorizó», «el cobro falló») y el hub lo
 * consulta como lo haría de verdad. Lo que no es de una pasarela pasa de largo.
 */
final class FakeBillingGateways
{
    public const MP_TOKEN = 'APP_USR-5555555555555555-010101-abcdef0123456789abcdef0123456789-777';

    public const MP_SECRET = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    public const PP_CLIENT = 'AbCdEfGhIjKlMnOpQrStUvWx_0123456789';

    public const PP_SECRET = 'ZyXwVuTsRqPoNmLkJiHgFeDc_9876543210';

    /** @var list<array{method: string, url: string, body: mixed}> */
    public array $calls = [];

    /** @var array<string, array<string, mixed>> las suscripciones de Mercado Pago */
    public array $preapprovals = [];

    /** @var array<string, array<string, mixed>> sus cobros */
    public array $authorized = [];

    /** @var array<string, array<string, mixed>> los pagos sueltos de Mercado Pago */
    public array $mpPayments = [];

    /** @var array<string, array<string, mixed>> las suscripciones de PayPal */
    public array $subscriptions = [];

    /** @var array<string, list<array<string, mixed>>> sus transacciones */
    public array $transactions = [];

    /** @var array<string, array<string, mixed>> las órdenes de PayPal */
    public array $orders = [];

    /** @var list<array<string, mixed>> */
    public array $webhooks = [];

    /** @var array<string, mixed> */
    public array $me = ['id' => 777, 'nickname' => 'IMAGINAGROWTH', 'site_id' => 'MCO', 'tags' => ['normal']];

    public bool $down = false;

    /** Lo que responde la búsqueda de cobros: `paged` (400 solo con páginas) o `always` (400 siempre). Visto en cuentas reales. */
    public ?string $installmentsFail = null;

    /** El token ya no sirve. */
    public bool $revoked = false;

    /** @var array<string, list<int>> contracargos de Mercado Pago y sus pagos */
    public array $chargebacks = [];

    /** @var array<string, array<string, mixed>> los enlaces de pago de Mercado Pago */
    public array $preferences = [];

    public ?array $error = null;

    public string $verification = 'SUCCESS';

    public static function install(bool $mercadopago = true, bool $paypal = true): self
    {
        $fake = new self;
        config([
            'igr-plans.gateways.mercadopago.access_token' => $mercadopago ? self::MP_TOKEN : null,
            'igr-plans.gateways.mercadopago.webhook_secret' => $mercadopago ? self::MP_SECRET : null,
            'igr-plans.gateways.paypal.mode' => 'live',
            'igr-plans.gateways.paypal.client_id' => $paypal ? self::PP_CLIENT : null,
            'igr-plans.gateways.paypal.client_secret' => $paypal ? self::PP_SECRET : null,
            'igr-plans.gateways.paypal.webhook_id' => $paypal ? '8PT597110X687430L' : null,
        ]);
        Http::fake(fn (Request $r) => $fake->route($r));

        return $fake;
    }

    /** @return list<array{method: string, url: string, body: mixed}> */
    public function sent(string $method, string $path): array
    {
        return array_values(array_filter($this->calls, fn (array $c) => $c['method'] === $method && str_contains($c['url'], $path)));
    }

    // ── Lo que pasa en las pasarelas ──

    public function mpAuthorize(string $id, ?string $next = null): void
    {
        $this->preapprovals[$id] = ['status' => 'authorized', 'next_payment_date' => $next ?? now()->addMonth()->format('Y-m-d\TH:i:s.vP')] + $this->preapprovals[$id];
    }

    /** Un cobro de la suscripción: `approved`, `rejected`, `refunded`… y si lo va a reintentar. */
    public function mpCharge(string $preapproval, string $payment = 'approved', bool $retrying = false, ?string $id = null, ?float $amount = null, ?string $detail = null): string
    {
        $id ??= (string) random_int(6_000_000_000, 6_999_999_999);
        $paid = 9_000_000 + (int) substr($id, -6);
        $this->authorized[$id] = [
            'id' => (int) $id, 'preapproval_id' => $preapproval, 'type' => 'recurring', 'status' => $retrying ? 'recycling' : 'processed',
            'transaction_amount' => $amount ?? $this->preapprovals[$preapproval]['auto_recurring']['transaction_amount'], 'currency_id' => $this->preapprovals[$preapproval]['auto_recurring']['currency_id'],
            'debit_date' => $this->authorized[$id]['debit_date'] ?? now()->format('Y-m-d\TH:i:s.vP'), 'payment' => ['id' => $paid, 'status' => $payment, 'status_detail' => $detail],
        ];
        // El mismo cobro, como pago.
        $this->mpPay((string) ($this->preapprovals[$preapproval]['external_reference'] ?? ''), (float) $this->authorized[$id]['transaction_amount'], $payment, (string) $paid, type: 'credit_card', method: 'master');
        $this->mpPayments[(string) $paid] = ['operation_type' => 'recurring_payment', 'metadata' => ['preapproval_id' => $preapproval], 'status_detail' => $detail] + $this->mpPayments[(string) $paid];

        return $id;
    }

    /** El id del pago de un cobro. */
    public function mpPaymentOf(string $charge): string
    {
        return (string) $this->authorized[$charge]['payment']['id'];
    }

    /** Lo devolvieron desde el panel de Mercado Pago: todo, o una parte (y sigue aprobado). */
    public function mpRefund(string $payment, ?float $amount = null, string $status = 'refunded'): void
    {
        $total = (float) $this->mpPayments[$payment]['transaction_amount'];
        $this->mpPayments[$payment] = ['status' => $amount === null ? $status : 'approved', 'transaction_amount_refunded' => $amount ?? $total,
            'status_detail' => $amount === null ? $status : 'partially_refunded', 'date_last_updated' => now()->format('Y-m-d\TH:i:s.vP')] + $this->mpPayments[$payment];
    }

    /** Pagó la preferencia de una factura. */
    public function mpPay(string $reference, float $amount, string $status = 'approved', string $id = '88001', string $currency = 'COP', string $type = 'bank_transfer', string $method = 'pse'): string
    {
        $this->mpPayments[$id] = [
            'id' => (int) $id, 'status' => $status, 'transaction_amount' => $amount, 'currency_id' => $currency, 'external_reference' => $reference,
            'payment_type_id' => $type, 'payment_method_id' => $method, 'transaction_amount_refunded' => 0, 'status_detail' => $status === 'approved' ? 'accredited' : null,
            'date_created' => now()->format('Y-m-d\TH:i:s.vP'), 'date_last_updated' => now()->format('Y-m-d\TH:i:s.vP'), 'date_approved' => $status === 'approved' ? now()->format('Y-m-d\TH:i:s.vP') : null,
        ];

        return $id;
    }

    public function ppApprove(string $id, ?string $next = null): void
    {
        $this->subscriptions[$id]['status'] = 'ACTIVE';
        $this->subscriptions[$id]['billing_info']['next_billing_time'] = $next ?? now()->addMonth()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    public function ppCharge(string $id, string $amount, string $status = 'COMPLETED', ?string $transaction = null): string
    {
        $transaction ??= strtoupper(Str::random(17));
        $this->transactions[$id][] = ['id' => $transaction, 'status' => $status, 'time' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'amount_with_breakdown' => ['gross_amount' => ['currency_code' => 'USD', 'value' => $amount]]];
        $this->subscriptions[$id]['billing_info']['failed_payments_count'] = 0;

        return $transaction;
    }

    public function ppFail(string $id, bool $retry = true): void
    {
        $this->subscriptions[$id]['billing_info'] = ['failed_payments_count' => 1, 'last_failed_payment' => array_filter([
            'time' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'reason_code' => 'PAYMENT_DENIED',
            'next_payment_retry_time' => $retry ? now()->addDays(5)->utc()->format('Y-m-d\TH:i:s\Z') : null,
        ])] + ($this->subscriptions[$id]['billing_info'] ?? []);
    }

    /** La cabecera `x-signature` de un aviso de Mercado Pago. @return array<string, string> */
    public function mpHeaders(string $dataId, string $secret = self::MP_SECRET): array
    {
        $ts = (string) now()->getTimestampMs();

        return ['x-request-id' => 'req-1', 'x-signature' => 'ts='.$ts.',v1='.hash_hmac('sha256', 'id:'.strtolower($dataId).';request-id:req-1;ts:'.$ts.';', $secret)];
    }

    /** @return array<string, string> */
    public function ppHeaders(): array
    {
        return ['PAYPAL-AUTH-ALGO' => 'SHA256withRSA', 'PAYPAL-CERT-URL' => 'https://api.paypal.com/cert', 'PAYPAL-TRANSMISSION-ID' => 'tx-1', 'PAYPAL-TRANSMISSION-SIG' => 'firma', 'PAYPAL-TRANSMISSION-TIME' => now()->toIso8601String()];
    }

    private function route(Request $r): mixed
    {
        $url = $r->url();
        $mp = str_starts_with($url, 'https://api.mercadopago.com/');
        if (! $mp && ! str_starts_with($url, 'https://api-m.paypal.com/')) {
            return null;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->calls[] = ['method' => $r->method(), 'url' => $url, 'body' => json_decode($r->body(), true) ?? $r->body()];
        if ($this->down) {
            return Http::failedConnection();
        }
        if ($this->error !== null && $r->method() !== 'GET' && ! str_contains($path, 'oauth2')) {
            return Http::response($this->error[0], $this->error[1]);
        }
        if ($this->revoked && ! str_contains($path, 'oauth2')) {
            return Http::response(['message' => 'invalid access token', 'error' => 'unauthorized', 'status' => 401], 401);
        }
        $body = (array) (json_decode($r->body(), true) ?? []);

        return $mp ? $this->mercadopago($r->method(), $path, $query, $body) : $this->paypal($r->method(), $path, $body);
    }

    private function mercadopago(string $method, string $path, array $query, array $body): mixed
    {
        if ($path === '/users/me') {
            return Http::response($this->me);
        }
        if ($path === '/preapproval' && $method === 'POST') {
            $id = '2c93'.Str::lower(Str::random(28));
            $this->preapprovals[$id] = ['id' => $id, 'init_point' => 'https://www.mercadopago.com.co/subscriptions/checkout?preapproval_id='.$id] + $body;

            return Http::response($this->preapprovals[$id], 201);
        }
        if (preg_match('#^/preapproval/(\w+)$#', $path, $m) === 1) {
            if (! isset($this->preapprovals[$m[1]])) {
                return Http::response(['message' => 'not found'], 404);
            }
            if ($method === 'PUT') {
                if ($this->preapprovals[$m[1]]['status'] === 'cancelled') {
                    return Http::response(['message' => 'You can not modify a cancelled preapproval.', 'status' => 400], 400);
                }
                $this->preapprovals[$m[1]] = $body + $this->preapprovals[$m[1]];
            }

            return Http::response($this->preapprovals[$m[1]]);
        }
        if ($path === '/authorized_payments/search') {
            if ($this->installmentsFail === 'always' || ($this->installmentsFail === 'paged' && isset($query['limit'])) || (int) ($query['limit'] ?? 0) > 15) {
                return Http::response(['message' => 'Invalid parameters', 'status' => 400], 400);
            }
            $rows = array_values(array_filter($this->authorized, fn (array $a) => isset($query['payment_id']) ? (string) $a['payment']['id'] === $query['payment_id'] : $a['preapproval_id'] === $query['preapproval_id']));
            $offset = (int) ($query['offset'] ?? 0);

            // Trae hasta 12 aunque se pidan más: hay que avanzar con lo que llega.
            return Http::response(['paging' => ['offset' => $offset, 'limit' => 12, 'total' => count($rows)], 'results' => array_slice($rows, $offset, 12)]);
        }
        if (preg_match('#^/authorized_payments/(\d+)$#', $path, $m) === 1) {
            return isset($this->authorized[$m[1]]) ? Http::response($this->authorized[$m[1]]) : Http::response(['message' => 'not found'], 404);
        }
        if ($path === '/checkout/preferences') {
            $id = '777-'.Str::uuid();
            $this->preferences[$id] = $body;

            return Http::response(['id' => $id, 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=1'], 201);
        }
        if (preg_match('#^/checkout/preferences/([\w-]+)$#', $path, $m) === 1 && $method === 'PUT') {
            $this->preferences[$m[1]] = $body + ($this->preferences[$m[1]] ?? []);

            return Http::response($this->preferences[$m[1]]);
        }
        if ($path === '/v1/payments/search') {
            if (($query['range'] ?? '') === 'date_last_updated') {
                $from = now()->subDays((int) preg_replace('/\D/', '', (string) $query['begin_date']));
                $rows = array_values(array_filter($this->mpPayments, fn (array $p) => Carbon::parse($p['date_last_updated'])->greaterThanOrEqualTo($from)));
                $offset = (int) $query['offset'];

                // Dos por página, para que se note si se avanza con lo que se pidió y no con lo que llegó.
                return Http::response(['paging' => ['total' => count($rows), 'limit' => 2, 'offset' => $offset], 'results' => array_slice($rows, $offset, 2)]);
            }

            return Http::response(['results' => array_values(array_filter($this->mpPayments, fn (array $p) => $p['external_reference'] === ($query['external_reference'] ?? '')))]);
        }
        if (preg_match('#^/v1/chargebacks/(\d+)$#', $path, $m) === 1) {
            return isset($this->chargebacks[$m[1]]) ? Http::response(['id' => $m[1], 'payments' => $this->chargebacks[$m[1]]]) : Http::response(['message' => 'not found'], 404);
        }
        if (preg_match('#^/v1/payments/(\d+)$#', $path, $m) === 1) {
            return isset($this->mpPayments[$m[1]]) ? Http::response($this->mpPayments[$m[1]]) : Http::response(['message' => 'not found'], 404);
        }

        return Http::response(['message' => 'ruta sin simular: '.$path], 418);
    }

    private function paypal(string $method, string $path, array $body): mixed
    {
        if ($path === '/v1/oauth2/token') {
            return Http::response(['access_token' => 'A21-token-de-prueba', 'expires_in' => 32400]);
        }
        if ($path === '/v1/catalogs/products') {
            return Http::response(['id' => 'PROD-1'], 201);
        }
        if ($path === '/v1/billing/plans') {
            return Http::response(['id' => 'P-'.strtoupper(Str::random(24)), 'status' => 'ACTIVE'], 201);
        }
        if ($path === '/v1/billing/subscriptions') {
            $id = 'I-'.strtoupper(Str::random(12));
            $this->subscriptions[$id] = ['id' => $id, 'status' => 'APPROVAL_PENDING', 'billing_info' => ['failed_payments_count' => 0]] + $body;

            return Http::response(['id' => $id, 'status' => 'APPROVAL_PENDING', 'links' => [['href' => 'https://www.paypal.com/webapps/billing/subscriptions?ba_token=BA-1', 'rel' => 'approve']]], 201);
        }
        if (preg_match('#^/v1/billing/subscriptions/([\w-]+)(/\w+)?$#', $path, $m) === 1) {
            if (! isset($this->subscriptions[$m[1]])) {
                return Http::response(['name' => 'RESOURCE_NOT_FOUND'], 404);
            }
            if (($m[2] ?? '') === '/transactions') {
                return Http::response(['transactions' => $this->transactions[$m[1]] ?? [], 'total_items' => 1, 'total_pages' => 1]);
            }
            if (($m[2] ?? '') === '/cancel') {
                if (! in_array($this->subscriptions[$m[1]]['status'], ['ACTIVE', 'SUSPENDED'], true)) {
                    return Http::response(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'SUBSCRIPTION_STATUS_INVALID', 'description' => 'Invalid subscription status for cancel action.']]], 422);
                }
                $this->subscriptions[$m[1]]['status'] = 'CANCELLED';
                unset($this->subscriptions[$m[1]]['billing_info']['next_billing_time']);

                return Http::response('', 204);
            }

            return $method === 'PATCH' ? Http::response('', 204) : Http::response($this->subscriptions[$m[1]]);
        }
        if ($path === '/v2/checkout/orders') {
            $id = strtoupper(Str::random(17));
            $this->orders[$id] = ['id' => $id, 'status' => 'PAYER_ACTION_REQUIRED'] + $body;

            return Http::response(['id' => $id, 'links' => [['href' => 'https://www.paypal.com/checkoutnow?token='.$id, 'rel' => 'payer-action']]]);
        }
        if (preg_match('#^/v2/checkout/orders/(\w+)(/capture)?$#', $path, $m) === 1) {
            if (! isset($this->orders[$m[1]])) {
                return Http::response(['name' => 'RESOURCE_NOT_FOUND'], 404);
            }
            if (isset($m[2])) {
                $unit = $this->orders[$m[1]]['purchase_units'][0];
                $this->orders[$m[1]]['status'] = 'COMPLETED';
                $this->orders[$m[1]]['purchase_units'][0]['payments']['captures'] = [['id' => 'CAP'.substr($m[1], 0, 10), 'status' => 'COMPLETED', 'amount' => $unit['amount'], 'create_time' => now()->utc()->format('Y-m-d\TH:i:s\Z')]];
            }

            return Http::response($this->orders[$m[1]]);
        }
        if ($path === '/v1/notifications/verify-webhook-signature') {
            return Http::response(['verification_status' => $this->verification]);
        }
        if ($path === '/v1/notifications/webhooks') {
            if ($method === 'POST') {
                $this->webhooks[] = ['id' => '5GP028458E2496506'] + $body;

                return Http::response($this->webhooks[count($this->webhooks) - 1], 201);
            }

            return Http::response(['webhooks' => $this->webhooks]);
        }
        if (str_starts_with($path, '/v1/notifications/webhooks/')) {
            return Http::response($this->webhooks[0]);
        }

        return Http::response(['message' => 'ruta sin simular: '.$path], 418);
    }
}
