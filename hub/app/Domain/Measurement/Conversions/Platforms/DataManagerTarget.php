<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions\Platforms;

use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\ConversionTarget;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Measurement\Conversions\NeedsAction;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\GoogleAccessToken;
use App\Domain\Measurement\Support\UserDataHasher as H;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Google Data Manager API: conversiones mejoradas de compras y leads hacia
 * una acción de conversión de Google Ads (POST /v1/events:ingest, alcance
 * https://www.googleapis.com/auth/datamanager). En modo de prueba usa
 * validateOnly. Campos de userData/consent [verificar] contra la referencia.
 *
 * Que Google reciba el envío no quiere decir que lo cuente (0.80.0): devuelve un `requestId` y con él se pregunta después
 * (GET /v1/requestStatus:retrieve, mismo alcance) si lo aceptó o por qué no (`status()`, CheckGoogleDelivery).
 * https://developers.google.com/data-manager/api/devguides/diagnostics
 */
final class DataManagerTarget implements ConversionTarget, NeedsAction
{
    /** Evento de Imagina Growth → clave de la acción de conversión en el config del destino. */
    private const ACTIONS = ['order.paid' => 'conversion_action_purchase', 'form.submitted' => 'conversion_action_lead',
        'lead.qualified' => 'conversion_action_lead_qualified', 'lead.won' => 'conversion_action_lead_won', 'cta.clicked' => 'conversion_action_contact'];

    public function __construct(private readonly GoogleAccessToken $tokens) {}

    public function key(): string
    {
        return 'google_data_manager';
    }

    public function platform(): Platform
    {
        return Platform::Google;
    }

    public function supports(AdDestination $destination, string $event): bool
    {
        return $destination->platform === Platform::Google
            && isset(self::ACTIONS[$event])
            && $destination->credential(self::ACTIONS[$event]) !== null
            && $destination->credential('ads_customer_id') !== null
            && $destination->hasGoogleAuth();
    }

    public function lacksAction(AdDestination $destination, string $event): bool
    {
        return isset(self::ACTIONS[$event]) && $destination->credential(self::ACTIONS[$event]) === null;
    }

    public function build(ConversionInput $input, AdDestination $destination): array
    {
        $identifiers = [];
        if (($email = H::hash(H::googleEmail($input->email))) !== null) {
            $identifiers[] = ['emailAddress' => $email];
        }
        if (($phone = H::hash(H::phone($input->phone, $input->defaultCountry, Platform::Google))) !== null) {
            $identifiers[] = ['phoneNumber' => $phone];
        }
        $address = array_filter([
            'givenName' => H::hash(H::name($input->firstName, Platform::Google)),
            'familyName' => H::hash(H::name($input->lastName, Platform::Google)),
            'regionCode' => H::country($input->country) !== null ? strtoupper((string) H::country($input->country)) : null,
            'postalCode' => H::zip($input->zip),
        ], fn ($v) => $v !== null);
        // Google exige los cuatro datos de la dirección; sin el código postal la rechaza (0.69.8).
        if (isset($address['givenName'], $address['familyName'], $address['regionCode'], $address['postalCode'])) {
            $identifiers[] = ['address' => $address];
        }

        $event = array_filter([
            'transactionId' => $input->orderId ?? $input->eventId,
            'eventTimestamp' => CarbonImmutable::createFromTimestamp($input->occurredAt)->utc()->format('Y-m-d\TH:i:s\Z'),
            'conversionValue' => $input->value !== null ? round((float) $input->value, 2) : null,
            'currency' => $input->value !== null ? $input->currency : null,
            'eventSource' => (string) (config('igr-measurement.events')[$input->event]['google_event_source'] ?? 'WEB'),
            'userData' => $identifiers === [] ? null : ['userIdentifiers' => $identifiers],
            'adIdentifiers' => array_filter(['gclid' => $input->gclid, 'gbraid' => $input->gbraid, 'wbraid' => $input->wbraid]) ?: null,
        ], fn ($v) => $v !== null);

        $destinationBlock = array_filter([
            'operatingAccount' => ['accountType' => 'GOOGLE_ADS', 'accountId' => self::digits((string) $destination->credential('ads_customer_id'))],
            'loginAccount' => $destination->credential('ads_login_customer_id') !== null
                ? ['accountType' => 'GOOGLE_ADS', 'accountId' => self::digits((string) $destination->credential('ads_login_customer_id'))]
                : null,
            'productDestinationId' => (string) $destination->credential(self::ACTIONS[$input->event] ?? 'conversion_action_purchase'),
        ]);

        return array_filter([
            'destinations' => [$destinationBlock],
            'encoding' => 'HEX',
            // Solo se envía con consentimiento de marketing (ConversionRouter).
            'consent' => ['adUserData' => 'CONSENT_GRANTED', 'adPersonalization' => 'CONSENT_GRANTED'],
            'validateOnly' => ($destination->test_event_code ?? '') !== '' ? true : null,
            'events' => [$event],
        ], fn ($v) => $v !== null);
    }

    public function matchKeys(array $payload): array
    {
        $event = $payload['events'][0] ?? [];
        $keys = [];
        foreach ((array) ($event['userData']['userIdentifiers'] ?? []) as $identifier) {
            $keys[] = match (true) {
                isset($identifier['emailAddress']) => 'email',
                isset($identifier['phoneNumber']) => 'phone',
                default => 'name',
            };
        }
        if (! empty($event['adIdentifiers'])) {
            $keys[] = 'click_id';
        }

        return $keys;
    }

    public function send(AdDestination $destination, array $payload): DeliveryResult
    {
        // Google pide al menos un dato para reconocer a la persona (NO_IDENTIFIERS_PROVIDED): sin él ni se llama.
        if ($this->matchKeys($payload) === []) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'google:NO_IDENTIFIERS_PROVIDED', __('El evento no tenía con qué reconocer a la persona en Google (correo, teléfono o clic del anuncio).'));
        }
        try {
            $token = $this->tokens->for($destination);
            $response = Http::timeout(15)->withToken($token)->asJson()->post((string) config('igr-measurement.google.data_manager_url'), $payload);
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('Google', $e->getMessage());
        } catch (RuntimeException $e) {
            return ErrorTranslator::tokenFailure($e, 'google:oauth');
        }
        if ($response->successful()) {
            // Lo que Google aceptó pero avisa (un campo que ignoró): solo los nombres de los campos, nunca valores.
            $warnings = array_values(array_filter(array_map(fn ($w) => is_array($w) ? (string) ($w['field'] ?? '') : '', (array) ($response->json('fieldWarnings') ?? []))));
            if ($warnings !== []) {
                Log::warning('igr.measurement.google_field_warnings', ['destination' => $destination->id, 'fields' => array_slice($warnings, 0, 10)]);
            }

            // Una prueba (validateOnly) no se procesa: no hay nada que consultar después.
            $requestId = ($payload['validateOnly'] ?? false) === true ? '' : $response->json('requestId');

            return new DeliveryResult(DeliveryResult::DELIVERED, $response->status(), requestId: is_string($requestId) ? $requestId : '');
        }

        return ErrorTranslator::google($response, 'Data Manager');
    }

    /**
     * Qué hizo Google con un envío que ya recibió: lo contó (DELIVERED), lo rechazó (FAILED), no encontró el anuncio
     * (NOT_COUNTED) o lo sigue procesando (PROCESSING). RETRY si no contestó, y PROCESSING con código si no deja saberlo.
     */
    public function status(AdDestination $destination, string $requestId): DeliveryResult
    {
        $url = dirname((string) config('igr-measurement.google.data_manager_url')).'/requestStatus:retrieve';
        try {
            $response = Http::timeout(15)->withToken($this->tokens->for($destination))->get($url, ['requestId' => $requestId]);
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('Google', $e->getMessage());
        } catch (RuntimeException $e) {
            return self::unknown(ErrorTranslator::tokenFailure($e, 'google:oauth'));
        }
        if (! $response->successful()) {
            return self::unknown(ErrorTranslator::google($response, 'Data Manager'));
        }
        $status = $response->json('requestStatusPerDestination.0');
        $reasons = array_values(array_filter(array_map(fn ($e) => is_array($e) ? (string) ($e['reason'] ?? '') : '', (array) ($status['errorInfo']['errorCounts'] ?? []))));

        return match ($status['requestStatus'] ?? '') {
            'SUCCESS' => DeliveryResult::delivered($response->status()),
            'FAILED', 'PARTIAL_SUCCESS' => ErrorTranslator::googleProcessing($reasons),
            default => new DeliveryResult(DeliveryResult::PROCESSING, $response->status()),
        };
    }

    /** No poder preguntar no es un rechazo: se reintenta o queda sin confirmar, nunca como falla del envío. */
    private static function unknown(DeliveryResult $error): DeliveryResult
    {
        return $error->status === DeliveryResult::RETRY ? $error : new DeliveryResult(DeliveryResult::PROCESSING, $error->httpStatus, $error->errorCode, $error->message);
    }

    public function test(AdDestination $destination): DeliveryResult
    {
        $payload = $this->build(new ConversionInput(
            workspaceId: $destination->workspace_id, siteId: '', event: 'order.paid', eventId: 'igr-test', occurredAt: time(),
            sourceUrl: null, referrer: null, ip: null, userAgent: null, contactId: null, anonymousId: null, sessionId: null,
            // Un correo de ejemplo: sin ningún dato para reconocer a la persona, Google rechaza hasta la prueba.
            defaultCountry: 'CO', email: 'prueba@imagina.cloud', value: '1.00', currency: 'COP', orderId: 'igr-test-'.time(),
        ), $destination);
        $payload['validateOnly'] = true;

        return $this->send($destination, $payload);
    }

    private static function digits(string $id): string
    {
        return (string) preg_replace('/\D/', '', $id);
    }
}
