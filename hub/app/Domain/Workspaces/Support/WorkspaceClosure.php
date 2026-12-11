<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * «Cerrar este negocio» (0.34.0, revisión de módulos A14, modulos.md M01): **la** regla de un espacio de trabajo
 * cerrado y de sus plazos (cumplimiento.md §10: «exportación disponible 30 días y borrado completo a los 60»).
 *
 * - `isClosed()`: `status = closed`.
 * - `exportUntil()`: hasta cuándo el dueño lo ve, descarga sus datos y lo puede volver a abrir (`EXPORT_DAYS`).
 * - `purgeAt()`: cuándo `igr:workspaces:purge-closed` lo borra todo (`PURGE_DAYS`, guardado en `workspaces.purge_at`).
 * - `allows()`: lo único que responde la API de un negocio cerrado (`ALLOWED`), y solo al dueño dentro del plazo
 *   (`ResolveWorkspace`): verlo, volver a abrirlo y las descargas.
 */
final class WorkspaceClosure
{
    public const STATUS = 'closed';

    public const EXPORT_DAYS = 30;

    public const PURGE_DAYS = 60;

    /** Método y ruta (después de `api/w/{workspace}/`) que siguen sirviendo con el negocio cerrado. */
    public const ALLOWED = [
        ['GET', ''],
        ['POST', 'reopen'],
        ['GET', 'contacts/export'],
        ['GET', 'audit-logs/export'],
    ];

    public static function isClosed(Workspace $workspace): bool
    {
        return $workspace->status === self::STATUS;
    }

    public static function exportUntil(Workspace $workspace): ?CarbonImmutable
    {
        $closed = self::closedAt($workspace);

        return $closed?->addDays(self::EXPORT_DAYS);
    }

    public static function purgeAt(CarbonImmutable $closedAt): CarbonImmutable
    {
        return $closedAt->addDays(self::PURGE_DAYS);
    }

    /** ¿Sigue dentro del plazo para descargar y volver a abrirlo? */
    public static function withinExport(Workspace $workspace): bool
    {
        $until = self::exportUntil($workspace);

        return $until !== null && now()->lt($until);
    }

    /** ¿Esta petición es de las que sirven con el negocio cerrado? */
    public static function allows(Request $request): bool
    {
        $uri = (string) $request->route()?->uri();
        $path = trim((string) preg_replace('#^api/w/\{workspace\}/?#', '', $uri), '/');
        foreach (self::ALLOWED as [$method, $allowed]) {
            if ($request->isMethod($method) && $path === $allowed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lo que ve el panel de un negocio cerrado (null si está abierto).
     *
     * @return array{closed_at: string, export_until: string, purge_at: string|null, can_reopen: bool}|null
     */
    public static function present(Workspace $workspace): ?array
    {
        $closed = self::closedAt($workspace);
        if (! self::isClosed($workspace) || $closed === null) {
            return null;
        }
        $purge = $workspace->getAttribute('purge_at');

        return [
            'closed_at' => $closed->toIso8601String(),
            'export_until' => $closed->addDays(self::EXPORT_DAYS)->toIso8601String(),
            'purge_at' => $purge !== null ? CarbonImmutable::parse($purge)->toIso8601String() : null,
            'can_reopen' => self::withinExport($workspace),
        ];
    }

    private static function closedAt(Workspace $workspace): ?CarbonImmutable
    {
        $value = $workspace->getAttribute('closed_at');

        return $value !== null ? CarbonImmutable::parse($value) : null;
    }
}
