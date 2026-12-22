<?php

declare(strict_types=1);

namespace App\Domain\Sites\Actions;

use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * Elimina un sitio de las listas (0.79.0): lo desconecta si hace falta y deja de mostrarse. Sus clientes, pedidos y ventas
 * se conservan; si el mismo dominio se vuelve a conectar, regresa con su historial (`ExchangeConnectCode`).
 */
final class RemoveSite
{
    public function __construct(private DisconnectSite $disconnect, private RecordAuditLog $audit) {}

    public function handle(Site $site): Site
    {
        if ($site->status !== Site::STATUS_DISCONNECTED) {
            $this->disconnect->handle($site);
        }
        $site->forceFill(['removed_at' => now()])->save();
        $this->audit->handle('site.removed', $site, ['host' => $site->host], $site->workspace_id);

        return $site;
    }
}
