<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Payments\Gateways\MercadoPagoGateway;
use App\Domain\Payments\Gateways\MercadoPagoSignature;
use App\Domain\Platform\Branding\PlatformBrandStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Los planes por Mercado Pago (0.74.0, modulos.md M21), con el Access Token de la plataforma.
 *
 * - **Suscripción sin plan** (`POST /preapproval`, `status: pending`): la persona la autoriza en `init_point`. Se cobra en
 *   la moneda de la cuenta de Mercado Pago (en Colombia, COP) con tarjeta de crédito o saldo; no hay PSE ni efectivo.
 *   `payer_email` tiene que ser el correo de la cuenta de Mercado Pago de quien paga: si no coincide, el cobro se rechaza.
 *   El año es `frequency: 12` meses. `reason` admite 60 caracteres.
 * - **Cobros** (`/authorized_payments`): `processed` no quiere decir pagado (también cuando agotó los reintentos): manda
 *   `payment.status`. `recycling` es un cobro que se va a reintentar.
 *   Hay cuentas que responden 400 a la búsqueda con páginas: se repite solo con la suscripción y, si tampoco, se buscan sus
 *   pagos aprobados (0.74.1).
 * - **Cancelar** es para siempre. Una pausada (la persona, o Mercado Pago tras un cobro sin pagar) no cobra más.
 * - **Pago suelto**: una preferencia de Checkout Pro con la factura en `external_reference`. El enlace vence a los 3 días y se
 *   cierra antes si la factura se paga o se abre otro: una preferencia abierta se puede pagar más de una vez.
 */
final class MercadoPagoBilling implements BillingGateway
{
    private const BASE = MercadoPagoGateway::BASE;

    /** Los avisos que hay que marcar en «Tus integraciones», con el nombre que muestra Mercado Pago. */
    public const EVENTS = ['Pagos', 'Planes y suscripciones', 'Contracargos'];

    /** Días que sirve el enlace para pagar una factura. */
    public const CHECKOUT_DAYS = 3;

    /** Monedas sin centavos: el valor va entero. */
    private const WHOLE = ['COP', 'CLP'];

    /** Páginas de cobros (de 15) que se leen como mucho. */
    private const MAX_PAGES = 10;

    /** Páginas de pagos (de 50) que se leen como mucho en la revisión de la cuenta: Mercado Pago no entrega más de 10.000. */
    private const MAX_CHANGED_PAGES = 200;

    public function name(): string
    {
        return self::MERCADOPAGO;
    }

    /** @var array<string, array<string, array<mixed>>> la cuota que trajo un aviso, por suscripción: si la búsqueda no las entrega, así se sabe que un cobro falló */
    private array $noticed = [];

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
        RejectedKeys::forget(self::MERCADOPAGO);

        return ['name' => $account['name'], 'currency' => $account['currency'], 'test' => $account['test']];
    }

    public function createSubscription(BillingSubscription $subscription, string $returnUrl): array
    {
        $recurring = [
            'frequency' => $subscription->months, 'frequency_type' => 'months',
            'transaction_amount' => self::amount((string) $subscription->amount, $subscription->currency), 'currency_id' => $subscription->currency,
        ];
        // Con una fecha que ya pasó la rechaza. Sin fecha, cobra al autorizar.
        if ($subscription->start_at !== null && $subscription->start_at->greaterThan(now()->addMinute())) {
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
                'cancelled', 'finished' => GatewaySubscription::ENDED,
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
        [$rows, $complete] = $this->installments((string) $subscription->external_id);
        if (! $complete) {
            $rows = [...$rows, ...array_values($this->noticed[(string) $subscription->external_id] ?? [])];
        }
        foreach ($rows as $row) {
            $charge = is_array($row) ? self::mapCharge($row) : null;
            if ($charge !== null && ($charge->at === null || $charge->at->greaterThanOrEqualTo($since))) {
                $charges[] = $charge;
            }
        }
        if (! $complete) {
            $charges = [...$charges, ...$this->approvedPayments($subscription, $since)];
        }
        $this->noticed = [];
        usort($charges, fn (GatewayCharge $a, GatewayCharge $b) => ($a->at?->getTimestamp() ?? 0) <=> ($b->at?->getTimestamp() ?? 0));

        return $charges;
    }

    /**
     * Las cuotas de una suscripción y si llegaron todas.
     *
     * @return array{0: list<mixed>, 1: bool}
     */
    private function installments(string $id): array
    {
        $rows = [];
        try {
            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $data = $this->call(fn () => $this->http()->get(self::BASE.'/authorized_payments/search', ['preapproval_id' => $id, 'limit' => 15, 'offset' => count($rows)]));
                $found = array_values((array) ($data['results'] ?? []));
                // Se avanza con lo que llegó, no con lo que se pidió: puede traer menos por página.
                $rows = [...$rows, ...$found];
                if ($found === [] || count($rows) >= self::total($data)) {
                    break;
                }
            }

            return [$rows, true];
        } catch (BillingGatewayException $e) {
            if ($e->reason !== 'rejected') {
                throw $e;
            }
        }
        try {
            $data = $this->call(fn () => $this->http()->get(self::BASE.'/authorized_payments/search', ['preapproval_id' => $id]));
            $rows = array_values((array) ($data['results'] ?? []));

            return [$rows, count($rows) >= self::total($data)];
        } catch (BillingGatewayException $e) {
            if ($e->reason !== 'rejected') {
                throw $e;
            }

            return [[], false];
        }
    }

    /**
     * Cuando Mercado Pago no entrega las cuotas: los pagos de la suscripción que entraron (o se devolvieron). Van con el id del
     * pago; si la cuota aparece después, `RecordSubscriptionCharge` sabe que es el mismo.
     *
     * @return list<GatewayCharge>
     */
    private function approvedPayments(BillingSubscription $subscription, CarbonImmutable $since): array
    {
        $found = [];
        foreach ($this->paymentsOf($subscription->publicId(), $since) as $payment) {
            if ($payment->approved() || $payment->status === GatewayCharge::REVERSED) {
                $found[] = $payment;
            }
        }

        return $found;
    }

    /** @return list<GatewayCharge> los pagos con esa referencia, del más nuevo al más viejo */
    private function paymentsOf(string $reference, CarbonImmutable $since): array
    {
        $data = $this->call(fn () => $this->http()->get(self::BASE.'/v1/payments/search', [
            'external_reference' => $reference, 'sort' => 'date_created', 'criteria' => 'desc',
            'range' => 'date_created', 'begin_date' => self::ago($since), 'end_date' => 'NOW', 'limit' => 30,
        ]));
        $found = [];
        foreach ((array) ($data['results'] ?? []) as $row) {
            $payment = is_array($row) ? self::mapPayment($row) : null;
            if ($payment !== null && $payment->reference === $reference) {
                $found[] = $payment;
            }
        }

        return $found;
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
            // Solo el aviso nuevo, el que viene firmado (sin esto manda también la copia vieja).
            'notification_url' => BillingUrls::webhook(self::MERCADOPAGO).'?source_news=webhooks',
            'expires' => true,
            'expiration_date_from' => self::date(CarbonImmutable::now()->subMinute()),
            'expiration_date_to' => self::date(CarbonImmutable::now()->addDays(self::CHECKOUT_DAYS)),
            // Lo que la persona lee en el extracto de su tarjeta: si no lo reconoce, reclama el cobro.
            'statement_descriptor' => self::statement(),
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
        return array_reverse($this->paymentsOf($invoice->publicId(), CarbonImmutable::now()->subDays(30)));
    }

    public function payment(string $id): ?GatewayCharge
    {
        $data = $this->call(fn () => $this->http()->get(self::BASE.'/v1/payments/'.rawurlencode($id)), allowMissing: true);

        return $data === null ? null : self::mapPayment($data);
    }

    public function subscriptionOfCharge(string $chargeId): ?string
    {
        $data = $this->call(fn () => $this->http()->get(self::BASE.'/authorized_payments/'.rawurlencode($chargeId)), allowMissing: true);

        $of = is_string($data['preapproval_id'] ?? null) ? $data['preapproval_id'] : null;
        if ($data !== null && $of !== null) {
            $this->noticed[$of][$chargeId] = $data;
        }

        return $of;
    }

    public function subscriptionOfPayment(GatewayCharge $payment): ?string
    {
        if ($payment->subscriptionId !== null || ! $payment->recurring) {
            return $payment->subscriptionId;
        }
        // La cuenta puede cobrar otras suscripciones que no son nuestras: se pregunta una sola vez por cada pago.
        $key = 'igr:billing:mercadopago:payment-of:'.$payment->id;
        $known = Cache::get($key);
        if (is_string($known)) {
            return $known !== '' ? $known : null;
        }
        $data = $this->call(fn () => $this->http()->get(self::BASE.'/authorized_payments/search', ['payment_id' => $payment->id]), allowMissing: true) ?? [];
        $found = is_string($data['results'][0]['preapproval_id'] ?? null) ? $data['results'][0]['preapproval_id'] : null;
        Cache::put($key, (string) $found, now()->addDays(3));

        return $found;
    }

    public function changedPayments(CarbonImmutable $since): iterable
    {
        $offset = 0;
        for ($page = 0; $page < self::MAX_CHANGED_PAGES; $page++) {
            $data = $this->call(fn () => $this->http()->get(self::BASE.'/v1/payments/search', [
                'range' => 'date_last_updated', 'begin_date' => self::ago($since), 'end_date' => 'NOW',
                'sort' => 'date_last_updated', 'criteria' => 'asc', 'limit' => 50, 'offset' => $offset,
            ]));
            $rows = (array) ($data['results'] ?? []);
            foreach ($rows as $row) {
                $payment = is_array($row) ? self::mapPayment($row) : null;
                if ($payment !== null) {
                    yield $payment;
                }
            }
            $offset += count($rows);
            if ($rows === [] || $offset >= self::total($data)) {
                return;
            }
        }
    }

    public function chargebackPayments(string $id): array
    {
        $data = $this->call(fn () => $this->http()->withHeaders(['X-Caller-Id' => (string) ($this->account()['id'] ?? '')])->get(self::BASE.'/v1/chargebacks/'.rawurlencode($id)), allowMissing: true);

        return array_values(array_map(fn (int|string $payment) => (string) $payment, array_filter((array) ($data['payments'] ?? []), fn (mixed $p) => is_int($p) || is_string($p))));
    }

    public function closeCheckout(string $checkoutId): void
    {
        $this->call(fn () => $this->http()->put(self::BASE.'/checkout/preferences/'.rawurlencode($checkoutId), [
            'expires' => true, 'expiration_date_to' => self::date(CarbonImmutable::now()),
        ]), allowMissing: true);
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
            'topic_chargebacks_wh' => GatewayEvent::CHARGEBACK,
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
            paymentId: isset($payment['id']) ? (string) $payment['id'] : null, detail: self::detail($payment), recurring: true,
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
        $amount = (float) ($row['transaction_amount'] ?? 0);
        $refunded = (float) ($row['transaction_amount_refunded'] ?? 0);
        $of = $row['metadata']['preapproval_id'] ?? $row['point_of_interaction']['transaction_data']['subscription_id'] ?? null;

        return new GatewayCharge(
            id: (string) $row['id'],
            status: match ((string) ($row['status'] ?? '')) {
                // Devuelto en partes hasta completar el valor: ya no queda nada.
                'approved' => $amount > 0 && $refunded >= $amount - 0.01 ? GatewayCharge::REVERSED : GatewayCharge::APPROVED,
                'rejected', 'cancelled' => GatewayCharge::REJECTED,
                'refunded', 'charged_back' => GatewayCharge::REVERSED,
                default => GatewayCharge::PENDING,
            },
            amount: (string) ($row['transaction_amount'] ?? '0'), currency: strtoupper((string) ($row['currency_id'] ?? '')),
            at: self::parse($row['date_approved'] ?? $row['date_created'] ?? null), paymentId: (string) $row['id'],
            method: $method !== '' ? mb_substr($method, 0, 32) : null,
            reference: is_string($row['external_reference'] ?? null) ? $row['external_reference'] : null,
            refunded: number_format($refunded, 2, '.', ''), detail: self::detail($row), subscriptionId: is_string($of) && $of !== '' ? $of : null,
            recurring: ($row['operation_type'] ?? null) === 'recurring_payment',
        );
    }

    /** @param array<mixed> $payment */
    private static function detail(array $payment): ?string
    {
        $detail = $payment['status_detail'] ?? null;

        return is_string($detail) && preg_match('/^[a-z0-9_]{1,64}$/', $detail) === 1 ? $detail : null;
    }

    /** @param array<mixed> $data */
    private static function total(array $data): int
    {
        return is_array($data['paging'] ?? null) ? (int) ($data['paging']['total'] ?? 0) : 0;
    }

    /**
     * El país y la moneda de la cuenta: se guardan unos días para no preguntar en cada pantalla.
     *
     * @return array{id: string|null, name: string|null, currency: string|null, test: bool}
     */
    private function account(): array
    {
        $unknown = ['id' => null, 'name' => null, 'currency' => null, 'test' => false];
        $token = self::token();
        if ($token === null) {
            return $unknown;
        }
        $cached = Cache::get(self::accountKey($token));
        if (! is_array($cached)) {
            try {
                $this->verify();
            } catch (BillingGatewayException) {
                Cache::put(self::accountKey($token), $unknown, now()->addMinutes(5));
            }
            $cached = Cache::get(self::accountKey($token));
        }

        /** @var array{id: string|null, name: string|null, currency: string|null, test: bool} */
        return is_array($cached) ? $cached + $unknown : $unknown;
    }

    /**
     * @param  array<mixed>  $me
     * @return array{id: string|null, name: string|null, currency: string, test: bool}|null
     */
    private static function accountFrom(array $me): ?array
    {
        $site = MercadoPagoGateway::SITES[(string) ($me['site_id'] ?? '')] ?? null;

        return $site === null ? null : [
            'id' => isset($me['id']) ? (string) $me['id'] : null,
            'name' => is_string($me['nickname'] ?? null) ? $me['nickname'] : null,
            'currency' => $site[1],
            // Las suscripciones se prueban con el token de producción de un usuario de prueba.
            'test' => str_starts_with((string) self::token(), 'TEST-') || in_array('test_user', (array) ($me['tags'] ?? []), true),
        ];
    }

    private static function accountKey(string $token): string
    {
        return 'igr:billing:mercadopago:account:'.substr(hash('sha256', $token), 0, 32);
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

    /** Una fecha como la piden las búsquedas de pagos: hace cuántos días (menos de un año). */
    private static function ago(CarbonImmutable $since): string
    {
        return 'NOW-'.min(364, max(1, (int) ceil(abs($since->diffInDays(CarbonImmutable::now()))))).'DAYS';
    }

    /** El nombre de la plataforma como cabe en el extracto: 13 letras o números. */
    private static function statement(): string
    {
        return mb_substr((string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(Str::ascii(PlatformBrandStore::name()))), 0, 13);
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
        if ($response->serverError() || $response->status() === 429) {
            throw new BillingGatewayException(__('Mercado Pago no respondió: intenta de nuevo en un momento.'), 'unreachable', $response->status());
        }
        if ($response->failed()) {
            $message = is_string($response->json('message')) ? $response->json('message') : '';
            $code = implode(' ', array_filter([$response->json('code'), $response->json('error'), $message], 'is_string'));
            $known = match (true) {
                str_contains($code, 'non_compliant') || str_contains($code, 'processing_compliance') || str_contains($code, 'rejected_by_regulations') => __('Mercado Pago todavía no deja cobrar suscripciones con esta cuenta: hay que completar la verificación de datos de la cuenta que cobra, en Mercado Pago, y volver a probar.'),
                str_contains($code, 'Both payer and collector') => __('Con una cuenta de prueba de Mercado Pago solo puede pagar otro usuario de prueba, y al revés.'),
                str_contains($code, 'different site') => __('La cuenta de Mercado Pago con ese correo es de otro país. Usa una del mismo país o paga con PayPal.'),
                default => null,
            };
            // Un token revocado responde 401 en unas direcciones y 403 en otras.
            if ($known === null && in_array($response->status(), [401, 403], true)) {
                RejectedKeys::remember(self::MERCADOPAGO);
                throw new BillingGatewayException(__('Mercado Pago no aceptó el Access Token de la plataforma. Copia el de producción (Tus integraciones → la aplicación → Credenciales → Producción) y pégalo en Plataforma → Ajustes → Cobros en línea.'), 'invalid_keys', $response->status());
            }
            throw new BillingGatewayException($known ?? ($message !== '' ? mb_substr($message, 0, 160) : __('Mercado Pago respondió con un error (:status).', ['status' => $response->status()])), 'rejected', $response->status());
        }
        $data = $response->json();

        return is_array($data) ? $data : [];
    }
}
