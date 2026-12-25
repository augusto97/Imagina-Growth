<?php

declare(strict_types=1);

namespace App\Domain\Sites\Actions;

use App\Domain\Commerce\Feed\Actions\RemoveProductFeed;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Sales\SiteSales;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * Elimina un sitio de las listas (0.79.0): lo desconecta si hace falta y deja de mostrarse. Sus clientes, pedidos y ventas
 * se conservan; si el mismo dominio se vuelve a conectar, regresa con su historial (`ExchangeConnectCode`). Quien la elimina
 * dice si sus ventas siguen contando (0.84.0, `SiteSales`); sin respuesta, siguen.
 */
final class RemoveSite
{
    public function __construct(private DisconnectSite $disconnect, private RecordAuditLog $audit, private SiteSales $sales) {}

    public function handle(Site $site, string $sales = SiteSales::KEEP): Site
    {
        if ($site->status !== Site::STATUS_DISCONNECTED) {
            $this->disconnect->handle($site);
        }
        $site->forceFill(['removed_at' => now()])->save();
        $this->audit->handle('site.removed', $site, ['host' => $site->host], $site->workspace_id);
        $this->sales->decide($site, $sales);
        app(RemoveProductFeed::class)->withSite($site); // los productos de su archivo (0.95.0)

        return $site;
    }
}
