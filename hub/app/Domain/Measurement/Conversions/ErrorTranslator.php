<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions;

use App\Domain\Connections\LinkedIn\LinkedInApi;
use Illuminate\Http\Client\Response;

/**
 * Traduce los errores de cada plataforma a un mensaje humano en español y
 * decide si vale la pena reintentar (hub/CLAUDE.md §11: «el panel muestra los
 * errores con un mensaje humano»).
 */
final class ErrorTranslator
{
    public static function meta(Response $response): DeliveryResult
    {
        $error = (array) ($response->json('error') ?? []);
        $code = (int) ($error['code'] ?? 0);
        $sub = (int) ($error['error_subcode'] ?? 0);
        $codeLabel = $code.($sub !== 0 ? '/'.$sub : '');

        $message = match (true) {
            $code === 190 => __('El token de acceso de Meta no es válido o venció. Genera uno nuevo en el Administrador de eventos y actualiza el destino.'),
            in_array($code, [10, 200, 294], true) => __('El token no tiene permiso sobre ese conjunto de datos o píxel. Revisa que el usuario del sistema esté asignado al conjunto de datos.'),
            in_array($code, [4, 17, 32, 613, 80004], true) => __('Meta limitó temporalmente las peticiones. Se reintentará solo.'),
            $code === 100 && $sub === 2804003 => __('Meta rechazó el evento por ser demasiado viejo.'),
            $code === 100 && in_array($sub, [33, 2804019], true) => __('El ID del conjunto de datos (píxel) no existe o no es accesible.'),
            $code === 100 => __('Meta rechazó un dato del evento (parámetro inválido). Detalle: :msg', ['msg' => self::short((string) ($error['message'] ?? ''))]),
            default => self::byStatus($response, 'Meta'),
        };
        $retry = $response->serverError() || in_array($code, [1, 2, 4, 17, 32, 613, 80004], true) || $response->status() === 429;

        return new DeliveryResult($retry ? DeliveryResult::RETRY : DeliveryResult::FAILED, $response->status(), 'meta:'.$codeLabel, $message);
    }

    public static function google(Response $response, string $api): DeliveryResult
    {
        $error = (array) ($response->json('error') ?? []);
        $status = (string) ($error['status'] ?? '');
        $message = match (true) {
            $response->status() === 401 || $status === 'UNAUTHENTICATED' => __('Google rechazó las credenciales (:api). Vuelve a autorizar la cuenta en el destino.', ['api' => $api]),
            $response->status() === 403 || $status === 'PERMISSION_DENIED' => __('La cuenta autorizada no tiene acceso a esa cuenta de Google Ads o a esa acción de conversión (:api).', ['api' => $api]),
            $response->status() === 404 => __('La cuenta o la acción de conversión no existe (:api).', ['api' => $api]),
            $response->status() === 400 || $status === 'INVALID_ARGUMENT' => __('Google rechazó un dato del evento (:api). Detalle: :msg', ['api' => $api, 'msg' => self::short((string) ($error['message'] ?? ''))]),
            default => self::byStatus($response, 'Google'),
        };
        $retry = $response->serverError() || $response->status() === 429;

        return new DeliveryResult($retry ? DeliveryResult::RETRY : DeliveryResult::FAILED, $response->status(), 'google:'.($status !== '' ? $status : $response->status()), $message);
    }

    /** Token vencido, vacío, inválido o de otro usuario (códigos de retorno de TikTok, 0.69.7). */
    public const TIKTOK_TOKEN_CODES = [40102, 40104, 40105, 40106];

    /** Límites de peticiones, conflicto de escritura, errores de TikTok y mantenimiento: se reintenta. */
    public const TIKTOK_RETRY_CODES = [40016, 40100, 40132, 40133, 40202, 50000, 50002, 51305, 60001];

    /**
     * TikTok responde 200 con un `code` distinto de 0 cuando falla. Códigos según el apéndice «Return codes» de la
     * API v1.3 (0.69.7): antes 40100 (límite) y 40001 (sin permiso) se leían como token vencido y 40016 (límite) como
     * píxel inexistente.
     */
    public static function tiktok(Response $response): DeliveryResult
    {
        $code = (int) ($response->json('code') ?? ($response->successful() ? 0 : -1));
        $detail = self::short((string) ($response->json('message') ?? ''));
        $message = match (true) {
            in_array($code, self::TIKTOK_TOKEN_CODES, true) => __('TikTok no aceptó el token de acceso (venció o se revocó). Vuelve a conectar TikTok en Conexiones o, si pegaste el token a mano, genera uno nuevo.'),
            in_array($code, [40001, 40125], true) => __('TikTok no dio permiso para esto: quien conectó TikTok necesita ser administrador u operador del anunciante, y la app, el permiso que corresponde. Detalle: :msg', ['msg' => $detail]),
            $code === 40118 => __('TikTok tiene esta función solo para cuentas o apps aprobadas. Detalle: :msg', ['msg' => $detail]),
            in_array($code, [40300, 40301, 40119], true) => __('TikTok no reconoce ese anunciante para esta conexión. Revisa el ID del anunciante en el destino.'),
            $code === 40002 && str_contains(mb_strtolower($detail), 'not editable') => __('TikTok todavía procesa la audiencia (puede tardar hasta 48 horas) o reconoció menos de 1.000 personas. Se reintentará en la próxima sincronización.'),
            in_array($code, [40000, 40002, 40006], true) => __('TikTok rechazó un dato. Detalle: :msg', ['msg' => $detail]),
            in_array($code, self::TIKTOK_RETRY_CODES, true) || $response->status() === 429 => __('TikTok limitó temporalmente las peticiones o tuvo un error de su lado. Se reintentará solo.'),
            $code > 0 => __('TikTok respondió con el código :code. Detalle: :msg', ['code' => $code, 'msg' => $detail]),
            default => self::byStatus($response, 'TikTok'),
        };
        $retry = $response->serverError() || $response->status() === 429 || in_array($code, self::TIKTOK_RETRY_CODES, true) || ($code >= 51000 && $code < 52000)
            || ($code === 40002 && str_contains(mb_strtolower($detail), 'not editable'));

        return new DeliveryResult($retry ? DeliveryResult::RETRY : DeliveryResult::FAILED, $response->status(), 'tiktok:'.$code, $message);
    }

    /**
     * LinkedIn (Conversions API, 0.66.0): 400 con el motivo de la validación, 403 sin rol en la cuenta o sin el
     * producto, 422 con un campo que falta, 429 por el límite (600 por minuto por token).
     */
    public static function linkedin(Response $response): DeliveryResult
    {
        $text = (string) ($response->json('message') ?? '');
        $status = $response->status();
        [$code, $message] = match (true) {
            LinkedInApi::needsReconnect($response) => ['401', __('LinkedIn no aceptó el acceso. Vuelve a conectar LinkedIn en Conexiones.')],
            // Un 401 que no es del token es de rol, como un 403 (0.69.7).
            $status === 401 || $status === 403 => [(string) $status, __('LinkedIn no dio permiso: quien conectó LinkedIn necesita un rol de administración de la cuenta, de campañas o de creatividades en la cuenta publicitaria, y la app necesita el producto Conversions API.')],
            $status === 426 => ['426', LinkedInApi::message($response)],
            str_contains($text, 'INVALID_CONVERSION_TIME') => ['old_event', __('LinkedIn rechazó el evento por viejo: solo acepta conversiones de los últimos 90 días.')],
            str_contains($text, 'INVALID_USER_IDENTIFICATION') => ['no_match', __('El evento no tenía con qué reconocer a la persona en LinkedIn (correo, teléfono, clic del anuncio o nombre).')],
            str_contains(mb_strtolower($text), 'deleted') || str_contains($text, 'enabled should be true') => ['rule_deleted', __('La regla de conversión de LinkedIn está borrada o apagada. Elige o crea otra en Medición.')],
            $status === 400 || $status === 422 => [(string) $status, __('LinkedIn rechazó un dato del evento. Detalle: :msg', ['msg' => self::short($text)])],
            default => [(string) $status, self::byStatus($response, 'LinkedIn')],
        };
        $retry = $response->serverError() || $status === 429;

        return new DeliveryResult($retry ? DeliveryResult::RETRY : DeliveryResult::FAILED, $status, 'linkedin:'.$code, $message);
    }

    public static function connection(string $platform, string $detail): DeliveryResult
    {
        return new DeliveryResult(DeliveryResult::RETRY, 0, 'connection', __('No se pudo conectar con :platform (:detail). Se reintentará.', ['platform' => $platform, 'detail' => self::short($detail)]));
    }

    private static function byStatus(Response $response, string $platform): string
    {
        return match (true) {
            $response->status() === 429 => __(':platform limitó temporalmente las peticiones. Se reintentará solo.', ['platform' => $platform]),
            $response->serverError() => __(':platform tuvo un error temporal (HTTP :status). Se reintentará.', ['platform' => $platform, 'status' => $response->status()]),
            default => __(':platform respondió con un error (HTTP :status).', ['platform' => $platform, 'status' => $response->status()]),
        };
    }

    private static function short(string $text): string
    {
        return mb_substr(trim($text), 0, 200);
    }
}
