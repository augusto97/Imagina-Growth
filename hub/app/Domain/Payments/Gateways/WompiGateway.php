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
 *
 * Revisión con la documentación (0.69.9):
 * - La llave privada se prueba con la búsqueda de transacciones (`GET /transactions?reference=…`, «Requiere LLAVE
 *   PRIVADA»): responde 200 con una buena y 401 con una mala. Una transacción por ID responde 404 a una llave mala.
 * - Al conectar, la llave privada tiene que ser del comercio de la pública: un enlace de prueba que vence en
 *   `PROBE_MINUTES` y se desactiva enseguida dice de qué comercio es (`merchant_public_key`); cada enlace de verdad lo
 *   vuelve a revisar.
 * - Un evento firmado cuya transacción no se puede consultar (404 o una llave que Wompi ya no acepta) es
 *   `lookup_failed`: el aviso responde 503 y Wompi lo repite (hasta 3 veces en 24 horas); antes se perdía con un 200.
 * - `find` busca las transacciones aprobadas desde que se creó el enlace hasta que venció (`GET /transactions` por
 *   fechas, `SEARCH_PAGE_SIZE` por página, hasta `SEARCH_PAGES` páginas) y toma la de ese enlace (`payment_link_id`).
 * - `cancel` desactiva el enlace (`PATCH /payment_links/{id}` con `{"active": false}`).
 * - Un 422 dice qué campo falló (`error.messages`).
 *
 * El enlace de una cita (0.79.0) vuelve a su página con `redirect_url`. La documentación no trae cómo quitar el efectivo de un
 * enlace: si alguien paga así, el pago llega tarde y la agenda le busca hora (`ConfirmPaidHold`).
 */
final class WompiGateway implements PaymentGateway
{
    public const PRODUCTION = 'https://production.wompi.co/v1';

    public const SANDBOX = 'https://sandbox.wompi.co/v1';

    public const CHECKOUT = 'https://checkout.wompi.co/l/';

    /** Minutos que vive el enlace de prueba que dice de qué comercio es la llave privada (se desactiva enseguida). */
    public const PROBE_MINUTES = 10;

    /** Transacciones por página al buscar las de un enlace (el ejemplo de la documentación). */
    public const SEARCH_PAGE_SIZE = 50;

    /** Páginas que se revisan como mucho al buscar las de un enlace. */
    public const SEARCH_PAGES = 10;

    /** Los campos de un 422 en palabras (`error.messages`). */
    private const FIELDS = [
        'name' => 'nombre', 'description' => 'descripción', 'amount_in_cents' => 'monto', 'currency' => 'moneda',
        'expires_at' => 'vencimiento', 'sku' => 'referencia', 'single_use' => 'uso único', 'active' => 'estado',
    ];

    public function verify(array $credentials, bool $checkMerchant = true): VerifiedAccount
    {
        $public = trim((string) ($credentials['public_key'] ?? ''));
        $private = trim((string) ($credentials['private_key'] ?? ''));
        $events = trim((string) ($credentials['events_secret'] ?? ''));
        $mode = self::modeOf($public);
        if ($mode === null || ! preg_match('/^pub_(prod|test)_[A-Za-z0-9]{8,120}$/', $public)) {
            throw new PaymentGatewayException((string) __('La llave pública de Wompi empieza por pub_prod_ (o pub_test_ para pruebas). Está en Mi cuenta → Secretos para integración técnica.'), 'invalid_keys');
        }
        if (! preg_match('/^prv_'.($mode === 'production' ? 'prod' : 'test').'_[A-Za-z0-9]{8,120}$/', $private)) {
            throw new PaymentGatewayException((string) __('La llave privada de Wompi empieza por prv_prod_ y debe ser del mismo ambiente que la pública.'), 'invalid_keys');
        }
        if (! preg_match('/^'.($mode === 'production' ? 'prod' : 'test').'_events_[A-Za-z0-9]{8,120}$/', $events)) {
            throw new PaymentGatewayException((string) __('El secreto de eventos de Wompi empieza por prod_events_ (Mi cuenta → Secretos para integración técnica).'), 'invalid_keys');
        }
        $base = $mode === 'production' ? self::PRODUCTION : self::SANDBOX;
        // El comercio de la llave pública (`/merchants/info` con `x-merchant-public-key`; `/merchants/{llave}` quedó sin
        // soporte desde el 31 de octubre de 2026).
        $info = $this->call(fn () => $this->http(null)->withHeaders(['x-merchant-public-key' => $public])->get($base.'/merchants/info'), allowMissing: true);
        if ($info === null) {
            throw new PaymentGatewayException((string) __('Wompi no reconoce esa llave pública. Cópiala completa en Mi cuenta → Secretos para integración técnica.'), 'invalid_keys');
        }
        $merchant = is_array($info['data'] ?? null) ? $info['data'] : [];
        // La llave privada se prueba con la búsqueda de transacciones, que la pide: 200 (lista vacía) con una buena y 401
        // con una mala. La referencia es al azar para no traer pagos de verdad.
        $this->call(fn () => $this->http($private)->get($base.'/transactions', ['reference' => 'igr-check-'.bin2hex(random_bytes(6))]));
        if ($checkMerchant) {
            $this->sameMerchant($base, $public, $private);
        }
        $currencies = array_map('strtoupper', array_map('strval', (array) ($merchant['accepted_currencies'] ?? ['COP'])));

        return new VerifiedAccount(
            externalId: (string) ($merchant['id'] ?? ''),
            name: is_string($merchant['name'] ?? null) ? (string) $merchant['name'] : (is_string($merchant['legal_name'] ?? null) ? (string) $merchant['legal_name'] : null),
            currency: in_array('COP', $currencies, true) ? 'COP' : ($currencies[0] ?? 'COP'), country: 'CO', mode: $mode,
        );
    }

    public function createLink(PaymentAccount $account, PaymentLink $link, string $notifyUrl, ?string $returnUrl = null): array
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
        ] + ($returnUrl !== null && str_starts_with($returnUrl, 'https://') ? ['redirect_url' => $returnUrl] : [])))['data'] ?? []);
        $id = $data['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new PaymentGatewayException((string) __('Wompi no devolvió el enlace.'));
        }
        // Una llave privada de otro comercio crea el enlace en ese comercio: el pago le llegaría a otro y el aviso a su URL.
        $public = $account->credential('public_key');
        if ($public !== null && self::otherMerchant($data, $public)) {
            $this->deactivate($base, $private, $id);
            throw self::mismatch();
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
        // El evento ya pasó el checksum con el secreto de este comercio: la transacción existe. Si todavía no se puede ver
        // (404) o Wompi ya no acepta la llave (401 o 403), se responde 503 para que Wompi lo repita mientras tanto.
        try {
            $payment = $this->transaction($account, $id);
        } catch (PaymentGatewayException $e) {
            if ($e->reason !== 'invalid_keys') {
                throw $e;
            }
            $payment = null;
        }
        if ($payment === null) {
            throw new PaymentGatewayException((string) __('Wompi avisó un pago que todavía no se puede consultar: se espera a que Wompi lo repita.'), 'lookup_failed');
        }

        return $payment;
    }

    public function find(PaymentAccount $account, PaymentLink $link): ?GatewayPayment
    {
        return $this->approvedPayments($account, $link)[0] ?? null;
    }

    public function approvedPayments(PaymentAccount $account, PaymentLink $link): array
    {
        return array_values(array_filter($this->transactions($account, $link, 'APPROVED'), fn (GatewayPayment $p) => $p->approved()));
    }

    public function processing(PaymentAccount $account, PaymentLink $link): bool
    {
        foreach ($this->transactions($account, $link, 'PENDING') as $payment) {
            if ($payment->status === 'pending') {
                return true;
            }
        }

        return false;
    }

    /**
     * Las transacciones del enlace en ese estado.
     *
     * @param  'APPROVED'|'PENDING'  $status
     * @return list<GatewayPayment>
     */
    private function transactions(PaymentAccount $account, PaymentLink $link, string $status): array
    {
        if ($link->external_id === null || $link->external_id === '') {
            return [];
        }
        $base = self::base($account);
        $private = $this->key($account, 'private_key');
        $now = now()->toImmutable()->utc();
        $created = ($link->created_at ?? $now)->toImmutable()->utc();
        // Un enlace de un solo uso no se puede pagar después de vencer: se busca hasta que venció (o hasta hoy).
        $until = ($link->expires_at ?? $now)->toImmutable()->utc()->min($now)->max($created);
        $found = [];
        for ($page = 1; $page <= self::SEARCH_PAGES; $page++) {
            // Las fechas van sin hora: se toma desde el día anterior hasta el siguiente para no perder un pago por la zona.
            $data = $this->call(fn () => $this->http($private)->get($base.'/transactions', [
                'from_date' => $created->subDay()->toDateString(), 'until_date' => $until->addDay()->toDateString(),
                'status' => $status, 'page' => $page, 'page_size' => self::SEARCH_PAGE_SIZE, 'order_by' => 'created_at', 'order' => 'DESC',
            ]));
            $rows = is_array($data['data'] ?? null) ? array_values($data['data']) : [];
            foreach ($rows as $row) {
                $payment = is_array($row) ? self::map($row) : null;
                if ($payment !== null && $payment->linkExternalId === $link->external_id) {
                    $found[$payment->id] = $payment;
                }
            }
            if (count($rows) < self::SEARCH_PAGE_SIZE) {
                break;
            }
        }

        return array_values($found);
    }

    public function cancel(PaymentAccount $account, PaymentLink $link): void
    {
        if ($link->external_id === null || $link->external_id === '') {
            return;
        }
        $external = $link->external_id;
        $private = $this->key($account, 'private_key');
        $this->call(fn () => $this->http($private)->patch(self::base($account).'/payment_links/'.rawurlencode($external), ['active' => false]), allowMissing: true);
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

    /**
     * Al conectar: la llave privada tiene que ser del comercio de la pública. Wompi no tiene una consulta con la llave
     * privada que diga de qué comercio es; un enlace de pago sí (`merchant_public_key`). Se crea uno de prueba sin monto que
     * vence en `PROBE_MINUTES` y se desactiva enseguida. Si el enlace de prueba falla por otra cosa que las llaves, no
     * frena la conexión: el primer enlace de verdad lo vuelve a revisar (`createLink`).
     */
    private function sameMerchant(string $base, string $public, string $private): void
    {
        try {
            $data = (array) ($this->call(fn () => $this->http($private)->post($base.'/payment_links', [
                'name' => (string) __('Prueba de conexión'),
                'description' => (string) __('Revisión de las llaves al conectar. Este enlace se desactiva solo.'),
                'single_use' => true,
                'collect_shipping' => false,
                'currency' => 'COP',
                'expires_at' => now()->addMinutes(self::PROBE_MINUTES)->utc()->format('Y-m-d\TH:i:s\Z'),
            ]))['data'] ?? []);
        } catch (PaymentGatewayException $e) {
            if ($e->reason === 'invalid_keys') {
                throw $e;
            }

            return;
        }
        $id = $data['id'] ?? null;
        if (is_string($id) && $id !== '') {
            $this->deactivate($base, $private, $id);
        }
        if (self::otherMerchant($data, $public)) {
            throw self::mismatch();
        }
    }

    /** Desactiva un enlace sin frenar nada si falla (vence solo). */
    private function deactivate(string $base, string $private, string $id): void
    {
        try {
            $this->call(fn () => $this->http($private)->patch($base.'/payment_links/'.rawurlencode($id), ['active' => false]), allowMissing: true);
        } catch (PaymentGatewayException) {
            // El enlace vence solo.
        }
    }

    /** @param array<mixed> $data */
    private static function otherMerchant(array $data, string $public): bool
    {
        $key = $data['merchant_public_key'] ?? null;

        return is_string($key) && $key !== '' && ! hash_equals($public, $key);
    }

    private static function mismatch(): PaymentGatewayException
    {
        return new PaymentGatewayException(
            (string) __('La llave privada es de otro comercio de Wompi, no del de la llave pública: copia las dos de la misma cuenta («Mi cuenta» → «Secretos para integración técnica»).'),
            'invalid_keys', 'private_key',
        );
    }

    /** La transacción por su ID (null si Wompi responde 404). */
    private function transaction(PaymentAccount $account, string $id): ?GatewayPayment
    {
        $base = self::base($account);
        $private = $this->key($account, 'private_key');
        $data = $this->call(fn () => $this->http($private)->get($base.'/transactions/'.rawurlencode($id)), allowMissing: true);
        $row = is_array($data['data'] ?? null) ? $data['data'] : null;

        return $row !== null ? self::map($row) : null;
    }

    /** @param array<mixed> $row */
    private static function map(array $row): ?GatewayPayment
    {
        if (! isset($row['id'])) {
            return null;
        }
        $raw = (string) ($row['status'] ?? '');
        $status = match ($raw) {
            'APPROVED' => 'approved',
            'PENDING' => 'pending',
            'DECLINED', 'ERROR' => 'rejected',
            // Anulada (solo con tarjeta): estaba aprobada y se devolvió.
            'VOIDED' => GatewayPayment::REVERSED,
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
            providerStatus: $raw !== '' ? mb_substr($raw, 0, 20) : null,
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
        return $account->credential($name) ?? throw new PaymentGatewayException((string) __('Faltan las llaves de Wompi.'), 'invalid_keys');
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
            throw new PaymentGatewayException((string) __('Wompi no respondió: intenta de nuevo en un momento.'), 'unreachable');
        }
        if ($allowMissing && $response->status() === 404) {
            return null;
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new PaymentGatewayException((string) __('Wompi no aceptó las llaves: cópialas otra vez en Mi cuenta → Secretos para integración técnica, las tres de producción y del mismo comercio.'), 'invalid_keys');
        }
        if ($response->failed()) {
            $msg = self::errorText($response);
            throw new PaymentGatewayException($msg !== null ? mb_substr($msg, 0, 300) : (string) __('Wompi respondió con un error (:status).', ['status' => $response->status()]), $response->serverError() ? 'unreachable' : 'rejected');
        }
        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    /**
     * El error de Wompi en palabras: `error.reason` o, en un 422, cada campo de `error.messages` con sus mensajes
     * («monto: Debe ser mayor a 0»); si no trae nada de eso, el tipo (`error.type`).
     */
    private static function errorText(Response $response): ?string
    {
        $reason = $response->json('error.reason');
        if (is_string($reason) && trim($reason) !== '') {
            return trim($reason);
        }
        $messages = $response->json('error.messages');
        if (is_array($messages) && $messages !== []) {
            $parts = [];
            foreach ($messages as $field => $list) {
                $texts = array_values(array_filter(array_map(fn ($m) => is_scalar($m) ? trim((string) $m) : '', (array) $list), fn (string $m) => $m !== ''));
                if ($texts === []) {
                    continue;
                }
                $name = is_string($field) ? (self::FIELDS[$field] ?? str_replace('_', ' ', $field)) : null;
                $parts[] = ($name !== null && $name !== '' ? $name.': ' : '').implode(', ', $texts);
            }
            if ($parts !== []) {
                return implode('; ', $parts);
            }
        }
        $type = $response->json('error.type');

        return is_string($type) && $type !== '' ? $type : null;
    }
}
