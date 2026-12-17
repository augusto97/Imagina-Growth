<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Jobs;

use App\Domain\Commerce\Models\Product;
use App\Domain\Reviews\Support\ProductQa;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Lleva a la ficha la lista publicada de preguntas de un producto con `product.qa.set` (0.56.0, api-connector.md §6):
 * la lista completa, así que mandarla dos veces no cambia nada y una vacía borra lo que había.
 *
 * - Uno por producto (`ShouldBeUniqueUntilProcessing`): varios cambios seguidos se juntan y la lista se lee al correr.
 * - Solo a un sitio activo de WooCommerce con el plugin 0.1.19 o más nuevo (`PluginRelease::PRODUCT_QA`); a uno anterior
 *   no se le manda (la pantalla pide actualizarlo) y al actualizar se le manda todo (`ProductQa::pluginUpdated`).
 * - Reintenta 5 veces (1, 5, 15, 60 y 180 minutos). Un rechazo del sitio que no se arregla reintentando (producto que no
 *   existe, sin WooCommerce, argumentos inválidos) no se reintenta.
 */
final class SyncProductQaToSite implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 6;

    public function __construct(public string $workspaceIdValue, public string $productId) {}

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->productId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800];
    }

    public function handle(SendSiteCommand $command): void
    {
        $product = Product::query()->whereNull('deleted_at')->find($this->productId);
        if ($product === null) {
            return;
        }
        $site = Site::query()->find($product->site_id);
        if ($site === null || ! $site->isActive() || $site->platform !== 'woocommerce') {
            return;
        }
        $version = $site->getAttribute('plugin_version');
        if (PluginRelease::older(is_string($version) ? $version : null, PluginRelease::PRODUCT_QA)) {
            return;
        }

        try {
            $command->handle($site, 'product.qa.set', [
                'product_id' => (string) $product->external_id,
                'items' => ProductQa::published($product->id),
            ], timeout: 15);
        } catch (SiteCommandRejected $e) {
            // `command_disabled` (403): el dueño apagó el comando en su plugin (0.67.0, G5); reintentar no sirve.
            if (in_array($e->httpStatus, [404, 409, 422], true) || $e->errorCode === 'command_disabled') {
                Log::warning('product.qa.set rechazado por el sitio', ['site_id' => $site->id, 'product_id' => $product->id, 'code' => $e->errorCode, 'status' => $e->httpStatus]);

                return;
            }

            throw $e;
        }
    }
}
