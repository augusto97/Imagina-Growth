<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Assets\MetaAssets;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;

/**
 * **El** espacio de trabajo de un aviso `leadgen` de Meta a partir de su página (0.69.4). Antes solo contaba la página
 * conectada en Leads de anuncios; un negocio que conectó su página en Messenger o Instagram, o que solo conectó Meta en
 * Conexiones, perdía sus leads en silencio. En orden:
 *
 * 1. La página conectada en Leads de anuncios (`lead_ad_sources`, activa o con error).
 * 2. La página conectada como canal de Messenger (`external_id`) o de Instagram (`config.page_id`), con su token.
 * 3. La conexión de Meta de un solo espacio de trabajo que autorizó esa página (`granular_scopes`), con el token de la
 *    página que da la conexión.
 *
 * En 2 y 3 se crea la fuente de Leads de anuncios en ese espacio de trabajo (`settings.auto.via`) y queda en el
 * registro de actividad. Un espacio de trabajo que apagó esa página en Leads de anuncios no recibe sus leads. Sin
 * espacio de trabajo devuelve el motivo para el log: `disabled` o `unknown_page`.
 */
final class ResolveMetaLeadSource
{
    /** Cuántas cuentas de Instagram se revisan como mucho (la página va cifrada en `config`). */
    private const MAX_INSTAGRAM = 2000;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly RecordAuditLog $audit,
        private readonly MetaAssets $assets,
    ) {}

    /**
     * La fuente de la página y de dónde salió: `via` es `source`, `messenger`, `instagram` o `connection` con fuente, y
     * `disabled` o `unknown_page` sin ella. `$workspaceId` busca solo en ese espacio de trabajo (el comando para
     * reprocesar).
     *
     * @return array{source: LeadAdSource|null, via: string}
     */
    public function handle(string $pageId, ?string $workspaceId = null): array
    {
        $existing = LeadAdSource::withoutWorkspaceScope()->where('platform', LeadAdSource::META)->where('external_id', $pageId)
            ->when($workspaceId !== null, fn ($q) => $q->where('workspace_id', $workspaceId))->orderBy('created_at')->get();
        $live = $existing->first(fn (LeadAdSource $s) => in_array($s->status, ['active', 'error'], true));
        if ($live !== null) {
            return ['source' => $live, 'via' => 'source'];
        }
        $off = array_values($existing->pluck('workspace_id')->map(fn ($id) => (string) $id)->all()); // la apagaron ahí: se respeta

        $found = $this->fromChannels($pageId, $workspaceId, $off) ?? $this->fromConnections($pageId, $workspaceId, $off);
        if ($found === null) {
            return ['source' => null, 'via' => $off !== [] ? 'disabled' : 'unknown_page'];
        }

        return $this->create($pageId, ...$found);
    }

    /**
     * La página como canal de Messenger o Instagram (no desconectado) con su token.
     *
     * @param  list<string>  $off
     * @return array{0: string, 1: string, 2: string, 3: string|null, 4: string|null}|null espacio de trabajo, vía, token, nombre y conexión
     */
    private function fromChannels(string $pageId, ?string $workspaceId, array $off): ?array
    {
        $base = fn () => ChannelAccount::withoutWorkspaceScope()->where('status', '!=', 'disconnected')
            ->when($workspaceId !== null, fn ($q) => $q->where('workspace_id', $workspaceId))
            ->when($off !== [], fn ($q) => $q->whereNotIn('workspace_id', $off))->orderBy('created_at');
        foreach ($base()->where('provider', 'meta_messenger')->where('external_id', $pageId)->get() as $account) {
            $token = $account->credential('page_access_token');
            if ($token !== null && $token !== '') {
                return [(string) $account->workspace_id, 'messenger', $token, $account->display_name, $account->oauth_connection_id];
            }
        }
        foreach ($base()->where('provider', 'meta_instagram')->limit(self::MAX_INSTAGRAM)->cursor() as $account) {
            $token = $account->credential('page_access_token');
            if ($account->credential('page_id') === $pageId && $token !== null && $token !== '') {
                return [(string) $account->workspace_id, 'instagram', $token, $account->display_name, $account->oauth_connection_id];
            }
        }

        return null;
    }

    /**
     * La conexión de Meta que autorizó la página, si es de un solo espacio de trabajo (si no, no se sabe de quién es).
     *
     * @param  list<string>  $off
     * @return array{0: string, 1: string, 2: string, 3: string|null, 4: string|null}|null
     */
    private function fromConnections(string $pageId, ?string $workspaceId, array $off): ?array
    {
        $connections = OAuthConnection::withoutWorkspaceScope()->where('provider', ConnectionProvider::Meta->value)->where('subject', '')
            ->where('status', 'active')
            ->when($workspaceId !== null, fn ($q) => $q->where('workspace_id', $workspaceId))
            ->when($off !== [], fn ($q) => $q->whereNotIn('workspace_id', $off))->orderBy('created_at')->get()
            ->filter(fn (OAuthConnection $c) => in_array($pageId, MetaAssets::grantedPageIds($c), true));
        if ($connections->pluck('workspace_id')->unique()->count() !== 1) {
            return null;
        }
        $connection = $connections->first();
        if ($connection === null) {
            return null;
        }
        try {
            $page = $this->assets->pageToken($connection, $pageId);
        } catch (ConnectionError) {
            return null;
        }

        return [(string) $connection->workspace_id, 'connection', $page['access_token'], $page['name'], $connection->id];
    }

    /** @return array{source: LeadAdSource|null, via: string} */
    private function create(string $pageId, string $workspaceId, string $via, string $token, ?string $name, ?string $connectionId): array
    {
        $workspace = Workspace::query()->find($workspaceId);
        if ($workspace === null) {
            return ['source' => null, 'via' => 'unknown_page'];
        }

        return Cache::lock('igr:leadgen-page:'.$workspaceId.':'.$pageId, 15)->block(10, fn () => $this->current->run($workspace,
            function () use ($pageId, $workspace, $via, $token, $name, $connectionId): array {
                // Otro aviso de la misma página pudo crearla mientras se esperaba el candado.
                $source = LeadAdSource::query()->where('platform', LeadAdSource::META)->where('external_id', $pageId)->first();
                if ($source !== null) {
                    return in_array($source->status, ['active', 'error'], true) ? ['source' => $source, 'via' => 'source'] : ['source' => null, 'via' => 'disabled'];
                }
                $source = LeadAdSource::query()->create([
                    'workspace_id' => $workspace->id, 'platform' => LeadAdSource::META, 'external_id' => $pageId,
                    'name' => $name !== null && $name !== '' ? mb_substr($name, 0, 160) : null, 'secret' => $token,
                    'oauth_connection_id' => $connectionId, 'status' => 'active',
                    'settings' => ['auto' => ['via' => $via, 'at' => now()->toIso8601String()]],
                ]);
                $this->audit->handle('lead_ads.meta_page_auto_connected', $source, ['page' => $pageId, 'via' => $via], $workspace->id);

                return ['source' => $source, 'via' => $via];
            }));
    }
}
