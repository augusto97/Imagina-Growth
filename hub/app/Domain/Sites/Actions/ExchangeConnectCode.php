<?php

declare(strict_types=1);

namespace App\Domain\Sites\Actions;

use App\Domain\Sites\Addresses\DiscardHeldBatches;
use App\Domain\Sites\Addresses\ReleaseHeldBatches;
use App\Domain\Sites\Addresses\RelocateSite;
use App\Domain\Sites\Addresses\StoreAddress;
use App\Domain\Sites\Exceptions\ConnectException;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Models\SiteConnectCode;
use App\Domain\Sites\Queries\ConnectOptions;
use App\Domain\Sites\Sales\SiteSales;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Support\SiteKeys;
use App\Domain\Sites\Support\SiteSignatures;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Jobs\DetectBrandKitJob;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * Canje del código por las claves del sitio (api-connector.md §3.3).
 * Si el sitio ya existe en el espacio de trabajo (la misma dirección), se reconecta
 * con un secreto nuevo en lugar de crear otro. Si es una tienda que cambió de dirección (0.84.0, `same_as` al crear el
 * código), el mismo sitio sigue en la nueva: sus pedidos no se repiten al volver a importar la historia.
 */
final class ExchangeConnectCode
{
    public function __construct(private RecordAuditLog $audit, private CurrentWorkspace $current, private RelocateSite $relocate, private SiteSales $sales) {}

    /** `rest_url` está en el host del sitio: el mismo, con o sin «www.» (cualquier puerto). */
    public static function sameSite(string $restUrl, string $siteHost): bool
    {
        $host = SiteKeys::host($restUrl);

        return $host !== null && rtrim($host, '.') === rtrim($siteHost, '.');
    }

    /**
     * @param  array<string, mixed>  $input  validado por el controlador
     * @return array<string, mixed>
     */
    public function handle(array $input): array
    {
        $normalized = SiteKeys::normalizeCode((string) $input['code']);
        $code = $normalized === null ? null : SiteConnectCode::withoutWorkspaceScope()
            ->where('code_hash', SiteKeys::hashCode($normalized))
            ->first();

        if ($code === null || $code->used_at !== null || $code->expires_at->isPast()) {
            throw new ConnectException('invalid_code', __('El código no es válido o ya venció.'));
        }
        if ($code->nonce !== null && ! hash_equals($code->nonce, (string) ($input['nonce'] ?? ''))) {
            throw new ConnectException('nonce_mismatch', __('La conexión no coincide con la que se inició desde el sitio.'));
        }
        $host = SiteKeys::host((string) $input['site_url']);
        $address = StoreAddress::parse((string) $input['site_url']);
        if ($host === null || $address === null || ($code->site_host !== null && $code->site_host !== $host)) {
            throw new ConnectException('site_mismatch', __('La URL del sitio no coincide con la del código.'));
        }
        // Los comandos van a `rest_url`: en el mismo sitio, no a otro servidor (0.42.0).
        if (isset($input['rest_url']) && ! self::sameSite((string) $input['rest_url'], $host)) {
            throw new ConnectException('rest_url_invalid', __('La dirección de la API del sitio debe estar en el mismo dominio del sitio.'));
        }

        // Un solo uso, incluso con dos canjes simultáneos.
        $claimed = SiteConnectCode::withoutWorkspaceScope()->whereKey($code->id)->whereNull('used_at')->update(['used_at' => now()]);
        if ($claimed !== 1) {
            throw new ConnectException('invalid_code', __('El código no es válido o ya venció.'));
        }

        $workspace = Workspace::query()->findOrFail($code->workspace_id);

        return $this->current->run($workspace, function () use ($workspace, $code, $input, $host, $address): array {
            $secret = SiteKeys::secret();
            $moved = null; // la fila de la dirección nueva, si algo esperaba ahí
            $from = null;

            $site = DB::transaction(function () use ($workspace, $code, $input, $host, $address, $secret, &$moved, &$from): Site {
                $site = $this->existing($code, $address, $host);
                $attributes = [
                    'platform' => $input['platform'] ?? $code->platform ?? 'woocommerce',
                    // Una web que estaba con la línea de código y ahora tiene el plugin (0.95.0) sigue con su historial.
                    'install' => SiteCapabilities::PLUGIN,
                    'name' => $input['name'] ?? $code->name ?? $host,
                    'url' => rtrim((string) $input['site_url'], '/'),
                    'host' => $host,
                    'rest_url' => $input['rest_url'] ?? null,
                    'secret' => $secret,
                    'secret_rotated_at' => now(),
                    'previous_secret' => null,
                    'previous_secret_expires_at' => null,
                    'pending_secret' => null,
                    'pending_secret_at' => null,
                    'status' => Site::STATUS_CONNECTED,
                    'timezone' => $input['timezone'] ?? $workspace->timezone,
                    'currency' => $input['currency'] ?? $workspace->currency,
                    'plugin_version' => $input['plugin_version'] ?? null,
                    'wp_version' => $input['wp_version'] ?? null,
                    'wc_version' => $input['wc_version'] ?? null,
                    'php_version' => $input['php_version'] ?? null,
                    'capabilities' => $input['capabilities'] ?? [],
                    'connected_at' => now(),
                    'last_seen_at' => now(),
                ];
                if ($site === null) {
                    $site = Site::query()->create($attributes + ['public_key' => SiteKeys::publicKey(), 'domains' => array_values(array_unique([$host, 'www.'.$host]))]);
                } else {
                    $current = StoreAddress::parse($site->url);
                    if ($current !== null && ! $address->belongsTo($site)) {
                        $from = $current->label();
                        $moved = $this->relocate->handle($site, $address, $input['rest_url'] ?? null);
                    } elseif ($current !== null && $current->label() !== $address->label()) {
                        // La misma tienda vista en otro idioma o por su otro dominio: su dirección no cambia.
                        unset($attributes['url'], $attributes['host'], $attributes['rest_url']);
                    }
                    // Quien lo reconecta dice dónde está: no queda ningún cambio de dirección por confirmar.
                    $site->forceFill($attributes + ['removed_at' => null, 'address_auto' => null, 'address_seen_at' => now()]);
                    $site->forceFill(['domains' => $this->relocate->domains($site)])->save();
                }
                $code->forceFill(['site_id' => $site->id])->save();

                return $site;
            });

            $this->audit->handle('site.connected', $site, ['host' => $host, 'plugin_version' => $site->getAttribute('plugin_version')], $workspace->id, $workspace->account_id, $code->getAttribute('created_by'));
            if ($from !== null) {
                $this->audit->handle('site.address_moved', $site, ['before' => ['host' => $from], 'after' => ['host' => $address->label()]], $workspace->id, $workspace->account_id, $code->getAttribute('created_by'));
            }
            $this->settleHeld($site, $address, $moved);
            $this->sales->include($site);

            // Kit de marca (0.30.0, modulos.md M01): el logo y los colores de la portada, en la cola y sin frenar la conexión.
            if (DetectBrandKitJob::shouldRunOnConnect($workspace)) {
                DetectBrandKitJob::dispatch($workspace->id, $site->id);
            }

            $ingest = rtrim((string) config('igr.urls.ingest'), '/');

            return [
                'site_id' => $site->publicId(),
                'public_key' => $site->public_key,
                'secret' => $secret,
                'workspace' => [
                    'id' => $workspace->publicId(),
                    'name' => $workspace->name,
                    'country' => $workspace->country,
                    'timezone' => $workspace->timezone,
                    'currency' => $workspace->currency,
                ],
                'endpoints' => [
                    'ingest_server' => $ingest.'/v1/s',
                    'ingest_browser' => $ingest.'/v1/b',
                    'api' => rtrim((string) config('igr.urls.app'), '/').'/',
                ],
                // Versiones de la firma que acepta y usa el hub (api-connector.md §2.3): el plugin 0.1.4 firma en v2 desde ya.
                'signature' => SiteSignatures::advertised(),
            ];
        });
    }

    /** El sitio que se reconecta: el de esa dirección o el que la persona dijo que cambió de dirección. */
    private function existing(SiteConnectCode $code, StoreAddress $address, string $host): ?Site
    {
        $site = ConnectOptions::known($address);
        if ($site === null && $code->replaces_site_id !== null) {
            $site = Site::query()->find($code->replaces_site_id);
        }
        // Un código sin respuesta (de antes de la 0.84.0): el mismo dominio es la misma tienda, como siempre.
        if ($site === null && ! $code->new_site) {
            $site = Site::query()->where('host', $host)->orderByRaw('removed_at IS NULL DESC')->orderByDesc('connected_at')->first();
        }

        return $site === null ? null : Site::query()->lockForUpdate()->findOrFail($site->id);
    }

    /** Lo que había llegado desde esta dirección con las claves de otra: se aplica si es la misma tienda y se borra si no. */
    private function settleHeld(Site $site, StoreAddress $address, ?SiteAddress $moved): void
    {
        if ($moved !== null) {
            ReleaseHeldBatches::dispatch($site->workspace_id, $moved->id);

            return;
        }
        foreach (SiteAddress::query()->where('address_key', $address->key())->where('site_id', '<>', $site->id)->where('status', SiteAddress::PENDING)->get() as $row) {
            $row->forceFill(['status' => SiteAddress::COPY, 'lost_events' => $row->lost_events + $row->held_events, 'held_events' => 0, 'held_bytes' => 0, 'decided_at' => now()])->save();
            DiscardHeldBatches::dispatch($row->workspace_id, $row->id);
        }
    }
}
