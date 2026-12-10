<?php

declare(strict_types=1);

namespace App\Domain\Platform\Actions;

use App\Domain\Platform\Branding\PlatformBrand;
use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * Guarda el nombre y los estilos de la plataforma (Plataforma → Marca). Un nombre vacío o el color de fábrica dejan
 * ese valor de fábrica. Auditoría `platform.branding_updated` con las claves que cambiaron, nunca con los valores.
 */
final class SavePlatformBrand
{
    public const FIELDS = ['name', 'primary_color', 'accent_color', 'radius', 'default_theme'];

    public function __construct(private readonly PlatformBrandStore $store, private readonly RecordAuditLog $audit) {}

    /** @param array<string, mixed> $values ya validados (claves de FIELDS) */
    public function handle(array $values, ?string $userId): PlatformBrand
    {
        $before = $this->store->current()->toRow();
        $row = [];
        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $values)) {
                continue;
            }
            $value = $values[$field];
            $row[$field] = match ($field) {
                'name' => ($n = trim((string) $value)) === '' || $n === PlatformBrand::FACTORY_NAME ? null : mb_substr($n, 0, 60),
                'primary_color', 'accent_color' => is_string($value) && $value !== '' ? strtoupper($value) : null,
                default => (string) $value,
            };
        }
        $changed = array_keys(array_filter($row, fn ($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return $this->store->current();
        }
        $brand = $this->store->save($row, $userId);
        $this->audit->handle('platform.branding_updated', null, ['changed' => $changed], null, null, $userId);

        return $brand;
    }
}
