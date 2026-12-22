<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Http\Controllers;

use App\Domain\Measurement\AdSpend\ImportAdSpend;
use App\Domain\Measurement\AdSpend\SpendHistory;
use App\Domain\Measurement\Audiences\Jobs\SyncAudienceJob;
use App\Domain\Measurement\Conversions\NeedsAction;
use App\Domain\Measurement\Conversions\TargetRegistry;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\DestinationFields;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Destinos de conversiones (M06). Ver: viewDashboards. Crear, cambiar o
 * borrar: manageWorkspace (owner y admin). Los secretos nunca vuelven. Un destino
 * con `oauth_connection_id` (Conexiones con un clic) no necesita tokens pegados.
 */
final class DestinationController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET /api/w/{ws}/measurement/destinations */
    public function index(TargetRegistry $targets, ImportAdSpend $spend): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json([
            'destinations' => AdDestination::query()->orderBy('created_at')->get()
                ->map(fn (AdDestination $d) => self::present($d, $targets, $spend))->values(),
            'events' => self::eventCatalog(),
        ]);
    }

    /** POST /api/w/{ws}/measurement/destinations */
    public function store(Request $request, TargetRegistry $targets, ImportAdSpend $spend, SpendHistory $history): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $this->validated($request, null);
        $platform = Platform::from($data['platform']);
        $config = $this->credentials($platform, $data['credentials'] ?? [], [], []);
        $this->assertComplete($platform, $config);

        $destination = AdDestination::query()->create([
            'workspace_id' => $this->current->id(),
            'platform' => $platform,
            'name' => $data['name'] ?? $platform->label(),
            'config' => $config,
            'events_enabled' => $data['events_enabled'] ?? null,
            'mode' => DestinationMode::from($data['mode'] ?? 'server_only'),
            'pixel_id' => DestinationFields::pixelId($platform, $config),
            'test_event_code' => $data['test_event_code'] ?? null,
            'status' => 'active',
        ]);
        $this->audit->handle('measurement.destination_created', $destination, ['platform' => $platform->value, 'mode' => $destination->mode->value, 'credentials' => array_keys($config)], $this->current->id());
        $history->start($destination);

        return response()->json(self::present($destination, $targets, $spend), 201);
    }

    /** PATCH /api/w/{ws}/measurement/destinations/{destination} */
    public function update(Request $request, string $destination, TargetRegistry $targets, ImportAdSpend $spend, SpendHistory $history): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = $this->find($destination);
        $data = $this->validated($request, $model);
        $config = $this->credentials($model->platform, $data['credentials'] ?? [], $data['clear'] ?? [], $model->config);
        $this->assertComplete($model->platform, $config, $model);

        $previousAccount = $model->adAccount();
        $model->useConfig($config)->fill(['name' => $data['name'] ?? $model->name]);
        foreach (['events_enabled', 'test_event_code', 'status'] as $field) {
            if (array_key_exists($field, $data)) {
                $model->setAttribute($field, $data[$field]);
            }
        }
        if (isset($data['mode'])) {
            $model->mode = DestinationMode::from($data['mode']);
        }
        $model->save();
        $this->audit->handle('measurement.destination_updated', $model, [
            'fields' => array_values(array_diff(array_keys($data), ['credentials', 'clear'])),
            'credentials' => array_keys(array_filter((array) ($data['credentials'] ?? []), fn ($v) => is_string($v) && $v !== '')),
        ] + (($data['clear'] ?? []) !== [] ? ['cleared' => array_values($data['clear'])] : []), $this->current->id());
        // Si agregó o cambió la cuenta de anuncios, su gasto se trae desde ya (0.75.0).
        $history->start($model);
        SyncAudienceJob::afterAccountChange($model, $previousAccount);

        return response()->json(self::present($model, $targets, $spend));
    }

    /** DELETE /api/w/{ws}/measurement/destinations/{destination} */
    public function destroy(string $destination): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = $this->find($destination);
        $model->delete();
        $this->audit->handle('measurement.destination_deleted', $model, ['platform' => $model->platform->value], $this->current->id());

        return response()->json(['ok' => true]);
    }

    /** POST /api/w/{ws}/measurement/destinations/{destination}/test — «probar conexión» sin registrar conversiones reales. */
    public function test(string $destination, TargetRegistry $targets, ImportAdSpend $spend): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = $this->find($destination);
        $results = [];
        foreach ($targets->all() as $target) {
            if ($target->platform() !== $model->platform || ! self::configured($target->key(), $model)) {
                continue;
            }
            $result = $target->test($model);
            $results[] = ['target' => $target->key(), 'ok' => $result->isDelivered(), 'message' => $result->isDelivered() ? ($result->message !== '' ? $result->message : __('Conexión correcta.')) : $result->message];
        }
        if ($results === [] && $spend->supports($model)) {
            // La cuenta publicitaria sin píxel (0.77.0): lo que se prueba es que entregue el gasto.
            try {
                $spend->check($model);
                $results[] = ['target' => 'spend', 'ok' => true, 'message' => __('Conexión correcta.')];
            } catch (RuntimeException $e) {
                $results[] = ['target' => 'spend', 'ok' => false, 'message' => Pii::scrub($e->getMessage())];
            }
        }
        if ($results === []) {
            $results[] = ['target' => null, 'ok' => false, 'message' => __('Faltan credenciales para probar este destino.')];
        }

        return response()->json(['results' => $results, 'ok' => ! in_array(false, array_column($results, 'ok'), true)]);
    }

    /**
     * Catálogo de eventos que se pueden enviar y su nombre en cada plataforma.
     *
     * @return list<array<string, mixed>>
     */
    public static function eventCatalog(): array
    {
        $out = [];
        foreach ((array) config('igr-measurement.events') as $event => $map) {
            $out[] = ['event' => (string) $event] + (array) $map;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function present(AdDestination $d, TargetRegistry $targets, ImportAdSpend $spend): array
    {
        $names = array_map(fn (array $e) => (string) $e['event'], self::eventCatalog());
        $events = array_values(array_filter($names, fn (string $event) => $d->sends($event)));
        $endpoints = [];
        $sent = [];
        $missing = [];
        foreach ($targets->all() as $target) {
            if ($target->platform() === $d->platform) {
                $endpoints[$target->key()] = array_filter($names, fn (string $e) => $target->supports($d, $e)) !== [];
                $sent = [...$sent, ...array_filter($events, fn (string $e) => $target->supports($d, $e))];
                if ($target instanceof NeedsAction && self::configured($target->key(), $d)) {
                    $missing = [...$missing, ...array_filter($events, fn (string $e) => $target->lacksAction($d, $e))];
                }
            }
        }

        return [
            'id' => $d->publicId(),
            'platform' => $d->platform->value,
            'name' => $d->name,
            'mode' => $d->mode->value,
            'pixel_id' => $d->pixel_id,
            'events_enabled' => $events,
            // Lo que de verdad sale con lo que hay configurado y a lo que le falta su acción o su regla (0.80.0).
            'events_sent' => array_values(array_intersect($events, $sent)),
            'events_missing' => array_values(array_intersect($events, $missing)),
            'test_event_code' => $d->test_event_code,
            'status' => $d->status,
            'last_error' => $d->last_error,
            'last_delivered_at' => $d->last_delivered_at?->toIso8601String(),
            'parts' => self::parts($d, $targets, $spend),
            'credentials' => DestinationFields::present($d->platform, $d->config ?? []),
            'connection' => ($c = $d->linkedConnection()) !== null
                ? ['id' => $c->publicId(), 'provider' => $c->provider->value, 'status' => $c->status, 'account_name' => $c->account_name]
                : null,
            'endpoints' => $endpoints,
            'spend_import' => $spend->supports($d),
            // LinkedIn (0.66.0): la regla de conversión elegida para cada evento.
            'linkedin' => $d->platform === Platform::LinkedIn ? ['slots' => LinkedInRulesController::slots($d)] : null,
            'created_at' => $d->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    /**
     * Cada envío del destino por separado (0.77.0): su última entrega y lo que falla, y al final el gasto, con el último
     * día que ya se trajo. Así se ve que Google Ads no recibe nada aunque Analytics sí.
     *
     * `sent_at` (0.80.0): lo último que Google recibió, aunque todavía no diga si lo cuenta.
     *
     * @return list<array{key: string, error: string|null, delivered_at: string|null, sent_at: string|null, until: string|null}>
     */
    private static function parts(AdDestination $d, TargetRegistry $targets, ImportAdSpend $spend): array
    {
        $parts = [];
        foreach ($targets->all() as $target) {
            $delivery = $d->deliveries[$target->key()] ?? [];
            if ($target->platform() === $d->platform && (self::configured($target->key(), $d) || ($delivery['error'] ?? null) !== null)) {
                $parts[] = ['key' => $target->key(), 'error' => $delivery['error'] ?? null, 'delivered_at' => $delivery['delivered_at'] ?? null, 'sent_at' => $delivery['sent_at'] ?? null, 'until' => null];
            }
        }
        if ($spend->supports($d) || $d->spend_error !== null) {
            $parts[] = ['key' => 'spend', 'error' => $d->spend_error, 'delivered_at' => null, 'sent_at' => null, 'until' => $d->spend_through?->toDateString()];
        }

        return $parts;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?AdDestination $existing): array
    {
        $platform = $existing?->platform->value ?? (string) $request->input('platform');
        $secrets = Platform::tryFrom($platform) !== null ? DestinationFields::for(Platform::from($platform)) : [];
        $fields = array_keys($secrets);
        $rules = [
            'platform' => $existing === null ? ['required', Rule::enum(Platform::class)] : ['prohibited'],
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'mode' => ['sometimes', Rule::enum(DestinationMode::class)],
            'events_enabled' => ['sometimes', 'nullable', 'array'],
            'events_enabled.*' => ['string', Rule::in(array_keys(config('igr-measurement.events')))],
            'test_event_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'status' => ['sometimes', 'in:active,paused'],
            'credentials' => ['sometimes', 'array'],
            // Los datos que se quitan (0.80.0): vacío en `credentials` conserva lo guardado, porque un secreto no se vuelve a mostrar.
            'clear' => ['sometimes', 'array'],
            'clear.*' => ['string', Rule::in(array_keys(array_filter($secrets, fn (bool $secret) => ! $secret)))],
        ];
        foreach ($fields as $field) {
            $rules['credentials.'.$field] = ['nullable', 'string', 'max:2048'];
        }

        return $request->validate($rules);
    }

    /**
     * Mezcla las credenciales nuevas sobre las guardadas: un campo vacío o ausente conserva el valor, y los de `clear`
     * se quitan. Al cambiar de cuenta se va lo que era de la anterior (0.80.0).
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $clear
     * @param  array<string, mixed>  $current
     * @return array<string, string>
     */
    private function credentials(Platform $platform, array $input, array $clear, array $current): array
    {
        $new = array_fill_keys($clear, null);
        foreach (array_keys(DestinationFields::for($platform)) as $field) {
            $value = $input[$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $new[$field] = trim($value);
            }
        }
        $config = DestinationFields::merge($platform, $current, $new);
        if ($platform === Platform::Google && isset($current['api_secret'], $config['measurement_id']) && ! isset($config['api_secret'])) {
            throw ValidationException::withMessages(['credentials.api_secret' => __('Pega el secreto de la API de esa propiedad: el que había es de la anterior.')]);
        }

        return array_filter($config, fn ($v) => is_string($v) && $v !== '');
    }

    /** @param array<string, string> $config */
    private function assertComplete(Platform $platform, array $config, ?AdDestination $existing = null): void
    {
        if ($existing?->linkedConnection() !== null) {
            return;  // los tokens salen de la conexión; los IDs se eligieron al conectar
        }
        $missing = match ($platform) {
            Platform::Meta => self::missingForMeta($config),
            Platform::TikTok => array_diff(['pixel_code', 'access_token'], array_keys($config)),
            Platform::Google => (isset($config['measurement_id'], $config['api_secret']) || isset($config['ads_customer_id'], $config['oauth_refresh_token'])) ? [] : ['measurement_id', 'api_secret'],
            // LinkedIn no tiene token para pegar: se conecta en Conexiones (0.66.0).
            Platform::LinkedIn => throw ValidationException::withMessages(['platform' => __('LinkedIn se conecta con un clic en Conexiones; después eliges aquí la regla de conversión de cada evento.')]),
        };
        if ($missing !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_map(fn ($f) => 'credentials.'.$f, $missing), __('Este dato es obligatorio para la plataforma.')));
        }
    }

    /**
     * Meta con el píxel (ventas de la web), la cuenta publicitaria (gasto y audiencias) o los dos (0.77.0), y su token.
     *
     * @param  array<string, string>  $config
     * @return list<string>
     */
    private static function missingForMeta(array $config): array
    {
        $account = ! isset($config['dataset_id']) && isset($config['ad_account_id']);
        $missing = isset($config['dataset_id']) || $account ? [] : ['dataset_id'];
        if (! isset($config['access_token']) && ! ($account && isset($config['ads_access_token']))) {
            $missing[] = 'access_token';
        }

        return $missing;
    }

    private static function configured(string $targetKey, AdDestination $destination): bool
    {
        return match ($targetKey) {
            'meta_capi' => $destination->credential('dataset_id') !== null && $destination->credential('access_token') !== null,
            'ga4' => $destination->credential('measurement_id') !== null && $destination->credential('api_secret') !== null,
            'google_data_manager' => $destination->credential('ads_customer_id') !== null && $destination->hasGoogleAuth(),
            'tiktok_events' => $destination->credential('pixel_code') !== null && $destination->credential('access_token') !== null,
            'linkedin_capi' => $destination->credential('ad_account_id') !== null && $destination->linkedConnection()?->isActive() === true,
            default => false,
        };
    }

    private function find(string $publicId): AdDestination
    {
        return AdDestination::findByPublicId($publicId) ?? abort(404);
    }
}
