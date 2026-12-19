<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * La API de Infobip con la cuenta de cada cliente (0.58.0, modulos.md M07). Fuentes, consultadas el 15 dic 2026:
 *
 * - URL base propia `xxxxx.api.infobip.com` o, si la cuenta está fuera de la región de la UE, con el ID de la región
 *   `xxxxx.api-us.infobip.com` (0.69.9): https://www.infobip.com/docs/developer-resources/infrastructure/regions-and-data-centers
 * - Cabecera `Authorization: App <clave>`: https://www.infobip.com/docs/developer-resources/authentication-and-access/api-authentication
 * - Enviar `POST /sms/3/messages` (sucesor de `/sms/2/text/advanced`, que Infobip marca como reemplazado):
 *   https://www.infobip.com/docs/api/channels/sms/outbound-sms/send-message/send-sms-messages
 * - Vista previa sin enviar `POST /sms/1/preview`: es la prueba de la clave al conectar. La especificación OpenAPI le
 *   pide el permiso `sms:manage` y la clave de envío solo necesita `sms:message:send`: un 403 dice que la clave es
 *   buena y le falta ese permiso (https://www.infobip.com/docs/developer-resources/authentication-and-access/authorization-and-scopes),
 *   así que solo un 401 la rechaza (0.69.9).
 * - Saldo `GET /account/1/balance` → `{balance, currency}`, con el permiso `account-management:manage`: es opcional;
 *   sin él no se muestra el saldo y la cuenta se conecta igual.
 * - El registro de un envío `GET /sms/3/logs?messageId=` (permiso `sms:logs:read` o `sms:manage`, 48 horas): antes de
 *   repetir un envío cuya respuesta se perdió, dice si Infobip ya lo había recibido (0.69.9, `alreadyAccepted`).
 *
 * La URL base solo puede ser de Infobip (https, `*.api.infobip.com`, `*.api-<región>.infobip.com` o
 * `api.infobip.com`, sin ruta ni puerto): así el hub nunca llama a un host que elija el cliente.
 */
final class InfobipApi
{
    public const SEND_PATH = '/sms/3/messages';

    public const PREVIEW_PATH = '/sms/1/preview';

    public const BALANCE_PATH = '/account/1/balance';

    public const LOGS_PATH = '/sms/3/logs';

    /** El host genérico (cuentas de prueba y ejemplos de Infobip); el propio de cada cuenta termina en `.api.infobip.com`. */
    public const GENERIC_HOST = 'api.infobip.com';

    /** El host propio de una cuenta: `xxxxx.api.infobip.com` (UE) o `xxxxx.api-<región>.infobip.com` (fuera de la UE). */
    public const ACCOUNT_HOST = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.api(-[a-z0-9]{1,20})?\.infobip\.com$/';

    /** La URL base normalizada (`https://xxxxx.api.infobip.com`) o null si no es de Infobip. */
    public static function normalizeBaseUrl(string $input): ?string
    {
        $value = trim($input);
        if ($value === '') {
            return null;
        }
        if (! str_contains($value, '://')) {
            $value = 'https://'.$value; // Infobip la muestra sin el esquema: «xxxxx.api.infobip.com»
        }
        $parts = parse_url($value);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }
        if (isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== self::GENERIC_HOST && preg_match(self::ACCOUNT_HOST, $host) !== 1) {
            return null;
        }

        return 'https://'.$host;
    }

    public static function client(string $baseUrl, string $apiKey): PendingRequest
    {
        return Http::baseUrl($baseUrl)->withHeaders(['Authorization' => 'App '.$apiKey])->acceptJson()->asJson()
            ->timeout((int) config('igr-messaging.infobip.timeout', 15))->withoutRedirecting();
    }

    /**
     * Prueba la clave con la vista previa (no envía nada ni cuesta) y lee el saldo si la clave puede.
     *
     * @return array{amount: float|null, currency: string|null}
     *
     * @throws SmsSetupFailed
     */
    public static function check(string $baseUrl, string $apiKey): array
    {
        try {
            $preview = self::client($baseUrl, $apiKey)->post(self::PREVIEW_PATH, ['text' => 'Prueba de conexión']);
        } catch (ConnectionException) {
            throw new SmsSetupFailed('base_url', __('No pudimos conectar con Infobip en esa URL base. Revisa que sea la de tu cuenta (xxxxx.api.infobip.com).'));
        }
        if ($preview->status() === 401) {
            throw new SmsSetupFailed('api_key', __('La clave no es válida o no tiene permiso para SMS. En Infobip, dale el permiso sms:message:send.'));
        }
        if ($preview->status() === 404) {
            throw new SmsSetupFailed('base_url', __('Esa URL base no responde como Infobip. Cópiala del inicio de tu cuenta de Infobip.'));
        }
        // 403: la clave es buena y no tiene `sms:manage`, que pide la vista previa; para enviar basta `sms:message:send`.
        if (! $preview->successful() && $preview->status() !== 403) {
            throw new SmsSetupFailed('api_key', __('Infobip no respondió bien (:status). Vuelve a intentarlo en unos minutos.', ['status' => $preview->status()]));
        }

        return self::balance($baseUrl, $apiKey);
    }

    /**
     * El saldo de la cuenta, si la clave lo puede leer (si no, null: no es un error).
     *
     * @return array{amount: float|null, currency: string|null}
     */
    public static function balance(string $baseUrl, string $apiKey): array
    {
        try {
            $response = self::client($baseUrl, $apiKey)->get(self::BALANCE_PATH);
        } catch (ConnectionException) {
            return ['amount' => null, 'currency' => null];
        }
        $amount = $response->successful() ? $response->json('balance') : null;
        $currency = $response->successful() ? $response->json('currency') : null;

        return ['amount' => is_numeric($amount) ? (float) $amount : null, 'currency' => is_string($currency) && $currency !== '' ? mb_substr($currency, 0, 10) : null];
    }

    /**
     * Si Infobip ya recibió el mensaje con ese ID (el del hub), según su registro de envíos de las últimas 48 horas:
     * true si aparece, false si no, null si no se pudo saber (la clave no tiene `sms:logs:read` ni `sms:manage`, o
     * Infobip no respondió). Solo se pregunta antes de repetir un envío cuya respuesta se perdió.
     */
    public static function alreadyAccepted(string $baseUrl, string $apiKey, string $messageId): ?bool
    {
        try {
            $response = self::client($baseUrl, $apiKey)->get(self::LOGS_PATH, ['messageId' => $messageId, 'limit' => 1]);
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $results = $response->json('results');
        if (! is_array($results)) {
            return null;
        }
        foreach ($results as $result) {
            if (is_array($result) && ($result['messageId'] ?? null) === $messageId) {
                return true;
            }
        }

        return false;
    }

    /**
     * El código y el motivo de un error de la API: el formato de la v3 (`errorCode`, `description`, `violations`) o el
     * anterior (`requestError.serviceException.messageId` y `text`).
     *
     * @return array{code: string, message: string|null}
     */
    public static function error(Response $response): array
    {
        $code = $response->json('errorCode') ?? $response->json('requestError.serviceException.messageId');
        $message = $response->json('description') ?? $response->json('requestError.serviceException.text');
        $violation = $response->json('violations.0.violation');
        if (is_string($message) && is_string($violation) && $violation !== '') {
            $message .= ' '.$violation;
        }

        return ['code' => ProviderError::code($code, $response->status()), 'message' => ProviderError::message($message)];
    }
}
