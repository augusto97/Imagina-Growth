<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Sheets\Support\SheetsError;

/**
 * Una hoja dejó de guardarse y hace falta que alguien haga algo (0.90.0): se avisa una vez, a quien lo puede arreglar.
 *
 * - Lo de la hoja (la borraron, falta una columna, se llenó), a quien administra el negocio.
 * - Sin permiso de Google, el aviso es el de la conexión, uno solo aunque sean cinco hojas.
 * - Lo que falta en el proyecto de Google de la plataforma lo sabe la plataforma (`SheetsSetup`), no el negocio.
 */
final class ExportAlerts
{
    public function __construct(private readonly ConnectionAlerts $alerts, private readonly ConnectionTokens $tokens) {}

    public function broke(SheetLink $link): void
    {
        if ($link->problem === 'auth') {
            // Google puede quitar el permiso de las hojas y seguir aceptando la cuenta: para la persona es lo mismo, hay que volver a conectar.
            $connection = SheetsConnection::of($link->workspace_id);
            if ($connection !== null && $connection->isActive()) {
                $this->tokens->markExpired($connection, SheetsError::text('auth'));
            }

            return;
        }
        if ($link->problem === 'setup' || $this->told($link)) {
            return;
        }
        $this->alerts->sheet($link);
    }

    /** Borraron un archivo con cuatro pestañas nuestras: es un solo problema. */
    private function told(SheetLink $link): bool
    {
        return in_array($link->problem, ['gone', 'forbidden'], true) && SheetLink::query()->where('use', 'export')->where('file_id', $link->file_id)->whereKeyNot($link->id)
            ->where('status', 'broken')->where('problem', $link->problem)->exists();
    }
}
