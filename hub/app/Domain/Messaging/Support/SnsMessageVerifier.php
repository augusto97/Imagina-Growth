<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Verifica un mensaje de Amazon SNS (eventos de SES) antes de creerle (S6):
 *
 * 1. El tema (`TopicArn`) debe ser uno de los configurados en `IGR_SES_SNS_TOPIC_ARN` (separados por comas) o, para los correos que
 *    entran (0.96.0), el que preparó la app (`Reception::topic`): uno no sirve en la dirección del otro. Sin
 *    tema configurado se rechaza todo: de lo contrario cualquiera con una cuenta de AWS podría mandar rebotes y quejas
 *    falsos desde su propio tema (con firma válida de SNS) y suprimir correos de los clientes.
 * 2. El certificado debe ser el archivo de AWS (`sns.<región>.amazonaws.com/SimpleNotificationService-<32 hex>.pem`,
 *    0.67.0, auditoría C16) y la región debe ser la del tema.
 * 3. La firma cubre los campos que AWS documenta para cada tipo de mensaje (SignatureVersion 1 = SHA1, 2 = SHA256).
 * 4. Un aviso (`Notification`) con más de `igr-hooks.sns_max_age_minutes` (60) o de más de 5 minutos en el futuro es una
 *    repetición y no se aplica (0.67.0, auditoría C8). SNS conserva la hora original en sus reintentos y su política
 *    de reintentos hacia HTTP no pasa de una hora; la de por defecto termina en segundos.
 *
 * El certificado se guarda en caché un día, solo si la descarga salió bien y es un PEM. Una URL que AWS no tiene (4xx)
 * se recuerda 10 minutos y no se vuelve a descargar; una falla pasajera (5xx, sin red) no se recuerda.
 *
 * `check()` distingue lo inválido (`INVALID`, el controlador responde 403) de lo que no se pudo revisar ahora
 * (`UNAVAILABLE`: el certificado no bajó por la red, un 5xx o una respuesta que no es un PEM): ahí se responde 503 para
 * que SNS reintente, porque SNS solo reintenta los 5xx y el 429 y un 403 haría perder el rebote o la queja.
 */
final class SnsMessageVerifier
{
    public const VALID = 'valid';

    public const INVALID = 'invalid';

    /** No se pudo revisar ahora (el certificado de AWS no bajó): se responde 503 y SNS reintenta. */
    public const UNAVAILABLE = 'unavailable';

    private const NOTIFICATION = ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'];

    private const SUBSCRIPTION = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

    private const TYPES = ['Notification', 'SubscriptionConfirmation', 'UnsubscribeConfirmation'];

    /** @param array<string, mixed> $message */
    public function verify(array $message): bool
    {
        return $this->check($message) === self::VALID;
    }

    /**
     * `VALID`, `INVALID` (firma, tema, región, versión u hora que no sirven) o `UNAVAILABLE` (el certificado de AWS no
     * se pudo descargar ahora: hay que pedirle a SNS que reintente).
     *
     * @param  array<string, mixed>  $message
     * @param  list<string>|null  $topics  de qué temas se acepta; sin decirlo, los de los eventos de envío (`allowedTopics`)
     */
    public function check(array $message, ?array $topics = null): string
    {
        $topics ??= self::allowedTopics();
        $certUrl = (string) ($message['SigningCertURL'] ?? '');
        if (preg_match('#^https://sns\.([a-z0-9-]+)\.amazonaws\.com(\.cn)?/SimpleNotificationService-[A-Fa-f0-9]{32}\.pem$#', $certUrl, $cert) !== 1) {
            return self::INVALID;
        }
        $topic = (string) ($message['TopicArn'] ?? '');
        if (! in_array($topic, $topics, true)) {
            Log::warning($topics === [] ? 'igr.messaging.sns_topic_not_configured' : 'igr.messaging.sns_unknown_topic');

            return self::INVALID;
        }
        if (preg_match('/^arn:aws(?:-cn|-us-gov)?:sns:([a-z0-9-]+):\d{1,12}:[A-Za-z0-9_.-]{1,256}$/', $topic, $arn) !== 1 || $arn[1] !== $cert[1]) {
            return self::INVALID;
        }
        $version = (string) ($message['SignatureVersion'] ?? '');
        $type = (string) ($message['Type'] ?? '');
        if (! in_array($version, ['1', '2'], true) || ! in_array($type, self::TYPES, true)) {
            return self::INVALID;
        }
        if ($type === 'Notification' && ! self::fresh($message['Timestamp'] ?? null)) {
            return self::INVALID;
        }
        $signature = base64_decode((string) ($message['Signature'] ?? ''), true);
        if ($signature === false) {
            return self::INVALID;
        }
        $pem = $this->certificate($certUrl);
        if ($pem === self::UNAVAILABLE) {
            return self::UNAVAILABLE;
        }
        $key = $pem !== null ? openssl_pkey_get_public($pem) : false;
        if ($key === false) {
            return self::INVALID;
        }
        $data = '';
        foreach ($type === 'Notification' ? self::NOTIFICATION : self::SUBSCRIPTION as $field) {
            if (isset($message[$field]) && is_scalar($message[$field])) {
                $data .= $field."\n".$message[$field]."\n";
            }
        }

        return openssl_verify($data, $signature, $key, $version === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1) === 1 ? self::VALID : self::INVALID;
    }

    /** @return list<string> los ARN de `igr-messaging.ses.sns_topic_arn` */
    public static function allowedTopics(): array
    {
        $raw = (string) config('igr-messaging.ses.sns_topic_arn');

        return array_values(array_filter(array_map('trim', explode(',', $raw)), fn (string $t) => $t !== ''));
    }

    /** Si la hora del aviso está dentro de la ventana (no es una repetición vieja ni viene del futuro). */
    public static function fresh(mixed $timestamp): bool
    {
        if (! is_string($timestamp) || $timestamp === '') {
            return false;
        }
        try {
            $at = CarbonImmutable::parse($timestamp);
        } catch (Throwable) {
            return false;
        }
        $maxAge = max(1, (int) config('igr-hooks.sns_max_age_minutes', 60));

        return $at->greaterThanOrEqualTo(now()->subMinutes($maxAge)) && $at->lessThanOrEqualTo(now()->addMinutes(5));
    }

    /** El PEM; null si AWS dice que no existe (4xx); `UNAVAILABLE` si no se pudo descargar ahora (red, 5xx, no es un PEM). */
    private function certificate(string $url): ?string
    {
        $cacheKey = 'sns:cert:'.sha1($url);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && str_contains($cached, 'BEGIN CERTIFICATE')) {
            return $cached;
        }
        $missing = 'sns:cert:missing:'.sha1($url);
        if (Cache::has($missing)) {
            return null;
        }
        try {
            $response = Http::timeout(5)->withoutRedirecting()->get($url);
        } catch (Throwable) {
            Log::warning('igr.messaging.sns_cert_unavailable', ['reason' => 'connection']);

            return self::UNAVAILABLE;
        }
        $pem = $response->body();
        if ($response->clientError()) {
            Cache::put($missing, 1, 600);

            return null;
        }
        if (! $response->successful() || ! str_contains($pem, 'BEGIN CERTIFICATE')) {
            Log::warning('igr.messaging.sns_cert_unavailable', ['reason' => 'status', 'status' => $response->status()]);

            return self::UNAVAILABLE;
        }
        Cache::put($cacheKey, $pem, 86400);

        return $pem;
    }
}
