<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions\Platforms;

use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\ConversionTarget;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\UserDataHasher as H;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * GA4 Measurement Protocol para el análisis (hub/CLAUDE.md §11). Con
 * test_event_code en el destino, los eventos llevan debug_mode y se ven en
 * DebugView. user_data de datos proporcionados por el usuario [verificar
 * nombres de campos vigentes].
 */
final class Ga4Target implements ConversionTarget
{
    /** Lo más viejo que acepta el Measurement Protocol en `timestamp_micros`. */
    public const MAX_AGE_HOURS = 72;

    /** Los eventos que en modo «completo» ya manda el navegador (`tracker/src/pixels.ts`): GA4 no los deduplica (0.76.0). */
    public const FROM_BROWSER = ['page.viewed', 'product.viewed'];

    public function key(): string
    {
        return 'ga4';
    }

    public function platform(): Platform
    {
        return Platform::Google;
    }

    public function supports(AdDestination $destination, string $event): bool
    {
        return $destination->platform === Platform::Google
            && $destination->credential('measurement_id') !== null
            && $destination->credential('api_secret') !== null
            && isset(config('igr-measurement.events')[$event]['google'])
            // Las del embudo de leads (offline) solo van a Google Ads (0.80.0: antes la pantalla decía que Analytics las recibía).
            && ! (config('igr-measurement.events')[$event]['offline'] ?? false);
    }

    public function build(ConversionInput $input, AdDestination $destination): array
    {
        $params = array_filter([
            'engagement_time_msec' => 1,
            // GA4 solo acepta un session_id de cifras (el de su cookie); otro se descarta (0.69.8).
            'session_id' => $input->sessionId !== null && preg_match('/^\d{1,20}$/', $input->sessionId) === 1 ? $input->sessionId : null,
            'page_location' => $input->sourceUrl,
            'page_referrer' => $input->referrer,
            'transaction_id' => $input->event === 'order.paid' ? ($input->orderId ?? $input->eventId) : null,
            'value' => $input->value !== null ? round((float) $input->value, 2) : null,
            'currency' => $input->value !== null ? $input->currency : null,
            'items' => $input->items === [] ? null : array_map(fn ($item) => array_filter([
                'item_id' => $item['id'],
                'item_name' => $item['name'],
                'price' => $item['price'] !== null ? round((float) $item['price'], 2) : null,
                'quantity' => $item['quantity'],
                'item_category' => $item['category'],
            ], fn ($v) => $v !== null), $input->items),
            'debug_mode' => ($destination->test_event_code ?? '') !== '' ? true : null,
            'igr_event_id' => $input->eventId,
        ], fn ($v) => $v !== null);

        $address = array_filter([
            'sha256_first_name' => H::hash(H::name($input->firstName, Platform::Google)),
            'sha256_last_name' => H::hash(H::name($input->lastName, Platform::Google)),
            'city' => H::ga4Place($input->city),
            'region' => H::ga4Place(H::state($input->state)),
            'postal_code' => H::zip($input->zip),
            'country' => H::country($input->country) !== null ? strtoupper((string) H::country($input->country)) : null,
        ], fn ($v) => $v !== null);
        $userData = array_filter([
            'sha256_email_address' => self::list(H::hash(H::googleEmail($input->email, false))),
            'sha256_phone_number' => self::list(H::hash(H::phone($input->phone, $input->defaultCountry, Platform::Google))),
            'address' => $address === [] ? null : [$address],
        ], fn ($v) => $v !== null);

        return array_filter([
            'client_id' => self::clientId($input),
            'timestamp_micros' => $input->occurredAt * 1_000_000,
            'user_data' => $userData === [] ? null : $userData,
            'events' => [[
                'name' => (string) config('igr-measurement.events')[$input->event]['google'],
                'params' => $params,
            ]],
        ], fn ($v) => $v !== null);
    }

    public function matchKeys(array $payload): array
    {
        $keys = ['browser_id'];
        $user = is_array($payload['user_data'] ?? null) ? $payload['user_data'] : [];
        if (! empty($user['sha256_email_address'])) {
            $keys[] = 'email';
        }
        if (! empty($user['sha256_phone_number'])) {
            $keys[] = 'phone';
        }

        return $keys;
    }

    public function send(AdDestination $destination, array $payload): DeliveryResult
    {
        // GA4 descarta en silencio un evento de hace más de 72 horas (0.69.8): se dice en vez de darlo por enviado.
        $micros = (int) ($payload['timestamp_micros'] ?? 0);
        if ($micros > 0 && $micros < (now()->getTimestamp() - self::MAX_AGE_HOURS * 3600 + 60) * 1_000_000) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'google:ga4_too_old', __('GA4 no recibe eventos de hace más de :hours horas; este ya no se puede enviar.', ['hours' => self::MAX_AGE_HOURS]));
        }
        try {
            $response = Http::timeout(10)->asJson()->post($this->url($destination, false), $payload);
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('Google Analytics', $e->getMessage());
        }

        // El Measurement Protocol responde 2xx aunque el evento sea inválido: se valida con «probar conexión».
        return $response->successful() ? DeliveryResult::delivered($response->status()) : ErrorTranslator::google($response, 'GA4');
    }

    public function test(AdDestination $destination): DeliveryResult
    {
        $payload = ['client_id' => '1234567890.1234567890', 'events' => [['name' => 'page_view', 'params' => ['engagement_time_msec' => 1]]]];
        try {
            $response = Http::timeout(10)->asJson()->post($this->url($destination, true), $payload);
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('Google Analytics', $e->getMessage());
        }
        $messages = (array) ($response->json('validationMessages') ?? []);
        if ($response->successful() && $messages === []) {
            // El servidor de validación de GA4 no revisa el secreto de la API (0.69.8): solo el que crea la plataforma
            // al conectar Google se sabe bueno; uno pegado a mano se confirma en Tiempo real.
            return $destination->linkedConnection() !== null
                ? DeliveryResult::delivered($response->status())
                : new DeliveryResult(DeliveryResult::DELIVERED, $response->status(), '', __('El ID de medición está bien. GA4 no revisa el secreto de la API en la prueba: confirma en GA4 → Informes → Tiempo real que lleguen los eventos.'));
        }
        $first = is_array($messages[0] ?? null) ? $messages[0] : [];

        return new DeliveryResult(DeliveryResult::FAILED, $response->status(), 'google:ga4_validation', __('GA4 rechazó el evento de prueba: :msg', ['msg' => (string) ($first['description'] ?? __('revisa el ID de medición y el secreto de la API.'))]));
    }

    private function url(AdDestination $destination, bool $debug): string
    {
        $base = (string) config($debug ? 'igr-measurement.google.ga4_debug_url' : 'igr-measurement.google.ga4_url');

        return $base.'?'.http_build_query(['measurement_id' => $destination->credential('measurement_id'), 'api_secret' => $destination->credential('api_secret')]);
    }

    /** El client_id del cookie _ga («GA1.1.123.456» → «123.456») o uno estable derivado del visitante. */
    public static function clientId(ConversionInput $input): string
    {
        $ga = $input->gaClientId;
        if ($ga !== null && preg_match('/(\d+\.\d+)$/', $ga, $m) === 1) {
            return $m[1];
        }
        $seed = $input->anonymousId ?? $input->contactId ?? $input->eventId;

        return sprintf('%u.%u', crc32('igr:'.$seed), crc32('igr2:'.$seed));
    }

    /** @return list<string>|null */
    private static function list(?string $hash): ?array
    {
        return $hash === null ? null : [$hash];
    }
}
