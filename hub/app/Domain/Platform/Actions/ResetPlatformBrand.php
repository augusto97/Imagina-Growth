<?php

declare(strict_types=1);

namespace App\Domain\Platform\Actions;

use App\Domain\Platform\Branding\BrandAssets;
use App\Domain\Platform\Branding\PlatformBrand;
use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * «Volver a lo de fábrica»: nombre, imágenes y estilos de Imagina Growth. Borra los archivos subidos.
 */
final class ResetPlatformBrand
{
    public function __construct(private readonly PlatformBrandStore $store, private readonly RecordAuditLog $audit) {}

    public function handle(?string $userId): PlatformBrand
    {
        $brand = $this->store->reset();
        BrandAssets::prune($brand);
        $this->audit->handle('platform.branding_updated', null, ['changed' => ['reset']], null, null, $userId);

        return $brand;
    }
}
