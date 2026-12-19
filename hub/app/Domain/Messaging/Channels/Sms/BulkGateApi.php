<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * La Advanced API v2 de BulkGate con la aplicación de API de cada cliente (0.58.0, modulos.md M07). Fuentes,
 * consultadas el 15 dic 2026:
 *
 * - Transaccional `POST /api/2.0/advanced/transactional` (prohíbe usarla para promociones) y promocional
 *   `POST /api/2.0/advanced/promotional`: https://www.bulkgate.com/en/docs/advanced-api/advanced-transactional/2.0/ y
 *   https://www.bulkgate.com/en/docs/advanced-api/advanced-promotional/2.0/
 * - El objeto `channel.sms` (`sender_id`, `sender_id_value`, `unicode`): https://www.bulkgate.com/en/docs/advanced-api/advanced-sms/
 * - Crédito `POST /api/2.0/advanced/info` → `data.credit` y `data.currency` (= `credits`):
 *   https://www.bulkgate.com/en/docs/advanced-api/advanced-check-credit-balance/
 * - Errores `{type, code, error, detail}`: https://www.bulkgate.com/en/docs/api-administration-tokens/api-error-types/
 * - Idempotencia (0.69.9): cada envío lleva `Idempotency-Key` con el ID del mensaje del hub. Un reintento con la misma
 *   clave en 24 horas devuelve la respuesta del primero y no envía nada otra vez; mientras el primero sigue en curso,
 *   409 `request_is_in_progress`, que se reintenta igual que un 503:
 *   https://www.bulkgate.com/en/docs/api-administration-tokens/api-idempotency/
 *
 * El ID y el token de la aplicación van en el cuerpo JSON (así lo pide BulkGate), nunca en la URL ni en un log.
 */
final class BulkGateApi
{
    public const TRANSACTIONAL_PATH = '/api/2.0/advanced/transactional';

    public const PROMOTIONAL_PATH = '/api/2.0/advanced/promotional';

    public const INFO_PATH = '/api/2.0/advanced/info';

    /** La cabecera de idempotencia (hasta 255 caracteres; vale 24 horas por cuenta y ruta). */
    public const IDEMPOTENCY_HEADER = 'Idempotency-Key';

    /** El envío con la misma clave sigue en curso: se reintenta con la misma clave. */
    public const IN_PROGRESS = 'request_is_in_progress';

    /**
     * Tipos de remitente que se ofrecen (`gMobile` y `gPush` son de su app Mobile Connect: no se ofrecen).
     * `gSystem` número del sistema, `gShort` código corto, `gText` nombre de texto, `gOwn` número propio verificado,
     * `gProfile` un perfil de remitentes de BulkGate (por país).
     */
    public const SENDER_TYPES = ['gSystem', 'gShort', 'gText', 'gOwn', 'gProfile'];

    /** Los tipos que necesitan un valor (`sender_id_value`). */
    public const SENDER_TYPES_WITH_VALUE = ['gText', 'gOwn', 'gProfile'];

    /**
     * @param  array<string, mixed>  $body
     * @param  string|null  $idempotencyKey  solo en los envíos (en la consulta del crédito devolvería un saldo guardado)
     */
    public static function post(string $path, array $body, ?string $idempotencyKey = null): Response
    {
        return Http::acceptJson()->asJson()->timeout((int) config('igr-messaging.bulkgate.timeout', 15))->withoutRedirecting()
            ->withHeaders($idempotencyKey !== null && $idempotencyKey !== '' ? [self::IDEMPOTENCY_HEADER => mb_substr($idempotencyKey, 0, 255)] : [])
            ->post(rtrim((string) config('igr-messaging.bulkgate.api_url'), '/').$path, $body);
    }

    /** @return array{application_id: int|string, application_token: string} */
    public static function credentials(string $applicationId, string $token): array
    {
        return ['application_id' => ctype_digit($applicationId) ? (int) $applicationId : $applicationId, 'application_token' => $token];
    }

    /**
     * Prueba el ID y el token con la consulta del crédito (no envía nada).
     *
     * @return array{amount: float|null, currency: string|null}
     *
     * @throws SmsSetupFailed
     */
    public static function check(string $applicationId, string $token): array
    {
        try {
            $response = self::post(self::INFO_PATH, self::credentials($applicationId, $token));
        } catch (ConnectionException) {
            throw new SmsSetupFailed('application_token', __('No pudimos conectar con BulkGate. Vuelve a intentarlo en unos minutos.'));
        }
        if (in_array($response->status(), [401, 403], true) || $response->json('type') === 'unknown_identity') {
            throw new SmsSetupFailed('application_token', __('El ID o el token de la aplicación de BulkGate no son válidos, o la aplicación está desactivada.'));
        }
        if (! $response->successful()) {
            throw new SmsSetupFailed('application_token', __('BulkGate no respondió bien (:status). Vuelve a intentarlo en unos minutos.', ['status' => $response->status()]));
        }
        $credit = $response->json('data.credit');
        $currency = $response->json('data.currency');

        return ['amount' => is_numeric($credit) ? (float) $credit : null, 'currency' => is_string($currency) && $currency !== '' ? mb_substr($currency, 0, 10) : null];
    }

    /**
     * El código y el motivo de un error de la API o de un destinatario.
     *
     * @param  array<string, mixed>  $error
     * @return array{code: string, message: string|null}
     */
    public static function error(array $error, int $status): array
    {
        $code = $error['type'] ?? $error['status'] ?? null;
        $message = $error['error'] ?? null;
        $detail = $error['detail'] ?? null;
        if (is_string($message) && is_string($detail) && $detail !== '') {
            $message .= ': '.$detail;
        }

        return ['code' => ProviderError::code($code, $status), 'message' => ProviderError::message($message)];
    }
}
