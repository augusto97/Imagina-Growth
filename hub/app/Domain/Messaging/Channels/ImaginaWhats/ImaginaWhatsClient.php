<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\ImaginaWhats;

use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente mínimo de la API REST v1 de Imagina Whats (`{url}/api/v1`, token Bearer de la clave del cliente). La URL es
 * la de la plataforma (`igr-messaging.imagina_whats.url`), nunca la elige el cliente. Las escrituras van con
 * `Idempotency-Key` estable: un reintento repite la misma acción, no la duplica.
 *
 * @phpstan-type WebhookReply array{id: int|null, secret: string|null, active: bool|null, status: int, keys: list<string>}
 */
final class ImaginaWhatsClient
{
    public function __construct(private readonly string $apiKey) {}

    public static function for(ChannelAccount $account): ?self
    {
        $key = $account->credential('api_key');

        return $key !== null ? new self($key) : null;
    }

    /** @return array<string, mixed> `data` de GET /me (perfil, espacio de trabajo, créditos y la clave con sus `abilities`) */
    public function me(): array
    {
        return $this->data('GET', '/me');
    }

    /** @return list<array<string, mixed>> los números de WhatsApp que la clave puede ver */
    public function waAccounts(): array
    {
        return array_values(array_filter($this->data('GET', '/whatsapp/accounts?limit=100'), 'is_array'));
    }

    /**
     * GET /messages/{id} (`wa.read`): el mensaje con sus adjuntos y una URL nueva (las del webhook caducan a los 30 min y
     * pueden llegar vacías si Imagina Whats aún está bajando el archivo de WhatsApp).
     *
     * @return array<string, mixed>
     */
    public function message(string $id): array
    {
        return $this->data('GET', '/messages/'.rawurlencode($id));
    }

    /** @return array<string, mixed> */
    public function waAccount(int $id): array
    {
        return $this->data('GET', '/whatsapp/accounts/'.$id);
    }

    /**
     * POST /whatsapp/accounts/{id}/repair (`wa.accounts.manage`, 0.77.0): empieza a vincular el celular otra vez. Sin teléfono,
     * con el código QR; con teléfono, con un código de ocho letras. Los dos salen después en `waAccount` (`meta`).
     */
    public function repair(int $id, ?string $phone = null): void
    {
        $this->call('POST', '/whatsapp/accounts/'.$id.'/repair', $phone !== null ? ['login_method' => 'pairing_code', 'phone' => $phone] : ['login_method' => 'qr']);
    }

    /**
     * POST /messages/whatsapp (202). `reference` vuelve en los webhooks.
     *
     * @return array<string, mixed>
     */
    public function sendText(int $waAccountId, string $to, string $body, string $reference, string $idempotencyKey, ?int $replyTo = null): array
    {
        return $this->data('POST', '/messages/whatsapp', array_filter([
            'type' => 'text', 'to' => $to, 'body' => $body, 'wa_account_id' => $waAccountId, 'reference' => $reference, 'reply_to_message_id' => $replyTo,
        ], fn ($v) => $v !== null), $idempotencyKey);
    }

    /**
     * Un archivo por URL pública (imagen, video, audio o PDF) con su pie; el audio va sin pie.
     *
     * @return array<string, mixed>
     */
    public function sendMedia(int $waAccountId, string $to, string $url, ?string $caption, string $reference, string $idempotencyKey, ?int $replyTo = null): array
    {
        return $this->data('POST', '/messages/whatsapp', array_filter([
            'type' => 'media', 'to' => $to, 'media_url' => $url, 'body' => $caption, 'wa_account_id' => $waAccountId, 'reference' => $reference,
            'reply_to_message_id' => $replyTo,
        ], fn ($v) => $v !== null && $v !== ''), $idempotencyKey);
    }

    /**
     * GET /messages (`wa.read`): los mensajes de WhatsApp con esos filtros (`direction`, `to`, `since`…), del más nuevo
     * al más viejo, hasta `limit` (máximo 100).
     *
     * @param  array<string, scalar>  $filters
     * @return list<array<string, mixed>>
     */
    public function messages(array $filters): array
    {
        return array_values(array_filter($this->data('GET', '/messages?'.http_build_query(['channel' => 'wa'] + $filters)), 'is_array'));
    }

    /**
     * Una página de GET /messages (`wa.read`) con el cursor de la siguiente (`meta.next_cursor`, opaco), del más nuevo
     * al más viejo. Lo usa `FillImaginaWhatsNames` (0.36.3) para recorrer los entrantes de varios días.
     *
     * @param  array<string, scalar>  $filters
     * @return array{rows: list<array<string, mixed>>, next: string|null}
     */
    public function messagesPage(array $filters, ?string $cursor = null): array
    {
        $query = ['channel' => 'wa'] + $filters + ($cursor !== null ? ['cursor' => $cursor] : []);
        $json = self::decode($this->call('GET', '/messages?'.http_build_query($query)));
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $next = is_array($json['meta'] ?? null) ? ($json['meta']['next_cursor'] ?? null) : null;

        return ['rows' => array_values(array_filter($data, 'is_array')), 'next' => is_string($next) && $next !== '' ? $next : null];
    }

    /**
     * El contacto de Imagina Whats con ese teléfono (`GET /contacts/lookup?phone=`, permiso `contacts.view`; 0.36.4), o
     * null si no está. Lo usa `FillImaginaWhatsContactNames` para el nombre con el que el negocio lo guardó.
     *
     * @return array<string, mixed>|null
     */
    public function lookupContact(string $e164): ?array
    {
        try {
            $data = $this->data('GET', '/contacts/lookup?'.http_build_query(['phone' => $e164]));
        } catch (ImaginaWhatsError $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }

        return $data !== [] && ! array_is_list($data) ? $data : null;
    }

    /** @return list<array<string, mixed>> */
    public function webhooks(): array
    {
        return array_values(array_filter($this->data('GET', '/webhooks?limit=100'), 'is_array'));
    }

    /**
     * POST /webhooks (201). El `secret` se ve una sola vez.
     *
     * @param  list<string>  $events
     * @return WebhookReply
     */
    public function createWebhook(string $name, string $url, array $events, string $idempotencyKey): array
    {
        return self::webhookReply($this->call('POST', '/webhooks', ['name' => $name, 'url' => $url, 'events' => $events, 'is_active' => true], $idempotencyKey));
    }

    /**
     * PATCH /webhooks/{id}. La clave es de quien llama, una por cada «Comprobar conexión» (revisión 2026-12): una clave
     * fija por URL y eventos devolvía la respuesta guardada durante 24 h sin volver a aplicar los eventos, y con otro
     * nombre era 409 `idempotency_conflict`.
     *
     * @param  list<string>  $events
     * @return array<string, mixed>
     */
    public function updateWebhook(int $id, string $name, string $url, array $events, string $idempotencyKey): array
    {
        return $this->data('PATCH', '/webhooks/'.$id, ['name' => $name, 'url' => $url, 'events' => $events], $idempotencyKey);
    }

    /**
     * POST /webhooks/{id}/rotate-secret: el `secret` nuevo (el anterior deja de valer al instante). La clave lleva el
     * webhook: la misma clave en otra ruta es 409 `idempotency_conflict` (o, peor, la respuesta guardada de otro).
     *
     * @return WebhookReply
     */
    public function rotateWebhookSecret(int $id, string $idempotencyKey): array
    {
        return self::webhookReply($this->call('POST', '/webhooks/'.$id.'/rotate-secret', [], $idempotencyKey));
    }

    public function activateWebhook(int $id): void
    {
        $this->call('POST', '/webhooks/'.$id.'/toggle', ['is_active' => true]);
    }

    public function testWebhook(int $id): void
    {
        $this->call('POST', '/webhooks/'.$id.'/test', []);
    }

    public function deleteWebhook(int $id): void
    {
        $this->call('DELETE', '/webhooks/'.$id);
    }

    /**
     * El webhook de una respuesta de crear o rotar (0.43.1). Imagina Whats no siempre lo envuelve igual: se busca en
     * `data.webhook`, `data`, `webhook` y la raíz, y el secreto también como `signing_secret` o `webhook_secret`.
     * `keys` son los nombres de los campos que llegaron (nunca los valores), para el log y el motivo en palabras.
     *
     * @return WebhookReply
     */
    public static function webhookReply(Response $response): array
    {
        $json = self::decode($response);
        $data = $json['data'] ?? null;
        $places = array_values(array_filter([is_array($data) ? ($data['webhook'] ?? null) : null, $data, $json['webhook'] ?? null, $json], 'is_array'));
        $id = null;
        $secret = null;
        $active = null;
        foreach ($places as $place) {
            $id ??= is_numeric($place['id'] ?? null) ? (int) $place['id'] : null;
            foreach (['secret', 'signing_secret', 'webhook_secret'] as $key) {
                $secret ??= is_string($place[$key] ?? null) && $place[$key] !== '' ? $place[$key] : null;
            }
            $active ??= is_bool($place['is_active'] ?? null) ? $place['is_active'] : null;
        }

        return ['id' => $id, 'secret' => $secret, 'active' => $active, 'status' => $response->status(), 'keys' => self::keys($json)];
    }

    /**
     * @param  array<mixed>  $json
     * @return list<string> los campos de la raíz y de un nivel más (`data.id`), hasta 20
     */
    private static function keys(array $json): array
    {
        $keys = [];
        foreach ($json as $key => $value) {
            $keys[] = (string) $key;
            if (is_array($value) && ! array_is_list($value)) {
                foreach (array_keys($value) as $sub) {
                    $keys[] = $key.'.'.$sub;
                }
            }
        }

        return array_slice($keys, 0, 20);
    }

    /**
     * El cuerpo como JSON. Vacío es `[]`; lo que no es JSON (una página HTML) es `unexpected_response`: antes se leía
     * como una respuesta sin datos.
     *
     * @return array<mixed>
     */
    private static function decode(Response $response): array
    {
        $body = trim($response->body());
        if ($body === '') {
            return [];
        }
        $json = json_decode($body, true);
        if (! is_array($json)) {
            throw new ImaginaWhatsError('unexpected_response', '', $response->status(), ['content_type' => mb_substr((string) $response->header('Content-Type'), 0, 60)]);
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<mixed>
     */
    private function data(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $json = self::decode($this->call($method, $path, $body, $idempotencyKey));
        $data = $json['data'] ?? null;

        return is_array($data) ? $data : [];
    }

    /**
     * La API no redirige (0.43.1): una redirección (p. ej. a la página de entrar o de planes) no se sigue, porque el
     * cliente HTTP la seguiría como GET y leería una página como si fuera una respuesta vacía.
     *
     * @param  array<string, mixed>|null  $body
     */
    private function call(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): Response
    {
        $url = rtrim((string) config('igr-messaging.imagina_whats.url'), '/').'/api/v1'.$path;
        $request = Http::withToken($this->apiKey)->acceptJson()->withoutRedirecting()->timeout((int) config('igr-messaging.imagina_whats.timeout', 20))
            ->withHeaders($idempotencyKey !== null ? ['Idempotency-Key' => mb_substr($idempotencyKey, 0, 255)] : []);
        try {
            $response = $body !== null ? $request->send($method, $url, ['json' => (object) $body]) : $request->send($method, $url);
        } catch (ConnectionException $e) {
            throw new ImaginaWhatsError('connection', $e->getMessage());
        }
        if ($response->successful()) {
            return $response;
        }
        if ($response->redirect()) {
            // Solo el camino del destino (sin la consulta, que podría llevar datos).
            $location = (string) $response->header('Location');
            $where = (string) parse_url($location, PHP_URL_PATH);

            throw new ImaginaWhatsError('redirected', '', $response->status(), ['location' => mb_substr($where, 0, 120)]);
        }
        $error = $response->json('error');
        $error = is_array($error) ? $error : [];
        $details = is_array($error['details'] ?? null) ? $error['details'] : [];
        $retryAfter = $response->header('Retry-After') !== '' ? (int) $response->header('Retry-After') : (is_numeric($details['retry_after'] ?? null) ? (int) $details['retry_after'] : null);

        throw new ImaginaWhatsError(
            is_string($error['code'] ?? null) ? $error['code'] : 'http_'.$response->status(),
            is_string($error['message'] ?? null) ? $error['message'] : '',
            $response->status(),
            $details,
            $retryAfter,
        );
    }
}
