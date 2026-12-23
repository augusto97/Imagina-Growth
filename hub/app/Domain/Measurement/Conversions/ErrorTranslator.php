<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions;

use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Domain\Connections\Support\ConnectionError;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Traduce los errores de cada plataforma a un mensaje humano en español y
 * decide si vale la pena reintentar (hub/CLAUDE.md §11: «el panel muestra los
 * errores con un mensaje humano»).
 */
final class ErrorTranslator
{
    /** Motivos de Data Manager con un texto propio, en orden de prioridad. */
    private const GOOGLE_REASONS = ['DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED', 'TERMS_AND_CONDITIONS_NOT_SIGNED',
        'CONVERSION_ACTION_TOO_RECENTLY_CREATED', 'INVALID_CONVERSION_ACTION_TYPE', 'NO_IDENTIFIERS_PROVIDED', 'NAME_ALREADY_USED'];

    /**
     * Límites de peticiones de Meta: de la app (4, 341), del usuario (17), de la página (32), de la API (613) y por caso
     * de uso del negocio (80000 Ads Insights, 80001 páginas, 80002 Instagram, 80003 audiencias, 80004 anuncios, 80005
     * LeadGen, 80006 Messenger, 80008 WhatsApp, 80009 y 80014 catálogo): «Wait a bit and try again» (0.69.9,
     * https://developers.facebook.com/docs/graph-api/overview/rate-limiting).
     */
    public const META_RATE_LIMIT_CODES = [4, 17, 32, 341, 613, 80000, 80001, 80002, 80003, 80004, 80005, 80006, 80008, 80009, 80014];

    /**
     * Lo que Meta dice que se reintente: errores pasajeros (1, 2), los límites y 368, el bloqueo temporal por sus
     * políticas («Wait and retry the operation», https://developers.facebook.com/docs/graph-api/guides/error-handling/).
     */
    public const META_RETRY_CODES = [1, 2, 368, ...self::META_RATE_LIMIT_CODES];

    /** Términos de las audiencias personalizadas sin aceptar (código o subcódigo de 200, Marketing API). */
    public const META_AUDIENCE_TERMS = [1870034, 1870090];

    /** Términos de las herramientas para negocios de Meta sin aceptar. */
    public const META_BUSINESS_TOOLS_TERMS = 1870092;

    /** Meta no deja sacar personas porque la audiencia quedaría muy pequeña. */
    public const META_AUDIENCE_TOO_SMALL = 1870047;

    public static function meta(Response $response): DeliveryResult
    {
        [$code, $sub, $codeLabel, $error] = self::metaError($response);

        $message = match (true) {
            $code === 190 => __('El acceso a Meta venció o lo quitaron. Vuelve a conectar Meta en Conexiones. Si pegaste el token a mano, genera otro en el Administrador de eventos y cámbialo en Anuncios y conversiones → Plataformas.'),
            in_array($code, [10, 200, 294], true) => __('Meta no dio permiso sobre ese píxel (conjunto de datos). Quien administra el portafolio se lo asigna, en la configuración del negocio, a la persona que conectó (o al usuario del sistema, si pegaste el token). Después vuelve a conectar Meta en Conexiones.'),
            $code === 368 => __('Meta bloqueó esta acción por un tiempo por sus políticas. Se reintentará solo; si sigue pasando, revisa la calidad de la cuenta en Meta.'),
            in_array($code, self::META_RATE_LIMIT_CODES, true) => __('Meta limitó temporalmente las peticiones. Se reintentará solo.'),
            $code === 100 && $sub === 2804003 => __('Meta rechazó el evento por ser demasiado viejo.'),
            $code === 100 && in_array($sub, [33, 2804019], true) => __('El píxel (conjunto de datos) no existe o esta conexión no lo puede usar. Elige el correcto en Conexiones → Meta.'),
            $code === 100 => __('Meta rechazó un dato del evento (parámetro inválido). Detalle: :msg', ['msg' => self::short((string) ($error['message'] ?? ''))]),
            default => self::byStatus($response, 'Meta'),
        };
        $retry = $response->serverError() || in_array($code, self::META_RETRY_CODES, true) || $response->status() === 429;

        return new DeliveryResult($retry ? DeliveryResult::RETRY : DeliveryResult::FAILED, $response->status(), 'meta:'.$codeLabel, $message);
    }

    /**
     * Los errores de las audiencias personalizadas de Meta (0.69.9): los términos sin aceptar (con el enlace para
     * aceptarlos en esa cuenta publicitaria), la audiencia que quedaría muy pequeña al sacar personas y los permisos de
     * la cuenta publicitaria, en lugar del texto del píxel. Lo demás, como `meta()`.
     */
    public static function metaAudience(Response $response, ?string $adAccountId = null): DeliveryResult
    {
        [$code, $sub, $codeLabel] = self::metaError($response);
        $has = fn (int ...$codes): bool => in_array($code, $codes, true) || in_array($sub, $codes, true);
        $account = $adAccountId !== null ? preg_replace('/^act_/', '', $adAccountId) : null;
        $message = match (true) {
            $has(...self::META_AUDIENCE_TERMS) => $account !== null && $account !== ''
                ? (string) __('La cuenta publicitaria no ha aceptado los términos de las audiencias personalizadas de Meta. Una persona administradora de la cuenta los acepta en :url y después vuelves a sincronizar.', ['url' => 'https://business.facebook.com/ads/manage/customaudiences/tos/?act='.$account])
                : (string) __('La cuenta publicitaria no ha aceptado los términos de las audiencias personalizadas de Meta. Una persona administradora los acepta en el Administrador de anuncios → Públicos y después vuelves a sincronizar.'),
            $has(self::META_BUSINESS_TOOLS_TERMS) => (string) __('El negocio no ha aceptado los términos de las herramientas para negocios de Meta. Una persona administradora los acepta al crear un público en el Administrador de anuncios → Públicos y después vuelves a sincronizar.'),
            $has(self::META_AUDIENCE_TOO_SMALL) => (string) __('Meta no deja sacar personas de esta audiencia porque quedaría muy pequeña. Las altas siguen; para que nadie que pidió salir siga en ella, pausa los anuncios que la usan o borra la audiencia.'),
            in_array($code, [10, 200, 294], true) => (string) __('Meta no dio permiso sobre la cuenta publicitaria o la audiencia. Quien administra el portafolio la asigna, en la configuración del negocio, a la persona que conectó (o al usuario del sistema, si pegaste el token), con permiso para administrar campañas. Después vuelve a conectar Meta en Conexiones y sincroniza.'),
            $code === 100 && $sub === 33 => (string) __('La audiencia ya no existe en Meta o este token ya no tiene acceso a ella.'),
            default => null,
        };
        if ($message === null) {
            return self::meta($response);
        }

        return new DeliveryResult(DeliveryResult::FAILED, $response->status(), 'meta:'.$codeLabel, $message);
    }

    /**
     * Conversions API for Business Messaging (0.69.9): sin el permiso `whatsapp_business_manage_events` Meta responde
     * con un error de permisos (3, 10 o 200-299); el dueño lo arregla volviendo a conectar WhatsApp con el permiso.
     */
    public static function metaMessaging(Response $response): DeliveryResult
    {
        [$code, , $codeLabel, $error] = self::metaError($response);
        $permission = in_array($code, [3, 10], true) || ($code >= 200 && $code <= 299)
            || str_contains((string) ($error['message'] ?? ''), 'whatsapp_business_manage_events');
        if ($permission) {
            return new DeliveryResult(DeliveryResult::FAILED, $response->status(), 'meta:'.$codeLabel, self::messagingPermission());
        }
        if ($code === 190) {
            return new DeliveryResult(DeliveryResult::FAILED, $response->status(), 'meta:'.$codeLabel, __('El acceso del número de WhatsApp a Meta venció. Vuelve a conectarlo en Configuración → Conexiones → WhatsApp → «Conectar WhatsApp con un clic».'));
        }

        return self::meta($response);
    }

    /** El texto cuando la conexión de WhatsApp no tiene el permiso para avisar las ventas del chat a Meta. */
    public static function messagingPermission(): string
    {
        return (string) __('Meta no dejó avisar las ventas de los chats de WhatsApp: la conexión del número no tiene el permiso whatsapp_business_manage_events. Vuelve a conectar el número en Configuración → Conexiones → WhatsApp → «Conectar WhatsApp con un clic» y acepta todos los permisos. Si la ventana de Meta no lo pide, quien administra la plataforma tiene que agregarlo a la app de Meta.');
    }

    /**
     * Código, subcódigo, la etiqueta `código/subcódigo` y el error de una respuesta de Meta.
     *
     * @return array{0: int, 1: int, 2: string, 3: array<mixed>}
     */
    private static function metaError(Response $response): array
    {
        $error = (array) ($response->json('error') ?? []);
        $code = (int) ($error['code'] ?? 0);
        $sub = (int) ($error['error_subcode'] ?? 0);

        return [$code, $sub, $code.($sub !== 0 ? '/'.$sub : ''), $error];
    }

    /**
     * Data Manager, Google Ads y Analytics. El `message` de Google suele ser genérico («There was a problem with the
     * request.»): el motivo está en `details` (ErrorInfo.reason, BadRequest.fieldViolations y, en Google Ads,
     * GoogleAdsFailure.errors), 0.69.8 (https://developers.google.com/data-manager/api/devguides/concepts/understand-errors).
     */
    public static function google(Response $response, string $api): DeliveryResult
    {
        $error = (array) ($response->json('error') ?? []);
        $status = (string) ($error['status'] ?? '');
        [$info, $reasons, $detail] = self::googleDetails($error);
        $has = fn (string $reason): bool => in_array($reason, $reasons, true);
        $specific = null;
        foreach (self::GOOGLE_REASONS as $reason) {
            if ($has($reason)) {
                $specific = $reason;
                break;
            }
        }
        $message = match (true) {
            $info === 'SERVICE_DISABLED' => __('La API :api no está activada en el proyecto de Google Cloud de la plataforma. Quien administra la plataforma la activa en Google Cloud → APIs y servicios → Biblioteca. Se reintenta solo.', ['api' => $api]),
            $info === 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' => __('Falta el permiso de :api. Vuelve a conectar Google en Conexiones y marca todas las casillas.', ['api' => $api]),
            $specific === 'DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED' => __('La cuenta de Google Ads no aceptó los términos de los datos de clientes de las conversiones mejoradas. Acéptalos en Google Ads → Objetivos → Configuración → «Conversiones mejoradas».'),
            $specific === 'TERMS_AND_CONDITIONS_NOT_SIGNED' => __('La cuenta de Google Ads no aceptó los términos de Customer Match o de las conversiones mejoradas. Acéptalos en Google Ads (Herramientas → «Administrador de públicos», u Objetivos → Configuración).'),
            $specific === 'CONVERSION_ACTION_TOO_RECENTLY_CREATED' => __('La acción de conversión es muy nueva y Google todavía no la acepta. Se reintenta solo.'),
            $specific === 'INVALID_CONVERSION_ACTION_TYPE' => __('Esa acción de conversión no es del tipo que Google acepta aquí. En Medición elige una acción de «Sitio web» (o de «Importación de clics» para el lead calificado y el ganado).'),
            $specific === 'NO_IDENTIFIERS_PROVIDED' => __('El evento no tenía con qué reconocer a la persona en Google (correo, teléfono o clic del anuncio).'),
            $response->status() === 401 || $status === 'UNAUTHENTICATED' => __('El acceso a Google venció o lo quitaron (:api). Vuelve a conectar Google en Conexiones. Si pegaste el token a mano, cámbialo en Anuncios y conversiones → Plataformas.', ['api' => $api]),
            $response->status() === 403 || $status === 'PERMISSION_DENIED' => __('La cuenta de Google que conectaste no tiene acceso a esa cuenta de Google Ads o a esa acción de conversión (:api). Quien la administra te da acceso «Estándar» en Google Ads → Administrador → Acceso y seguridad. Si depende de una cuenta de administrador (MCC), vuelve a elegirla en Conexiones → Google.', ['api' => $api]),
            $response->status() === 404 => __('La cuenta o la acción de conversión no existe (:api).', ['api' => $api]),
            $response->status() === 400 || $status === 'INVALID_ARGUMENT' => __('Google rechazó un dato del evento (:api). Detalle: :msg', ['api' => $api, 'msg' => self::short($detail)]),
            default => self::byStatus($response, 'Google'),
        };
        $retry = $response->serverError() || $response->status() === 429 || $info === 'SERVICE_DISABLED' || $specific === 'CONVERSION_ACTION_TOO_RECENTLY_CREATED';
        $code = $specific ?? ($info === 'SERVICE_DISABLED' || $info === 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' ? $info : ($status !== '' ? $status : (string) $response->status()));

        return new DeliveryResult($retry ? DeliveryResult::RETRY : DeliveryResult::FAILED, $response->status(), 'google:'.$code, $message);
    }

    /** Google leyó bien el envío, pero no hay un clic en los anuncios al que sumarlo. */
    private const GOOGLE_NO_CLICK = ['CLICK_NOT_FOUND', 'INVALID_CLICK', 'EXPIRED_CLICK', 'CONVERSION_PRECEDES_CLICK'];

    /** Google ya había contado esa misma conversión: llegó. */
    private const GOOGLE_DUPLICATED = ['DUPLICATE_TRANSACTION_ID', 'DUPLICATE_GCLID'];

    /**
     * Por qué Google no contó un envío que ya había recibido (0.80.0), con los motivos de `errorInfo.errorCounts[].reason`:
     * https://developers.google.com/data-manager/api/reference/rest/v1/requestStatus/retrieve. No encontrar el clic no es
     * una falla: «Treat this error as a warning unless it occurs with the majority of your conversions»
     * (https://developers.google.com/google-ads/api/docs/conversions/upload-offline).
     *
     * @param  list<string>  $reasons
     */
    public static function googleProcessing(array $reasons): DeliveryResult
    {
        $reasons = array_values(array_unique(array_map(fn (string $r) => (string) preg_replace('/^PROCESSING_ERROR_(REASON_)?/', '', $r), $reasons)));
        $rejected = array_values(array_diff($reasons, self::GOOGLE_NO_CLICK, self::GOOGLE_DUPLICATED));
        $reason = $rejected[0] ?? array_values(array_intersect($reasons, self::GOOGLE_NO_CLICK))[0] ?? $reasons[0] ?? 'UNSPECIFIED';
        if ($rejected === [] && $reasons !== []) {
            return in_array($reason, self::GOOGLE_NO_CLICK, true)
                ? new DeliveryResult(DeliveryResult::NOT_COUNTED, 200, 'google:'.$reason, __('Google la recibió, pero no la contó: no encontró un clic reciente de esa persona en tus anuncios. Es normal si no llegó por un anuncio.'))
                : new DeliveryResult(DeliveryResult::DELIVERED, 200, 'google:'.$reason, __('Google ya la tenía contada.'));
        }
        $why = match ($reason) {
            'EVENT_TOO_OLD' => __('pasó hace más tiempo del que acepta esa acción de conversión.'),
            'DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED' => __('la cuenta no aceptó los términos de los datos de clientes. Acéptalos en Google Ads → Objetivos → Configuración → «Conversiones mejoradas».'),
            'DENIED_CONSENT', 'NO_CONSENT', 'UNKNOWN_CONSENT' => __('la cuenta de Google Ads no tiene permiso para usar datos de personas. Revisa el consentimiento en la configuración de la cuenta.'),
            'INVALID_OPERATING_ACCOUNT_FOR_CLICK', 'OPERATING_ACCOUNT_MISMATCH_FOR_AD_IDENTIFIER' => __('el clic es de otra cuenta de Google Ads. Revisa en Conexiones que la cuenta elegida sea la de tus anuncios.'),
            'INVALID_GCLID', 'INVALID_GBRAID', 'INVALID_WBRAID', 'INVALID_AD_IDENTIFIERS' => __('no pudo leer el clic del anuncio.'),
            'ONE_PER_CLICK_CONVERSION_ACTION_NOT_PERMITTED_WITH_BRAID' => __('la acción de conversión cuenta «Una» por clic y ese anuncio no lo permite. En Google Ads, cambia el recuento de la acción a «Todas».'),
            'DESTINATION_TOO_RECENTLY_CREATED' => __('la acción de conversión es muy nueva. Las próximas sí deberían contar.'),
            'TOO_RECENT_CLICK' => __('el clic del anuncio era muy reciente.'),
            'INTERNAL_ERROR' => __('tuvo un problema al procesarla.'),
            'UNSPECIFIED' => __('no dijo el motivo.'),
            default => __('motivo :reason.', ['reason' => $reason]),
        };

        return new DeliveryResult(DeliveryResult::FAILED, 200, 'google:'.$reason, __('Rechazado por Google: :why', ['why' => $why]));
    }

    /**
     * El motivo de ErrorInfo, todos los motivos (ErrorInfo, fieldViolations y los códigos de Google Ads) y un detalle
     * legible: hasta tres campos con su descripción o el mensaje de Google Ads.
     *
     * @param  array<mixed>  $error
     * @return array{0: string, 1: list<string>, 2: string}
     */
    private static function googleDetails(array $error): array
    {
        $info = '';
        $reasons = [];
        $parts = [];
        foreach ((array) ($error['details'] ?? []) as $d) {
            if (! is_array($d)) {
                continue;
            }
            if (is_string($d['reason'] ?? null)) {
                $info = $info !== '' ? $info : $d['reason'];
                $reasons[] = $d['reason'];
            }
            foreach ((array) ($d['fieldViolations'] ?? []) as $v) {
                if (is_array($v)) {
                    if (is_string($v['reason'] ?? null)) {
                        $reasons[] = $v['reason'];
                    }
                    $parts[] = trim((string) ($v['field'] ?? '').': '.(string) ($v['description'] ?? $v['reason'] ?? ''), ': ');
                }
            }
            foreach ((array) ($d['errors'] ?? []) as $e) {
                if (is_array($e)) {
                    foreach ((array) ($e['errorCode'] ?? []) as $value) {
                        if (is_string($value)) {
                            $reasons[] = $value;
                        }
                    }
                    $parts[] = (string) ($e['message'] ?? '');
                }
            }
        }
        $parts = array_values(array_filter($parts, fn (string $p) => $p !== ''));
        $detail = $parts !== [] ? implode('; ', array_slice($parts, 0, 3)) : (string) ($error['message'] ?? '');

        return [$info, $reasons, $detail];
    }

    /**
     * Lo que pasa cuando no se pudo pedir el token antes de enviar (0.69.8): un error pasajero de la conexión (Google sin
     * responder, el candado de la renovación) se reintenta; uno que pide volver a conectar, no.
     */
    public static function tokenFailure(RuntimeException $e, string $code): DeliveryResult
    {
        $retry = $e instanceof ConnectionError && ! $e->permanent && $e->reason !== 'scopes';

        return new DeliveryResult($retry ? DeliveryResult::RETRY : DeliveryResult::FAILED, 0, $code, $e->getMessage());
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
            in_array($code, [40001, 40125], true) => __('TikTok no dio permiso para esto: quien conectó necesita el rol «Admin» u «Operator» en esa cuenta de anuncios. Quien la administra se lo da en TikTok y después vuelves a conectar en Conexiones. Detalle: :msg', ['msg' => $detail]),
            $code === 40118 => __('TikTok tiene esta función solo para cuentas o apps aprobadas. Detalle: :msg', ['msg' => $detail]),
            in_array($code, [40300, 40301, 40119], true) => __('TikTok no reconoce ese anunciante para esta conexión. Vuelve a conectar TikTok en Conexiones y marca esa cuenta de anuncios, o elige otra.'),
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
