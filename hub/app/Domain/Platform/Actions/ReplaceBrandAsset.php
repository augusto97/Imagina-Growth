<?php

declare(strict_types=1);

namespace App\Domain\Platform\Actions;

use App\Domain\Platform\Branding\BrandAssets;
use App\Domain\Platform\Branding\PlatformBrand;
use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Cambia o quita una imagen de la marca (logo claro, logo oscuro, ícono o favicon). El archivo se revisa por su
 * contenido (`BrandAssets::inspect`); el de antes se borra una vez guardado el nuevo. Auditoría
 * `platform.branding_updated` con la imagen que cambió.
 */
final class ReplaceBrandAsset
{
    public function __construct(private readonly PlatformBrandStore $store, private readonly RecordAuditLog $audit) {}

    /**
     * @return array{brand: PlatformBrand, warnings: list<string>}
     *
     * @throws InvalidArgumentException con el motivo para la persona si el archivo no sirve
     */
    public function handle(string $kind, ?UploadedFile $file, ?string $userId): array
    {
        if (! in_array($kind, PlatformBrand::ASSETS, true)) {
            throw new InvalidArgumentException(__('Esa imagen no existe.'));
        }
        $warnings = [];
        if ($file === null) {
            $row = [$kind => null];
            if ($kind === 'icon') {
                $row += ['icon_192' => null, 'icon_512' => null];
            }
        } else {
            $bytes = (string) file_get_contents($file->getRealPath() ?: '');
            $check = BrandAssets::inspect($kind, $bytes);
            if (! $check['ok']) {
                throw new InvalidArgumentException($check['error']);
            }
            $warnings = $check['warnings'];
            $row = BrandAssets::store($kind, $bytes, $check['ext']);
        }

        $brand = $this->store->save($row, $userId);
        BrandAssets::prune($brand);
        $this->audit->handle('platform.branding_updated', null, ['changed' => [$kind], 'removed' => $file === null], null, null, $userId);

        return ['brand' => $brand, 'warnings' => $warnings];
    }
}
