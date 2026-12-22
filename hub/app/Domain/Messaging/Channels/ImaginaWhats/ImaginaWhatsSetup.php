<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\ImaginaWhats;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ContactLinkToken;
use App\Support\Phone\Phone;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Conectar Imagina Whats (M07, cumplimiento.md §5.2):
 *
 * - `inspect`: con la clave de API, qué cuenta es, qué permisos le faltan (`igr-messaging.imagina_whats.abilities`
 *   y, aparte, los opcionales) y qué números de WhatsApp puede usar.
 * - `registerWebhook`: el webhook firmado que avisa al hub de los mensajes entrantes, los estados y las bajas. No
 *   duplica: si ya hay uno con la URL de la cuenta, lo reutiliza con un secreto nuevo (el anterior no se puede leer).
 *   Guarda `webhook_id` y `webhook_secret` cifrados y manda un `webhook.test`. «Revisar» en la tarjeta del número lo
 *   vuelve a correr (0.43.1): «Comprobar conexión» y «Volver a intentar».
 * - `forget`: al desconectar, borra el webhook en Imagina Whats (si falla, el hub responde 410 y allá se apaga solo).
 * - A mano (0.43.1): si el plan o la clave no dejan crearlo por la API, el dueño lo crea en Imagina Whats con la URL
 *   y los eventos que le muestra la tarjeta y pega aquí el secreto (`useManualWebhook`). Ese webhook no se toca al
 *   revisar (`isManual`): rotarle el secreto lo dejaría sin firmar lo que el dueño configuró.
 * - `markSeen` / `lastSeen`: cuándo llegó el último aviso firmado (incluida la prueba), para que la tarjeta diga si de
 *   verdad está recibiendo.
 */
final class ImaginaWhatsSetup
{
    /** `webhook_id` de un webhook creado a mano en Imagina Whats (no tiene ID nuestro que borrar ni rotar). */
    public const MANUAL_ID = 'manual';

    /** Días que se recuerda el último aviso recibido. */
    private const SEEN_DAYS = 30;

    /**
     * `optional_missing` (0.36.4): los permisos opcionales que no tiene (`igr-messaging.imagina_whats.optional_abilities`);
     * sin ellos se conecta igual.
     *
     * @return array{workspace: string|null, credits: float|null, missing: list<string>, optional_missing: list<string>, numbers: list<array{id: int, phone: string|null, name: string|null, status: string, enabled: bool}>}
     */
    public function inspect(string $apiKey, string $country): array
    {
        $client = new ImaginaWhatsClient($apiKey);
        $me = $client->me();
        $abilities = is_array($me['token']['abilities'] ?? null) ? array_values(array_filter($me['token']['abilities'], 'is_string')) : [];
        $all = in_array('*', $abilities, true);
        $missing = $all ? [] : array_values(array_diff((array) config('igr-messaging.imagina_whats.abilities'), $abilities));
        $optionalMissing = $all ? [] : array_values(array_diff((array) config('igr-messaging.imagina_whats.optional_abilities'), $abilities));
        $numbers = [];
        if (! in_array('wa.accounts.view', $missing, true)) {
            foreach ($client->waAccounts() as $row) {
                if (! is_numeric($row['id'] ?? null) || ($row['status'] ?? null) === 'deleted') {
                    continue;
                }
                $phone = is_string($row['phone'] ?? null) ? Phone::toE164($row['phone'], $country) : null;
                $numbers[] = [
                    'id' => (int) $row['id'],
                    'phone' => $phone,
                    'name' => is_string($row['label'] ?? null) && $row['label'] !== '' ? $row['label'] : (is_string($row['display_name'] ?? null) ? $row['display_name'] : null),
                    'status' => is_string($row['status'] ?? null) ? $row['status'] : 'unknown',
                    'enabled' => (bool) ($row['is_enabled'] ?? true),
                ];
            }
        }

        return [
            'workspace' => is_string($me['workspace']['name'] ?? null) ? $me['workspace']['name'] : null,
            'credits' => is_numeric($me['credits']['balance'] ?? null) ? (float) $me['credits']['balance'] : null,
            'missing' => $missing,
            'optional_missing' => $optionalMissing,
            'numbers' => $numbers,
        ];
    }

    /**
     * El webhook de la cuenta en Imagina Whats; devuelve el problema en palabras o null si quedó listo.
     *
     * 0.43.1: el secreto se lee venga como venga (`ImaginaWhatsClient::webhookReply`). Si rotar el de un webhook que ya
     * existía no lo devuelve, ese webhook se borra (su secreto de antes ya no vale) y se crea otro; si crear devuelve el
     * webhook sin secreto, se pide uno nuevo, y si tampoco llega, se borra lo creado para no dejarlo firmando con un
     * secreto que nadie conoce. Los webhooks repetidos con la misma URL (de intentos anteriores) también se borran.
     * Lo que no se pudo leer queda en el log `igr.imagina_whats.webhook_reply` con el código y los nombres de los
     * campos, nunca sus valores.
     */
    public function registerWebhook(ChannelAccount $account): ?string
    {
        $client = ImaginaWhatsClient::for($account);
        if ($client === null) {
            return __('Falta la clave de API de Imagina Whats.');
        }
        $url = self::webhookUrl($account);
        $events = array_values((array) config('igr-messaging.imagina_whats.events'));
        $name = __('Imagina Growth');
        $stamp = (string) Str::ulid();
        try {
            $same = array_values(array_filter($client->webhooks(), fn (array $w) => is_numeric($w['id'] ?? null) && self::sameUrl($w['url'] ?? null, $url)));
            $hook = null;
            if ($same !== []) {
                $existing = array_shift($same);
                $id = (int) $existing['id'];
                $client->updateWebhook($id, $name, $url, $events, self::idempotencyKey('update', $account, $id, $stamp));
                $reply = $client->rotateWebhookSecret($id, self::idempotencyKey('rotate', $account, $id, $stamp));
                if ($reply['secret'] !== null) {
                    $hook = ['id' => $id, 'secret' => $reply['secret'], 'active' => ($existing['is_active'] ?? true) !== false];
                } else {
                    self::unread($account, 'rotate', $reply);
                    $this->drop($client, $id);
                }
            }
            $hook ??= $this->create($client, $account, $name, $url, $events, $stamp);
            if (is_string($hook)) {
                return $hook;
            }
            if (! $hook['active']) {
                $client->activateWebhook($hook['id']);
            }
            foreach ($same as $other) {
                if ((int) $other['id'] !== $hook['id']) {
                    $this->drop($client, (int) $other['id']);
                }
            }
            $account->mergeConfig(['webhook_id' => (string) $hook['id'], 'webhook_secret' => $hook['secret']]);
            $account->save();
        } catch (ImaginaWhatsError $e) {
            Log::warning('igr.imagina_whats.webhook_failed', ['account' => $account->publicId(), 'code' => $e->errorCode, 'status' => $e->status]);

            return __('No se pudo registrar el aviso de mensajes entrantes en Imagina Whats: :msg', ['msg' => $e->human()]);
        }
        try {
            $client->testWebhook($hook['id']);
        } catch (Throwable) {
            // La prueba es opcional (máximo 10 por minuto): los mensajes reales llegan igual.
        }

        return null;
    }

    /**
     * @param  list<string>  $events
     * @return array{id: int, secret: string, active: bool}|string el webhook nuevo o el problema en palabras
     */
    private function create(ImaginaWhatsClient $client, ChannelAccount $account, string $name, string $url, array $events, string $stamp): array|string
    {
        $reply = $client->createWebhook($name, $url, $events, 'igr-webhook-'.$account->publicId().'-'.$stamp);
        if ($reply['id'] === null) {
            self::unread($account, 'create', $reply);

            return __('Imagina Whats no devolvió el aviso de mensajes entrantes que se acaba de crear (:detail). Si vuelve a pasar, revisa en Imagina Whats que el plan de esa cuenta incluya los webhooks.', ['detail' => self::detail($reply)]);
        }
        $secret = $reply['secret'];
        if ($secret === null) {
            self::unread($account, 'create', $reply);
            $rotated = $client->rotateWebhookSecret($reply['id'], self::idempotencyKey('rotate', $account, $reply['id'], $stamp));
            $secret = $rotated['secret'];
            if ($secret === null) {
                self::unread($account, 'rotate', $rotated);
                $this->drop($client, $reply['id']);

                return __('Imagina Whats creó el aviso de mensajes entrantes pero no devolvió su secreto (:detail).', ['detail' => self::detail($rotated)]);
            }
        }

        return ['id' => $reply['id'], 'secret' => $secret, 'active' => $reply['active'] !== false];
    }

    /**
     * Una clave por acción (revisión 2026-12): la acción, la cuenta, el webhook y la vuelta (`$stamp`, una por cada
     * «Comprobar conexión»). Rotar el webhook que ya estaba y, si no dio el secreto, el que se acaba de crear son dos
     * peticiones distintas: con la misma clave Imagina Whats responde 409 `idempotency_conflict`.
     */
    public static function idempotencyKey(string $action, ChannelAccount $account, int $webhookId, string $stamp): string
    {
        return 'igr-'.$action.'-'.$account->publicId().'-'.$webhookId.'-'.$stamp;
    }

    private function drop(ImaginaWhatsClient $client, int $id): void
    {
        try {
            $client->deleteWebhook($id);
        } catch (ImaginaWhatsError $e) {
            if ($e->status !== 404) {
                throw $e;
            }
        }
    }

    /**
     * Imagina Whats apaga el aviso (webhook) después de 20 fallas seguidas (0.77.0), por ejemplo si la plataforma estuvo
     * apagada un rato: se vuelve a encender. Si lo borraron se crea otro, salvo que el dueño lo haya hecho a mano.
     */
    public function keepWebhookOn(ChannelAccount $account, ImaginaWhatsClient $client): void
    {
        $url = self::webhookUrl($account);
        $id = $account->credential('webhook_id');
        $mine = array_values(array_filter($client->webhooks(), fn (array $w) => is_numeric($w['id'] ?? null) && self::sameUrl($w['url'] ?? null, $url)));
        $hook = array_values(array_filter($mine, fn (array $w) => (string) $w['id'] === $id))[0] ?? ($id === self::MANUAL_ID ? $mine[0] ?? null : null);
        if ($hook !== null) {
            if (($hook['is_active'] ?? true) === false) {
                $client->activateWebhook((int) $hook['id']);
                Log::warning('igr.imagina_whats.webhook_reactivated', ['account' => $account->id]);
            }

            return;
        }
        if ($id !== null && $id !== self::MANUAL_ID && Cache::add(RedisKey::for($account->workspace_id, 'iw:webhook_again:'.$account->id), 1, now()->addHours(6))) {
            $account->forceFill(['last_error' => $this->registerWebhook($account)])->save();
        }
    }

    /** @param array{status: int, keys: list<string>} $reply */
    private static function unread(ChannelAccount $account, string $step, array $reply): void
    {
        Log::warning('igr.imagina_whats.webhook_reply', ['account' => $account->publicId(), 'step' => $step, 'status' => $reply['status'], 'keys' => $reply['keys']]);
    }

    /**
     * Lo que llegó, sin valores: «respuesta 200 sin datos» o «respuesta 201 con data.id, data.url».
     *
     * @param  array{status: int, keys: list<string>}  $reply
     */
    private static function detail(array $reply): string
    {
        return $reply['keys'] === []
            ? __('respuesta :status sin datos', ['status' => $reply['status']])
            : __('respuesta :status con :keys', ['status' => $reply['status'], 'keys' => implode(', ', array_slice($reply['keys'], 0, 8))]);
    }

    private static function sameUrl(mixed $a, string $b): bool
    {
        return is_string($a) && rtrim($a, '/') === rtrim($b, '/');
    }

    public function forget(ChannelAccount $account): void
    {
        $client = ImaginaWhatsClient::for($account);
        $id = $account->credential('webhook_id');
        if ($client === null || $id === null || ! ctype_digit($id)) {
            return;
        }
        try {
            $client->deleteWebhook((int) $id);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Guarda el secreto de un webhook que el dueño creó a mano en Imagina Whats. */
    public function useManualWebhook(ChannelAccount $account, string $secret): void
    {
        $account->mergeConfig(['webhook_id' => self::MANUAL_ID, 'webhook_secret' => trim($secret)]);
        $account->forceFill(['last_error' => null])->save();
        Cache::forget(self::seenKey($account));
        Cache::forget(self::seenKey($account).':lock');
    }

    public static function isManual(ChannelAccount $account): bool
    {
        return $account->credential('webhook_id') === self::MANUAL_ID;
    }

    /**
     * ¿El Imagina Whats de esta conexión tiene más números? (0.75.0) Pueden ser de otro negocio (una agencia con todos sus
     * clientes en el mismo). Si no se puede saber, no: una baja de más hace menos daño que ignorarla.
     */
    public static function hasOtherNumbers(ChannelAccount $account): bool
    {
        return Cache::remember(RedisKey::for($account->workspace_id, 'iw:many_numbers:'.$account->id), now()->addMinutes(30), function () use ($account): int {
            try {
                return count(ImaginaWhatsClient::for($account)?->waAccounts() ?? []);
            } catch (ImaginaWhatsError) {
                return 0;
            }
        }) > 1;
    }

    /** Desde el receptor, con la firma ya verificada: como mucho una escritura por minuto. */
    public static function markSeen(ChannelAccount $account): void
    {
        $key = self::seenKey($account);
        if (Cache::add($key.':lock', 1, 60)) {
            Cache::put($key, now()->toIso8601String(), now()->addDays(self::SEEN_DAYS));
        }
    }

    public static function lastSeen(ChannelAccount $account): ?string
    {
        $value = Cache::get(self::seenKey($account));

        return is_string($value) ? $value : null;
    }

    private static function seenKey(ChannelAccount $account): string
    {
        return RedisKey::for((string) $account->workspace_id, 'iw:webhook_seen:'.$account->id);
    }

    public static function webhookUrl(ChannelAccount $account): string
    {
        return ContactLinkToken::base().'/webhooks/imagina-whats/'.$account->publicId();
    }
}
