<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports\Jobs;

use App\Domain\Sheets\Exports\ExportSweep;
use App\Domain\Sheets\Exports\SheetWriter;
use App\Domain\Sheets\Models\SheetLink;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Una vuelta de «Guardar en una hoja» (0.90.0, cola `default`): hasta 500 filas. Lo que quede sigue en la vuelta de `igr:sheets:write` del
 * minuto siguiente; si Google pidió esperar, cuando pase ese tiempo (`sheet_links.next_at`). Una por hoja a la vez. Con `$sweep`, antes hace
 * el repaso de la noche.
 */
final class WriteSheet implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    /** Respaldo del candado si el proceso muere sin soltarlo. */
    public int $uniqueFor = 180;

    public function __construct(public string $linkId, public string $workspaceIdValue, public bool $sweep = false)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->linkId.($this->sweep ? ':repaso' : '');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(SheetWriter $writer, ExportSweep $sweep): void
    {
        $link = SheetLink::query()->where('use', 'export')->find($this->linkId);
        if ($link === null) {
            return;
        }
        if ($this->sweep) {
            $sweep->handle($link);
        }
        $writer->handle($link, check: $this->sweep);
    }
}
