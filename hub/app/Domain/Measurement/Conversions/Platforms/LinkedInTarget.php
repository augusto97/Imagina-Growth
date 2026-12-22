<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions\Platforms;

use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\ConversionTarget;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Measurement\Conversions\LinkedInConversionRules;
use App\Domain\Measurement\Conversions\NeedsAction;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\UserDataHasher as H;

/**
 * Conversions API de LinkedIn (0.66.0): `POST /rest/conversionEvents`, un evento por llamada, con el token de la
 * conexión de LinkedIn (se renueva solo). Cada evento va a la regla de conversión que el destino eligió para él
 * (`conversion_rule_{clave}`, método CONVERSIONS_API); sin regla, ese evento no se envía.
 * https://learn.microsoft.com/linkedin/marketing/integrations/ads-reporting/conversions-api
 *
 * - Para cruzar a la persona: el correo con SHA-256, el teléfono con SHA-256 (E.164 sin «+», desde 202611), el clic del
 *   anuncio (`li_fat_id` → LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID), la IP v4 del evento, el nombre y apellido con SHA-256
 *   (`hashedFirstName`/`hashedLastName`, desde 202609 [verificar la normalización]), la empresa y el cargo si se
 *   conocen y, en un lead de un formulario de LinkedIn, la respuesta (`lead`).
 * - `eventId` es el ID del evento de Imagina Growth: LinkedIn lo usa para no contar dos veces lo que también mandó el
 *   Insight Tag con el mismo ID.
 * - Valor y moneda en las compras (y en lo que traiga valor).
 * LinkedIn no tiene modo de prueba: «Probar conexión» revisa que cada regla elegida exista, esté prendida y sea de la
 * Conversions API, sin mandar conversiones.
 */
final class LinkedInTarget implements ConversionTarget, NeedsAction
{
    public function __construct(private readonly LinkedInApi $api, private readonly LinkedInConversionRules $rules) {}

    public function key(): string
    {
        return 'linkedin_capi';
    }

    public function platform(): Platform
    {
        return Platform::LinkedIn;
    }

    public function supports(AdDestination $destination, string $event): bool
    {
        $slot = config('igr-measurement.events')[$event]['linkedin'] ?? null;

        return $destination->platform === Platform::LinkedIn
            && is_string($slot)
            && self::rule($destination, $slot) !== null
            && $destination->linkedConnection()?->isActive() === true;
    }

    public function lacksAction(AdDestination $destination, string $event): bool
    {
        $slot = config('igr-measurement.events')[$event]['linkedin'] ?? null;

        return is_string($slot) && self::rule($destination, $slot) === null;
    }

    /** El ID de la regla elegida para una clave de evento (`purchase`, `lead`…), o null. */
    public static function rule(AdDestination $destination, string $slot): ?string
    {
        $id = (string) preg_replace('/\D/', '', (string) $destination->credential('conversion_rule_'.$slot));

        return $id !== '' ? $id : null;
    }

    public function build(ConversionInput $input, AdDestination $destination): array
    {
        $slot = (string) (config('igr-measurement.events')[$input->event]['linkedin'] ?? '');
        $ids = [];
        $email = H::hash(H::email($input->email));
        if ($email !== null) {
            $ids[] = ['idType' => 'SHA256_EMAIL', 'idValue' => $email];
        }
        $phone = H::hash(H::phone($input->phone, $input->defaultCountry, Platform::LinkedIn));
        if ($phone !== null) {
            $ids[] = ['idType' => 'SHA256_PHONE', 'idValue' => $phone];
        }
        if ($input->liFatId !== null && $input->liFatId !== '') {
            $ids[] = ['idType' => 'LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID', 'idValue' => mb_substr($input->liFatId, 0, 200)];
        }
        // Solo IPv4 en texto: LinkedIn no acepta IPv6 en PLAINTEXT_IP_ADDRESS.
        if ($input->ip !== null && filter_var($input->ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $ids[] = ['idType' => 'PLAINTEXT_IP_ADDRESS', 'idValue' => $input->ip];
        }
        $first = self::hashedName($input->firstName);
        $last = self::hashedName($input->lastName);
        // `userInfo` solo con los dos nombres: desde la 202609, si va, LinkedIn exige el nombre y el apellido y rechaza
        // el evento entero sin ellos. Sin el par, no va nada (ni empresa, ni cargo, ni país).
        // https://learn.microsoft.com/linkedin/marketing/integrations/ads-reporting/conversions-api-schema
        $info = $first !== null && $last !== null ? array_filter([
            'hashedFirstName' => $first,
            'hashedLastName' => $last,
            'companyName' => $input->companyName !== null && trim($input->companyName) !== '' ? mb_substr(trim($input->companyName), 0, 100) : null,
            'title' => $input->jobTitle !== null && trim($input->jobTitle) !== '' ? mb_substr(trim($input->jobTitle), 0, 100) : null,
            'countryCode' => $input->country !== null && preg_match('/^[A-Za-z]{2}$/', $input->country) === 1 ? strtoupper($input->country) : null,
        ], fn ($v) => $v !== null) : [];
        $value = $input->value !== null && is_numeric($input->value) && $input->currency !== null && $input->currency !== ''
            ? ['currencyCode' => strtoupper($input->currency), 'amount' => number_format((float) $input->value, 2, '.', '')]
            : null;

        return array_filter([
            'conversion' => 'urn:lla:llaPartnerConversion:'.(self::rule($destination, $slot) ?? '0'),
            'conversionHappenedAt' => $input->occurredAt * 1000,
            'conversionValue' => $value,
            'user' => array_filter([
                // LinkedIn pide `userIds` aunque vaya vacío (se cruza con el lead o con el nombre).
                'userIds' => $ids,
                'userInfo' => $info !== [] ? $info : null,
                'lead' => $input->linkedinLead,
            ], fn ($v) => $v !== null),
            'eventId' => $input->eventId,
        ], fn ($v) => $v !== null);
    }

    public function matchKeys(array $payload): array
    {
        $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
        $map = ['SHA256_EMAIL' => 'email', 'SHA256_PHONE' => 'phone', 'LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID' => 'click_id', 'PLAINTEXT_IP_ADDRESS' => 'ip'];
        $keys = [];
        foreach ((array) ($user['userIds'] ?? []) as $id) {
            if (is_array($id) && isset($map[$id['idType'] ?? ''])) {
                $keys[] = $map[$id['idType']];
            }
        }
        if (isset($user['userInfo']['hashedFirstName'])) {
            $keys[] = 'name';
        }
        if (isset($user['lead'])) {
            $keys[] = 'lead';
        }

        return array_values(array_unique($keys));
    }

    public function send(AdDestination $destination, array $payload): DeliveryResult
    {
        $connection = $destination->linkedConnection();
        if ($connection === null || ! $connection->isActive()) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'linkedin:connection', __('La conexión con LinkedIn se cerró o venció. Vuelve a conectarla en Conexiones.'));
        }
        if ($this->matchKeys($payload) === []) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'linkedin:no_match', __('El evento no tenía con qué reconocer a la persona en LinkedIn (correo, teléfono, clic del anuncio o nombre).'));
        }
        try {
            $response = $this->api->post($connection, 'conversionEvents', $payload);
        } catch (ConnectionError $e) {
            return new DeliveryResult($e->permanent ? DeliveryResult::FAILED : DeliveryResult::RETRY, 0, $e->permanent ? 'linkedin:401' : 'connection', $e->getMessage());
        }
        if ($response->successful()) {
            return DeliveryResult::delivered($response->status());
        }

        return ErrorTranslator::linkedin($response);
    }

    public function test(AdDestination $destination): DeliveryResult
    {
        $connection = $destination->linkedConnection();
        $account = $destination->credential('ad_account_id');
        if ($connection === null || ! $connection->isActive() || $account === null) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'linkedin:connection', __('Conecta LinkedIn en Conexiones y elige la cuenta publicitaria.'));
        }
        try {
            $rules = collect($this->rules->list($connection, $account))->keyBy('id');
        } catch (ConnectionError $e) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'linkedin:rules', $e->getMessage());
        }
        $chosen = array_filter(array_map(fn (string $slot) => self::rule($destination, $slot), array_keys(LinkedInConversionRules::TYPES)));
        if ($chosen === []) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'linkedin:no_rules', __('Elige o crea la regla de conversión de al menos un evento (compra o lead).'));
        }
        foreach ($chosen as $id) {
            $rule = $rules->get($id);
            if ($rule === null || ! $rule['enabled']) {
                return new DeliveryResult(DeliveryResult::FAILED, 404, 'linkedin:rule', __('La regla de conversión :id no existe o está apagada en LinkedIn. Elige otra o créala de nuevo.', ['id' => $id]));
            }
        }

        return DeliveryResult::delivered();
    }

    /**
     * Nombre como lo pide LinkedIn antes del SHA-256: minúsculas, sin espacios ni signos de puntuación, en UTF-8 (las
     * tildes se quedan): «María José» → «maríajosé», «De la Torre» → «delatorre».
     */
    public static function normalizedName(?string $name): string
    {
        return $name !== null ? (string) preg_replace('/[\p{P}\p{S}\s]+/u', '', mb_strtolower(trim($name))) : '';
    }

    private static function hashedName(?string $name): ?string
    {
        $name = self::normalizedName($name);

        return $name !== '' ? hash('sha256', $name) : null;
    }
}
