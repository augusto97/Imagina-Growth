<?php

declare(strict_types=1);

namespace App\Domain\Connections\Actions;

use App\Domain\Connections\Assets\GoogleAssets;
use App\Domain\Connections\Assets\LinkedInAssets;
use App\Domain\Connections\Assets\TikTokAssets;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\MetaProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Measurement\AdSpend\SpendHistory;
use App\Domain\Measurement\Audiences\Jobs\SyncAudienceJob;
use App\Domain\Measurement\Conversions\LinkedInConversionRules;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\DestinationFields;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * Después de autorizar: el destino de Medición de esa plataforma (el que ya existe o uno nuevo) queda con los IDs
 * que se eligieron y con `oauth_connection_id`, así la Conversions API, Data Manager, la Events API, las audiencias
 * y el gasto usan la conexión. Los tokens pegados a mano no se borran: son el respaldo.
 *
 * 0.80.0: lo que llega vacío se quita («No usar»), lo que no llega se conserva, y al cambiar de cuenta se va lo que era
 * de la anterior (DestinationFields::merge). Sus audiencias se crean en la cuenta nueva.
 */
final class UseConnectionForMeasurement
{
    public function __construct(
        private readonly ConnectionTokens $tokens,
        private readonly GoogleAssets $google,
        private readonly TikTokAssets $tiktok,
        private readonly RecordAuditLog $audit,
        private readonly SpendHistory $history,
        private readonly MetaProvider $meta = new MetaProvider,
    ) {}

    /**
     * @param  array<string, string|null>  $input  IDs elegidos (dataset_id, ad_account_id, ads_customer_id, …); null: no usar
     * @param  bool  $acknowledge  la persona confirmó el aviso de recolección de datos de la propiedad de Analytics (0.59.2)
     *
     * @throws ConnectionError
     */
    public function handle(OAuthConnection $connection, array $input, bool $acknowledge = false): AdDestination
    {
        if ($connection->subject === SheetsConnection::SUBJECT) {
            throw new ConnectionError(__('Esta conexión es de Google Sheets.'), 'asset');
        }
        $platform = match ($connection->provider) {
            ConnectionProvider::Meta => Platform::Meta,
            ConnectionProvider::Google => Platform::Google,
            ConnectionProvider::TikTok => Platform::TikTok,
            ConnectionProvider::LinkedIn => Platform::LinkedIn,
            ConnectionProvider::MetaWhatsApp => throw new ConnectionError(__('Esta conexión es de WhatsApp.'), 'asset'),
            ConnectionProvider::Microsoft => throw new ConnectionError(__('Esta conexión es del calendario de Microsoft.'), 'asset'),
        };
        if (! $connection->isActive()) {
            throw ConnectionError::reconnect($connection->provider->label());
        }
        $destination = AdDestination::query()->where('platform', $platform->value)
            ->orderByRaw('oauth_connection_id = ? desc', [$connection->id])->orderBy('created_at')->first()
            ?? new AdDestination(['platform' => $platform, 'name' => $platform->label(), 'mode' => DestinationMode::ServerOnly, 'config' => []]);
        $ids = match ($platform) {
            Platform::Meta => $this->meta($connection, $input),
            Platform::Google => $this->google($connection, $input, $acknowledge, $destination->config ?? []),
            Platform::TikTok => $this->tiktok($connection, $input),
            Platform::LinkedIn => $this->linkedin($connection, $input),
        };
        $previousAccount = $destination->adAccount();
        $destination->useConfig(DestinationFields::merge($platform, $destination->config ?? [], $ids))
            ->fill(['oauth_connection_id' => $connection->id, 'status' => 'active']);
        $destination->forgetErrors()->forgetLinkedConnection();
        $destination->save();
        $this->audit->handle('measurement.destination_connected', $destination, ['platform' => $platform->value, 'connection' => $connection->publicId(), 'fields' => array_keys(array_filter($ids))], $destination->workspace_id);
        // Los últimos 90 días de gasto, en segundo plano (0.75.0); al volver a conectar, lo que haya quedado a medias.
        $this->history->start($destination, again: true);
        SyncAudienceJob::afterAccountChange($destination, $previousAccount);

        return $destination;
    }

    /**
     * @param  array<string, string|null>  $input
     * @return array<string, string|null>
     */
    private function meta(OAuthConnection $connection, array $input): array
    {
        $dataset = self::digits($input['dataset_id'] ?? null);
        $account = self::digits($input['ad_account_id'] ?? null);
        // Con uno de los dos alcanza (0.77.0): el píxel envía las ventas de la web; la cuenta trae el gasto y las audiencias.
        if ($dataset === null && $account === null) {
            throw new ConnectionError(__('Elige el píxel, la cuenta publicitaria o los dos.'), 'asset');
        }
        if ($dataset !== null) {
            // El conjunto de datos tiene que verse con este token (es del negocio que autorizó).
            $response = $this->meta->get($dataset, ['fields' => 'id,name'], $this->tokens->accessToken($connection));
            if (! $response->successful()) {
                throw new ConnectionError(__('Meta no deja usar ese conjunto de datos con esta conexión: :msg', ['msg' => MetaProvider::errorMessage($response)]), 'asset');
            }
        }
        $granted = $connection->asset('granted');
        $allowed = $granted['ads_management'] ?? $granted['ads_read'] ?? null;
        if ($account !== null && is_array($allowed) && ! in_array($account, $allowed, true) && ! in_array('act_'.$account, $allowed, true)) {
            throw new ConnectionError(__('Esa cuenta publicitaria no está entre las que autorizaste en Meta.'), 'asset');
        }

        return self::sent($input, ['dataset_id' => $dataset, 'ad_account_id' => $account]);
    }

    /**
     * @param  array<string, string|null>  $input
     * @param  array<string, mixed>  $saved
     * @return array<string, string|null>
     */
    private function google(OAuthConnection $connection, array $input, bool $acknowledge, array $saved): array
    {
        $out = [];
        // `contact` son los clics que valen (M06): tocar WhatsApp, llamar o escribir un correo, si el destino los envía.
        foreach (['ads_customer_id', 'ads_login_customer_id', 'conversion_action_purchase', 'conversion_action_lead', 'conversion_action_lead_qualified', 'conversion_action_lead_won', 'conversion_action_contact'] as $field) {
            $out[$field] = self::digits($input[$field] ?? null);
        }
        $out = self::sent($input, $out);
        $stream = $input['ga4_stream'] ?? null;
        if (array_key_exists('ga4_stream', $input) && ($stream === null || $stream === '')) {
            $out += ['measurement_id' => null, 'api_secret' => null];
        } elseif ($stream !== null) {
            try {
                $out += $this->google->measurementProtocol($connection, $stream, $saved);
            } catch (ConnectionError $e) {
                // La propiedad pide confirmar el aviso de recolección de datos (0.59.2): solo con la casilla marcada.
                if ($e->reason !== GoogleAssets::NEEDS_ACKNOWLEDGEMENT || ! $acknowledge) {
                    throw $e;
                }
                $this->google->acknowledgeDataCollection($connection, $stream);
                $this->audit->handle('connection.ga4_data_acknowledged', $connection, ['property' => (string) preg_replace('#/dataStreams/\d+$#', '', $stream)]);
                $out += $this->google->measurementProtocol($connection, $stream, $saved);
            }
        }
        $after = DestinationFields::merge(Platform::Google, $saved, $out);
        if (! isset($after['ads_customer_id']) && ! isset($after['measurement_id'])) {
            throw new ConnectionError(__('Elige la cuenta de Google Ads o la propiedad de Analytics.'), 'asset');
        }

        return $out;
    }

    /**
     * @param  array<string, string|null>  $input
     * @return array<string, string|null>
     */
    private function tiktok(OAuthConnection $connection, array $input): array
    {
        $advertiser = self::digits($input['advertiser_id'] ?? null);
        $pixel = isset($input['pixel_code']) && preg_match('/^[A-Z0-9]{8,40}$/i', (string) $input['pixel_code']) ? (string) $input['pixel_code'] : null;
        if ($advertiser === null || $pixel === null) {
            throw new ConnectionError(__('Elige el anunciante y el píxel de TikTok.'), 'asset');
        }
        $this->tiktok->assertAdvertiser($connection, $advertiser);

        return ['advertiser_id' => $advertiser, 'pixel_code' => $pixel];
    }

    /**
     * LinkedIn (0.66.0): la cuenta publicitaria (de las autorizadas; si no llega, la elegida en la conexión) y la regla de
     * conversión de cada evento que se haya elegido.
     *
     * @param  array<string, string|null>  $input
     * @return array<string, string|null>
     */
    private function linkedin(OAuthConnection $connection, array $input): array
    {
        if (array_key_exists('ad_account_id', $input) && $input['ad_account_id'] === null) {
            return ['ad_account_id' => null]; // «No usar» (0.80.0): sus reglas se van con ella
        }
        $account = self::digits($input['ad_account_id'] ?? null) ?? LinkedInApi::idOf(LinkedInAssets::adAccount($connection));
        $allowed = array_map(fn ($a) => is_array($a) ? (string) ($a['id'] ?? '') : '', (array) ($connection->asset('linkedin')['ad_accounts'] ?? []));
        if ($account === null || ! in_array($account, $allowed, true)) {
            throw new ConnectionError(__('Elige una de las cuentas publicitarias que autorizaste en LinkedIn.'), 'asset');
        }
        $out = ['ad_account_id' => $account];
        foreach (array_keys(LinkedInConversionRules::TYPES) as $slot) {
            $out['conversion_rule_'.$slot] = self::digits($input['conversion_rule_'.$slot] ?? null);
        }

        return ['ad_account_id' => $account] + self::sent($input, $out);
    }

    /**
     * Solo lo que la persona eligió o quitó: lo que no viene en la petición no se toca.
     *
     * @param  array<string, string|null>  $input
     * @param  array<string, string|null>  $values
     * @return array<string, string|null>
     */
    private static function sent(array $input, array $values): array
    {
        return array_intersect_key($values, $input);
    }

    private static function digits(?string $value): ?string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $value);

        return $digits !== '' ? $digits : null;
    }
}
