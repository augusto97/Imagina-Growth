<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Import\Jobs\BringLeads;
use App\Domain\Services\Leads\Import\Jobs\ReviewImport;
use App\Domain\Services\Leads\Import\Jobs\UndoImport;
use App\Domain\Services\Leads\Models\LeadImport;

/**
 * Una importación a la que se le perdió el trabajo (0.92.0): el servidor se reinició y la cola ya no lo tiene, así que nadie la va a
 * terminar. Sin esto quedaría «Entrando» para siempre y no dejaría empezar otra (`LeadImport::BUSY`). Se suelta al mirarla o cuando otra
 * quiere empezar, y queda como si el trabajo hubiera avisado que falló: se sigue desde donde iba, se deshace o se intenta otra vez.
 */
final class Stalled
{
    /**
     * Minutos sin avanzar. Un trabajo que se corta vuelve solo a los 32 (`retry_after` de redis-long): antes no se toca. Uno que no ha
     * empezado puede estar esperando su turno detrás de otros largos.
     */
    private const PATIENCE = ['running' => 45, 'undoing' => 45, 'queued' => 180, 'reading' => 180, 'checking' => 180];

    public static function release(LeadImport $import): LeadImport
    {
        $minutes = self::PATIENCE[$import->status] ?? null;
        if ($minutes === null || $import->updated_at === null || $import->updated_at->gt(now()->subMinutes($minutes))) {
            return $import;
        }
        $job = match ($import->status) {
            'queued', 'running' => new BringLeads($import->workspace_id, $import->id),
            'undoing' => new UndoImport($import->workspace_id, $import->id),
            default => new ReviewImport($import->workspace_id, $import->id),
        };
        $job->failed();

        return $import->refresh();
    }
}
