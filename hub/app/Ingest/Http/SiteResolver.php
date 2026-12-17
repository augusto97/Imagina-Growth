<?php

declare(strict_types=1);

namespace App\Ingest\Http;

use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\Cache;

/**
 * Busca el sitio de una petición de ingesta sin pasar por el scope de tenancy
 * (todavía no se sabe el espacio de trabajo). Dos consultas por clave primaria; una clave pública que no existe se
 * recuerda unos segundos (0.67.0, auditoría B19: un bot con claves inventadas no consulta la base en cada petición).
 */
final class SiteResolver
{
    /** @return array{0: Site, 1: int}|null sitio y ch_id de su espacio de trabajo */
    public function byPublicId(?string $publicId): ?array
    {
        $id = PrefixedId::decode(Site::ID_PREFIX, $publicId);

        return $id === null ? null : $this->withWorkspace(Site::withoutWorkspaceScope()->find($id));
    }

    /** @return array{0: Site, 1: int}|null */
    public function byPublicKey(?string $key): ?array
    {
        if ($key === null || ! preg_match('/^pk_[0-9a-z]{32}$/', $key)) {
            return null;
        }
        $miss = 'igr-pk-miss:'.substr(hash('sha256', $key), 0, 32);
        if (Cache::has($miss)) {
            return null;
        }
        $resolved = $this->withWorkspace(Site::withoutWorkspaceScope()->where('public_key', $key)->first());
        if ($resolved === null) {
            Cache::put($miss, true, max(1, (int) config('igr-public.unknown_key_cache_seconds', 30)));
        }

        return $resolved;
    }

    /** @return array{0: Site, 1: int}|null */
    private function withWorkspace(?Site $site): ?array
    {
        if ($site === null) {
            return null;
        }

        return [$site, (int) Workspace::query()->whereKey($site->workspace_id)->value('ch_id')];
    }
}
