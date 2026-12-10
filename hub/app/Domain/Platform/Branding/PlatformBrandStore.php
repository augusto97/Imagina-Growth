<?php

declare(strict_types=1);

namespace App\Domain\Platform\Branding;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Dónde vive la marca de la plataforma: la fila 1 de `platform_branding` con una copia en la caché (para siempre; se
 * olvida al guardar). El servicio vive lo que dura la petición o el trabajo (`scoped`). Sin tabla (instalación,
 * migraciones) o sin base, la marca es la de fábrica: el panel nunca deja de cargar por esto.
 */
final class PlatformBrandStore
{
    public const CACHE_KEY = 'igr:platform-brand:v1';

    private ?PlatformBrand $memo = null;

    public function current(): PlatformBrand
    {
        return $this->memo ??= $this->load();
    }

    /** El nombre de la plataforma desde cualquier lado (vistas, correos), sin inyectar el servicio. */
    public static function name(): string
    {
        return app(self::class)->current()->name();
    }

    /** @param array<string, mixed> $values columnas de `platform_branding` a cambiar */
    public function save(array $values, ?string $userId): PlatformBrand
    {
        $now = now();
        $exists = DB::table('platform_branding')->where('id', 1)->exists();
        $row = [...$values, 'updated_by' => $userId, 'updated_at' => $now];
        if ($exists) {
            DB::table('platform_branding')->where('id', 1)->update($row);
        } else {
            DB::table('platform_branding')->insert([...$row, 'id' => 1, 'created_at' => $now]);
        }
        $this->forget();

        return $this->current();
    }

    /** Vuelve todo a fábrica (los archivos los borra quien llama). */
    public function reset(): PlatformBrand
    {
        DB::table('platform_branding')->where('id', 1)->delete();
        $this->forget();

        return $this->current();
    }

    public function forget(): void
    {
        $this->memo = null;
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // Sin caché no hay copia que olvidar.
        }
    }

    private function load(): PlatformBrand
    {
        try {
            /** @var array<string, mixed> $row */
            $row = Cache::rememberForever(self::CACHE_KEY, function (): array {
                $found = DB::table('platform_branding')->where('id', 1)->first();

                return $found !== null ? (array) $found : [];
            });

            return PlatformBrand::fromRow($row);
        } catch (Throwable) {
            return new PlatformBrand;
        }
    }
}
