<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes;

use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * Quien deja listo el arreglo de un tipo de punto (`BriefPoint::$fix['kind']`; 0.89.0, docs/diseno/se-mantiene-solo.md §2.4). Cada módulo
 * registra el suyo con la etiqueta `TAG` en su proveedor: `$this->app->tag([MiArreglo::class], FixHandler::TAG)`. `Fixes` pone lo común: el
 * candado, que no se haga dos veces, avisar si las cifras cambiaron, dejárselo a quien administra y deshacer. Corre con el espacio de trabajo activo.
 */
interface FixHandler
{
    public const TAG = 'igr.brief.fix';

    /** ¿Sabe arreglar este punto? Sin consultas: el Inicio lo pregunta por cada uno. Si nadie sabe, el botón lleva a `fix.to`. */
    public function handles(BriefPoint $point): bool;

    /** La hoja del arreglo, lista para aprobar. No cambia nada ni le escribe a nadie. */
    public function sheet(Workspace $workspace, BriefPoint $point, FixRequest $request): FixSheet;

    /**
     * Lo que la persona tocó: `approve`, `edit` («Cambiar», deja el borrador y abre el editor), `decline` («No, gracias») o la acción propia
     * de lo que lo frena (`FixSheet::$blocked`). `Fixes` ya revisó que la hoja lo ofrece.
     *
     * @throws ValidationException con el motivo en palabras si no se pudo
     */
    public function act(string $mode, Workspace $workspace, BriefPoint $point, FixRequest $request, FixSheet $sheet): FixResult;

    /**
     * Deshace lo que quedó hecho (`FixResult::$refs`, en `HomeBriefFix::$result['refs']`) y dice cómo quedó.
     *
     * @throws ValidationException si ya no se puede, con el motivo
     */
    public function undo(Workspace $workspace, HomeBriefFix $done, FixRequest $request): string;
}
