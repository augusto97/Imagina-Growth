<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions;

use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;

/**
 * Reglas de conversión de LinkedIn de una cuenta publicitaria (0.66.0): listar las de la Conversions API y crear la de
 * un evento desde Medición. https://learn.microsoft.com/linkedin/marketing/integrations/ads-reporting/conversions-api
 *
 * - Listar: `GET /rest/conversions?q=account&account={urn}`; solo sirven las de método CONVERSIONS_API.
 * - Crear: `POST /rest/conversions?autoAssociationType=ALL_CAMPAIGNS` con el tipo del evento, 30 días después del clic y
 *   7 después de ver el anuncio, último toque por campaña. LinkedIn la asocia sola a las campañas de la cuenta (hasta
 *   200); las que se creen después se asocian en Campaign Manager → Medición → Seguimiento de conversiones.
 */
class LinkedInConversionRules
{
    /** Clave del evento en Imagina Growth (`igr-measurement.events.*.linkedin`) → tipo de la regla en LinkedIn. */
    public const TYPES = [
        'purchase' => 'PURCHASE',
        'lead' => 'LEAD',
        'sign_up' => 'SIGN_UP',
        'add_to_cart' => 'ADD_TO_CART',
        'start_checkout' => 'START_CHECKOUT',
        'view_content' => 'VIEW_CONTENT',
        'contact' => 'CONTACT',
        // «Identified lead as a qualified lead» (0.80.0): https://learn.microsoft.com/linkedin/marketing/integrations/ads-reporting/conversions-api-schema
        'lead_qualified' => 'QUALIFIED_LEAD',
        // Lead ganado (venta cerrada fuera de la tienda) [verificar si conviene SALES_QUALIFIED_LEAD].
        'lead_won' => 'PURCHASE',
    ];

    public function __construct(private readonly LinkedInApi $api) {}

    /**
     * Las reglas de la Conversions API de la cuenta (propias y compartidas en el Business Manager).
     *
     * @return list<array{id: string, urn: string, name: string, type: string, enabled: bool}>
     *
     * @throws ConnectionError
     */
    public function list(OAuthConnection $connection, string $adAccountId): array
    {
        $response = $this->api->get($connection, 'conversions', [
            'q' => 'account',
            'account' => LinkedInApi::urn('urn:li:sponsoredAccount:'.$adAccountId),
            'conversionOwnershipTypes' => 'List(OWNED,SHARED)',
        ]);
        if (! $response->successful()) {
            throw new ConnectionError(LinkedInApi::message($response), 'provider');
        }
        $out = [];
        foreach ((array) $response->json('elements', []) as $rule) {
            if (! is_array($rule) || ($rule['conversionMethod'] ?? null) !== 'CONVERSIONS_API' || LinkedInApi::idOf($rule['id'] ?? null) === null) {
                continue;
            }
            $id = (string) LinkedInApi::idOf($rule['id']);
            $out[] = [
                'id' => $id,
                'urn' => 'urn:lla:llaPartnerConversion:'.$id,
                'name' => mb_substr(is_string($rule['name'] ?? null) ? $rule['name'] : $id, 0, 160),
                'type' => is_string($rule['type'] ?? null) ? $rule['type'] : '',
                'enabled' => (bool) ($rule['enabled'] ?? false),
            ];
        }

        return $out;
    }

    /**
     * Crea la regla de un evento en la cuenta y la asocia a sus campañas.
     *
     * @return array{id: string, urn: string, name: string, type: string, enabled: bool}
     *
     * @throws ConnectionError
     */
    public function create(OAuthConnection $connection, string $adAccountId, string $slot, string $name): array
    {
        $type = self::TYPES[$slot] ?? throw new ConnectionError(__('Ese evento no se envía a LinkedIn.'), 'asset');
        $response = $this->api->post($connection, 'conversions', [
            'name' => mb_substr($name, 0, 100),
            'account' => 'urn:li:sponsoredAccount:'.$adAccountId,
            'conversionMethod' => 'CONVERSIONS_API',
            'type' => $type,
            'postClickAttributionWindowSize' => 30,
            'viewThroughAttributionWindowSize' => 7,
            'attributionType' => 'LAST_TOUCH_BY_CAMPAIGN',
        ], ['autoAssociationType' => 'ALL_CAMPAIGNS']);
        $id = LinkedInApi::idOf($response->json('id')) ?? LinkedInApi::idOf($response->header('x-restli-id'));
        if (! $response->successful() || $id === null) {
            throw new ConnectionError(__('LinkedIn no creó la regla de conversión. :msg', ['msg' => LinkedInApi::message($response)]), 'provider');
        }

        return ['id' => $id, 'urn' => 'urn:lla:llaPartnerConversion:'.$id, 'name' => mb_substr($name, 0, 100), 'type' => $type, 'enabled' => true];
    }
}
