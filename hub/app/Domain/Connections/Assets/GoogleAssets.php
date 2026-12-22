<?php

declare(strict_types=1);

namespace App\Domain\Connections\Assets;

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Measurement\Support\GoogleAdsHeaders;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Lo que se elige después de autorizar Google:
 * - Google Ads API (v26): cuentas con `customers:listAccessibleCustomers` y, por cada una, su nombre y si es
 *   administradora (MCC); de una MCC, sus clientes directos (`customer_client`). Acciones de conversión con GAQL.
 *   https://developers.google.com/google-ads/api/docs/account-management/listing-accounts
 * - Google Analytics Admin API (v1beta): propiedades (`accountSummaries`), flujos web (`dataStreams`) y el
 *   secreto del Measurement Protocol (`measurementProtocolSecrets`, alcance analytics.edit). Si la propiedad no tiene
 *   confirmado el aviso de recolección de datos de usuario, Google no crea el secreto: con la casilla de la persona se
 *   confirma por la API (`acknowledgeUserDataCollection`, 0.59.2) y se vuelve a crear.
 *   https://developers.google.com/analytics/devguides/config/admin/v1/rest/v1beta/properties.dataStreams.measurementProtocolSecrets/create
 */
final class GoogleAssets
{
    private const MAX_CUSTOMERS = 20;

    /** Clientes de una cuenta de administrador (MCC) que se listan, en todos sus niveles. */
    private const MAX_CLIENTS = 200;

    /** Páginas de propiedades de Analytics (de 200) que se leen. */
    private const MAX_PAGES = 5;

    private const ADS = 'https://www.googleapis.com/auth/adwords';

    private const ANALYTICS = 'https://www.googleapis.com/auth/analytics.edit';

    /** `reason` del error cuando la propiedad pide confirmar el aviso de recolección de datos (la SPA muestra la casilla). */
    public const NEEDS_ACKNOWLEDGEMENT = 'ga4_acknowledgement';

    /** El texto exacto que pide `acknowledgeUserDataCollection`; la pantalla muestra su traducción. */
    public const ACKNOWLEDGEMENT = 'I acknowledge that I have the necessary privacy disclosures and rights from my end users for the collection and processing of their data, including the association of such data with the visitation information Google Analytics collects from my site and/or app property.';

    public function __construct(private readonly ConnectionTokens $tokens) {}

    /**
     * Google Ads y Analytics van cada uno por su lado (0.77.0, como `MetaAssets`): si Google no entrega uno, el otro se
     * puede elegir igual, y lo que falló va en `problems` con su motivo.
     *
     * @return array{ads_customers: list<array<string, mixed>>, properties: list<array<string, mixed>>, problems: list<array{part: string, message: string}>, scopes: array{ads: bool, data_manager: bool, analytics: bool}}
     */
    public function list(OAuthConnection $connection): array
    {
        $token = $this->tokens->accessToken($connection);
        $problems = [];
        $read = function (string $part, string $scope, callable $list) use ($connection, &$problems): array {
            try {
                return $connection->hasScope($scope) ? $list() : [];
            } catch (ConnectionError $e) {
                $problems[] = ['part' => $part, 'message' => $e->getMessage()];

                return [];
            }
        };
        /** @var list<array<string, mixed>> $customers */
        $customers = $read('ads', self::ADS, fn () => $this->customers($token));
        /** @var list<array<string, mixed>> $properties */
        $properties = $read('analytics', self::ANALYTICS, fn () => $this->properties($token));

        return [
            'ads_customers' => $customers,
            'properties' => $properties,
            'problems' => $problems,
            'scopes' => [
                'ads' => $connection->hasScope(self::ADS),
                'data_manager' => $connection->hasScope('https://www.googleapis.com/auth/datamanager'),
                'analytics' => $connection->hasScope(self::ANALYTICS),
            ],
        ];
    }

    /**
     * Las acciones de conversión con su tipo (0.69.8): Data Manager solo acepta `WEBPAGE` («Sitio web») para lo que pasa
     * en el sitio y `UPLOAD_CLICKS` («Importar» → clics) para el lead ganado; la pantalla ofrece en cada evento las que sirven.
     *
     * @return list<array{id: string, name: string, category: string|null, type: string|null}>
     */
    public function conversionActions(OAuthConnection $connection, string $customerId, ?string $loginCustomerId): array
    {
        $rows = $this->search($this->tokens->accessToken($connection), $customerId, $loginCustomerId,
            "SELECT conversion_action.id, conversion_action.name, conversion_action.category, conversion_action.type FROM conversion_action WHERE conversion_action.status = 'ENABLED'");
        $out = [];
        foreach ($rows as $row) {
            $action = (array) ($row['conversionAction'] ?? []);
            if (isset($action['id'])) {
                $out[] = ['id' => (string) $action['id'], 'name' => (string) ($action['name'] ?? $action['id']), 'category' => isset($action['category']) ? (string) $action['category'] : null,
                    'type' => isset($action['type']) ? (string) $action['type'] : null];
            }
        }

        return $out;
    }

    /** @return list<array{id: string, name: string, measurement_id: string}> */
    public function webStreams(OAuthConnection $connection, string $property): array
    {
        $response = $this->get($this->admin(self::property($property).'/dataStreams'), ['pageSize' => 50], $this->tokens->accessToken($connection));
        $out = [];
        foreach ((array) $response->json('dataStreams', []) as $stream) {
            $measurementId = $stream['webStreamData']['measurementId'] ?? null;
            if (($stream['type'] ?? '') === 'WEB_DATA_STREAM' && is_string($measurementId) && is_string($stream['name'] ?? null)) {
                $out[] = ['id' => $stream['name'], 'name' => (string) ($stream['displayName'] ?? $measurementId), 'measurement_id' => $measurementId];
            }
        }

        return $out;
    }

    /**
     * El ID de medición del flujo web y un secreto nuevo del Measurement Protocol para GA4. Si el flujo es el que ya se
     * usa, se conserva su clave (0.80.0): Google guarda pocas por flujo y cada una de más confunde.
     *
     * @param  array<string, mixed>  $saved  lo que ya tiene el destino (`measurement_id` y `api_secret`)
     * @return array{measurement_id: string, api_secret: string}
     */
    public function measurementProtocol(OAuthConnection $connection, string $stream, array $saved = []): array
    {
        if (! preg_match('#^properties/\d+/dataStreams/\d+$#', $stream)) {
            throw new ConnectionError(__('Ese flujo de datos de Analytics no es válido.'), 'asset');
        }
        $token = $this->tokens->accessToken($connection);
        $measurementId = $this->get($this->admin($stream), [], $token)->json('webStreamData.measurementId');
        if (! is_string($measurementId) || $measurementId === '') {
            throw new ConnectionError(__('Ese flujo de datos no es de un sitio web.'), 'asset');
        }
        if (($saved['measurement_id'] ?? null) === $measurementId && is_string($saved['api_secret'] ?? null) && $saved['api_secret'] !== '') {
            return ['measurement_id' => $measurementId, 'api_secret' => $saved['api_secret']];
        }
        try {
            $response = Http::withToken($token)->acceptJson()->timeout(15)->post($this->admin($stream.'/measurementProtocolSecrets'), ['displayName' => 'Imagina Growth']);
        } catch (ConnectionException) {
            throw new ConnectionError(__('No pudimos comunicarnos con Google. Vuelve a intentarlo en unos minutos.'), 'provider');
        }
        $secret = $response->json('secretValue');
        if (! $response->successful() || ! is_string($secret) || $secret === '') {
            if (self::needsAcknowledgement($response)) {
                // La propiedad no tiene confirmado el aviso de recolección de datos (0.59.2): la persona lo confirma con
                // una casilla y se acepta por la API (acknowledgeUserDataCollection) antes de volver a crear la clave.
                throw new ConnectionError(__('Google pide confirmar el aviso de recolección de datos de esta propiedad de Analytics antes de crear la clave. Marca la casilla y guarda otra vez.'), self::NEEDS_ACKNOWLEDGEMENT);
            }
            throw new ConnectionError(__('Analytics no creó la clave del Measurement Protocol (:msg). Créala en Analytics → Administrar → Flujos de datos → tu flujo web → Secretos de la API del Measurement Protocol y pégala en Medición → Google.', ['msg' => self::message($response)]), 'asset');
        }

        return ['measurement_id' => $measurementId, 'api_secret' => $secret];
    }

    /**
     * Confirma el aviso de recolección de datos de usuario de la propiedad del flujo, con el texto exacto que exige Google
     * (`ACKNOWLEDGEMENT`). Solo se llama cuando la persona marcó la casilla en la pantalla.
     * https://developers.google.com/analytics/devguides/config/admin/v1/rest/v1beta/properties/acknowledgeUserDataCollection
     */
    public function acknowledgeDataCollection(OAuthConnection $connection, string $stream): void
    {
        if (! preg_match('#^(properties/\d+)/dataStreams/\d+$#', $stream, $m)) {
            throw new ConnectionError(__('Ese flujo de datos de Analytics no es válido.'), 'asset');
        }
        try {
            $response = Http::withToken($this->tokens->accessToken($connection))->acceptJson()->timeout(15)
                ->post($this->admin($m[1].':acknowledgeUserDataCollection'), ['acknowledgement' => self::ACKNOWLEDGEMENT]);
        } catch (ConnectionException) {
            throw new ConnectionError(__('No pudimos comunicarnos con Google. Vuelve a intentarlo en unos minutos.'), 'provider');
        }
        if (! $response->successful()) {
            throw new ConnectionError($response->status() === 403
                ? __('Google no dejó confirmar el aviso: tu usuario necesita el rol Editor en esa propiedad de Analytics. Pídelo, o confírmalo en Analytics → Administrar → Recopilación de datos → «Confirmación de la recopilación de datos de usuario».')
                : __('Google no aceptó la confirmación del aviso (:msg).', ['msg' => self::message($response)]), 'asset');
        }
    }

    /** Google responde que falta el aviso de recolección de datos de usuario de la propiedad. */
    private static function needsAcknowledgement(Response $response): bool
    {
        return in_array($response->status(), [400, 403], true) && str_contains(strtolower(self::message($response)), 'acknowledg');
    }

    /** @return list<array{id: string, name: string, account: string}> */
    private function properties(string $token): array
    {
        $properties = [];
        // accountSummaries viene por páginas (0.69.8): con muchas cuentas, las propiedades de las siguientes faltaban.
        $page = null;
        for ($i = 0; $i < self::MAX_PAGES; $i++) {
            $response = $this->get($this->admin('accountSummaries'), array_filter(['pageSize' => 200, 'pageToken' => $page]), $token);
            foreach ((array) $response->json('accountSummaries', []) as $account) {
                foreach ((array) ($account['propertySummaries'] ?? []) as $p) {
                    if (is_string($p['property'] ?? null)) {
                        $properties[] = ['id' => $p['property'], 'name' => (string) ($p['displayName'] ?? $p['property']), 'account' => (string) ($account['displayName'] ?? '')];
                    }
                }
            }
            $page = $response->json('nextPageToken');
            if (! is_string($page) || $page === '') {
                break;
            }
        }

        return $properties;
    }

    /** @return list<array<string, mixed>> */
    private function customers(string $token): array
    {
        $response = $this->send('get', GoogleAdsHeaders::url('customers:listAccessibleCustomers'), [], $token, GoogleAdsHeaders::build(null, null));
        $out = [];
        foreach (array_slice((array) $response->json('resourceNames', []), 0, self::MAX_CUSTOMERS) as $name) {
            $id = (string) preg_replace('/\D/', '', (string) $name);
            if ($id === '') {
                continue;
            }
            $row = $this->search($token, $id, null, 'SELECT customer.id, customer.descriptive_name, customer.manager, customer.currency_code FROM customer LIMIT 1', false)[0] ?? [];
            $customer = (array) ($row['customer'] ?? []);
            $manager = (bool) ($customer['manager'] ?? false);
            $out[$id] = ['id' => $id, 'name' => (string) ($customer['descriptiveName'] ?? $id), 'manager' => $manager, 'currency' => $customer['currencyCode'] ?? null, 'login_customer_id' => null];
            if ($manager) {
                // También los de una MCC dentro de otra (nivel 2 y 3), y solo las cuentas activas (0.69.8). El nivel 0 es la MCC.
                $clients = $this->search($token, $id, $id, "SELECT customer_client.id, customer_client.descriptive_name, customer_client.manager, customer_client.currency_code FROM customer_client WHERE customer_client.level <= 3 AND customer_client.status = 'ENABLED'", false);
                foreach (array_slice($clients, 0, self::MAX_CLIENTS) as $client) {
                    $c = (array) ($client['customerClient'] ?? []);
                    $cid = (string) ($c['id'] ?? '');
                    if ($cid !== '' && ! isset($out[$cid]) && ! ($c['manager'] ?? false)) {
                        $out[$cid] = ['id' => $cid, 'name' => (string) ($c['descriptiveName'] ?? $cid), 'manager' => false, 'currency' => $c['currencyCode'] ?? null, 'login_customer_id' => $id];
                    }
                }
            }
        }

        return array_values($out);
    }

    /** @return list<array<string, mixed>> */
    private function search(string $token, string $customerId, ?string $loginCustomerId, string $gaql, bool $strict = true): array
    {
        $customer = (string) preg_replace('/\D/', '', $customerId);
        $response = $this->send('post', GoogleAdsHeaders::url("customers/{$customer}/googleAds:search"), ['query' => $gaql], $token, GoogleAdsHeaders::build(null, $loginCustomerId), $strict);
        $rows = [];
        foreach ((array) $response->json('results', []) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $url, array $body, string $token, array $headers, bool $strict = true): Response
    {
        try {
            $request = Http::withToken($token)->withHeaders($headers)->acceptJson()->timeout(20);
            $response = $method === 'get' ? $request->get($url) : $request->asJson()->post($url, $body);
        } catch (ConnectionException) {
            throw new ConnectionError(__('No pudimos comunicarnos con Google. Vuelve a intentarlo en unos minutos.'), 'provider');
        }
        if ($strict && ! $response->successful()) {
            // El error de quien no tiene Google Ads llega como una falla de credenciales: el motivo va en los detalles (0.77.0).
            throw new ConnectionError(str_contains($response->body(), 'NOT_ADS_USER')
                ? __('Esta cuenta de Google no tiene ninguna cuenta de Google Ads. Si usas otra, vuelve a conectar Google con ella.')
                : __('Google Ads no entregó la lista (:msg).', ['msg' => self::message($response)]), 'provider');
        }

        return $response;
    }

    /** @param array<string, mixed> $query */
    private function get(string $url, array $query, string $token): Response
    {
        try {
            $response = Http::withToken($token)->acceptJson()->timeout(15)->get($url, $query);
        } catch (ConnectionException) {
            throw new ConnectionError(__('No pudimos comunicarnos con Google. Vuelve a intentarlo en unos minutos.'), 'provider');
        }
        if (! $response->successful()) {
            throw new ConnectionError(__('Google Analytics no entregó la lista (:msg).', ['msg' => self::message($response)]), 'provider');
        }

        return $response;
    }

    private function admin(string $path): string
    {
        return rtrim((string) config('igr-connections.google.analytics_admin_url'), '/').'/'.ltrim($path, '/');
    }

    private static function property(string $property): string
    {
        $id = (string) preg_replace('/\D/', '', $property);
        if ($id === '') {
            throw new ConnectionError(__('Esa propiedad de Analytics no es válida.'), 'asset');
        }

        return 'properties/'.$id;
    }

    private static function message(Response $response): string
    {
        $message = $response->json('error.message') ?? $response->json('0.error.message');

        return is_string($message) ? mb_substr($message, 0, 200) : (string) $response->status();
    }
}
