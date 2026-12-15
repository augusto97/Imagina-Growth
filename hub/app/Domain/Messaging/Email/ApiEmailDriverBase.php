<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Lo común de los cinco drivers de correo por API (0.58.0): `send` traduce con `ApiEmail`, sin plantillas que
 * sincronizar, sin costo estimado (el cliente paga su plan allá, como SMTP), capacidades de correo como SES (archivos
 * sí) con el ritmo de `igr-messaging.email_api.{proveedor}.rate_per_second`, y el cliente HTTP con tiempo de espera a
 * los hosts fijos de la config.
 */
abstract class ApiEmailDriverBase implements ApiEmailDriver
{
    /** Largo máximo del texto (como SES). */
    private const MAX_TEXT = 100000;

    private const DEFAULT_RATE = 10;

    private const DEFAULT_TIMEOUT = 15;

    abstract protected function provider(): string;

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        if ($account->credential('api_key') === null) {
            return SendResult::failed(__('Faltan los datos de :provider en la cuenta.', ['provider' => ApiEmailProviders::name($this->provider())]), 'not_configured');
        }

        return $this->sendEmail($account, $message, ApiEmail::from($account, $message));
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): ?float
    {
        return null;
    }

    public function capabilities(): ChannelCapabilities
    {
        return ChannelCapabilities::basic(true, (int) $this->setting('rate_per_second', self::DEFAULT_RATE), self::MAX_TEXT, media: true);
    }

    public function webhookCredentials(): array
    {
        return [];
    }

    /** El cliente HTTP con el tiempo de espera de `igr-messaging.email_api.timeout`, sin seguir redirecciones. */
    protected function http(): PendingRequest
    {
        return Http::timeout((int) config('igr-messaging.email_api.timeout', self::DEFAULT_TIMEOUT))->acceptJson()->withoutRedirecting();
    }

    protected function setting(string $key, mixed $default = null): mixed
    {
        return config('igr-messaging.email_api.'.$this->provider().'.'.$key, $default);
    }

    /** URL base de la API según la región de la cuenta (us | eu) cuando el proveedor tiene dos. */
    protected function baseUrl(?string $region = null): string
    {
        $url = $this->setting('api_url');
        if (is_array($url)) {
            $url = $url[$region ?? 'us'] ?? $url['us'] ?? '';
        }

        return rtrim(is_string($url) ? $url : '', '/');
    }

    /**
     * ¿Se deja encendido el rastreo de aperturas del proveedor? Sí de fábrica (`provider_opens`): el hub no tiene píxel
     * propio y las aperturas solo llegan así. El de clics siempre va apagado: el hub ya reescribe los enlaces.
     */
    protected static function trackOpens(): bool
    {
        return (bool) config('igr-messaging.email_api.provider_opens', true);
    }

    /** La hora de un aviso: segundos Unix (con o sin decimales) o ISO 8601; si no se entiende, ahora. */
    protected static function at(mixed $value): CarbonImmutable
    {
        try {
            if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
                return CarbonImmutable::createFromTimestamp((int) $value);
            }
            if (is_string($value) && $value !== '') {
                return CarbonImmutable::parse($value);
            }
        } catch (Throwable) {
            // una hora que no se entiende no tumba el aviso
        }

        return CarbonImmutable::now();
    }

    /**
     * El cuerpo del aviso como una lista de eventos (un objeto o una lista de objetos).
     *
     * @return list<array<string, mixed>>
     */
    protected static function events(mixed $payload): array
    {
        if (! is_array($payload) || $payload === []) {
            return [];
        }
        $items = array_is_list($payload) ? $payload : [$payload];

        return array_values(array_filter($items, 'is_array'));
    }

    protected static function str(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
