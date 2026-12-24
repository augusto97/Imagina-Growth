<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetProblem;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsError;

/**
 * Lo común de las acciones que usan una hoja del negocio (0.90.0): cuál es, qué se sabe de ella y qué revisar cuando falla.
 */
abstract class SheetRunner extends FieldsRunner
{
    /**
     * Revisa que la hoja siga sirviendo para esto, sin escribir nada: «Leer ahora» y volver a encender una que se había roto.
     *
     * @throws SheetProblem
     */
    abstract public function look(SheetLink $link): void;

    public function system(AgentAction $action): string
    {
        return 'Google Sheets';
    }

    public function check(AgentAction $action): string
    {
        return SheetProblem::check($action, self::link($action));
    }

    protected static function link(AgentAction $action): ?SheetLink
    {
        return $action->loadMissing('sheetLink')->sheetLink;
    }

    /** Deja anotado en la hoja lo que no se arregla solo. Una prueba no cambia lo que se sabe de ella. */
    protected static function failed(SheetLink $link, SheetProblem $problem, ActionCall $call): void
    {
        if ($link->exists && ! $call->isTest && $problem->sure()) {
            $link->broke($problem->reason, $problem->detail !== '' ? mb_substr($problem->detail, 0, 200) : null);
        }
    }

    /** Sirvió: si estaba rota, ya no. No se escribe en cada pregunta de cada chat. */
    protected static function worked(SheetLink $link, ActionCall $call): void
    {
        if ($link->exists && ! $call->isTest && ($link->status === 'broken' || $link->problem !== null || $link->used_at === null || $link->used_at->lessThan(now()->subMinutes(10)))) {
            $link->works();
        }
    }

    protected static function problem(SheetsError $error, SheetLink $link): SheetProblem
    {
        return new SheetProblem($error->reason, '', $link->file_name, $link->tab_name);
    }

    protected static function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
