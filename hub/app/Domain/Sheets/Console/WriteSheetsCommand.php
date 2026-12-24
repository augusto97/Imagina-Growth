<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Console;

use App\Domain\Sheets\Exports\Jobs\WriteSheet;
use App\Support\Console\KeepGoing;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * `igr:sheets:write` (0.90.0): cada minuto pone en marcha una vuelta por cada hoja que tiene algo pendiente, por turnos: la primera de cada
 * negocio, después la segunda de cada uno. Así uno con miles de filas por escribir no deja sin cupo de Google a los demás. Empieza por la que
 * hace más que no se escribe.
 *
 * `--sweep` (cada noche) repasa todas las hojas prendidas: `ExportSweep`.
 */
final class WriteSheetsCommand extends Command
{
    /** Hojas por minuto: cada una son dos o tres lecturas, y Google deja 300 por minuto en toda la plataforma. */
    public const PER_MINUTE = 90;

    protected $signature = 'igr:sheets:write {--sweep : Compara cada hoja con lo que dice hoy la app}';

    protected $description = 'Escribe en Google Sheets lo que cambió en lo que cada negocio guarda en sus hojas.';

    public function handle(): int
    {
        $sweep = (bool) $this->option('sweep');
        $links = $sweep ? $this->links()->where('l.status', 'on')->orderBy('l.id')->get()->all() : $this->turns($this->due());
        KeepGoing::each('sheets.write', $links, fn (stdClass $l) => WriteSheet::dispatch($l->id, $l->workspace_id, $sweep), fn (stdClass $l): array => ['workspace' => $l->workspace_id, 'link' => $l->id]);
        $this->info(trans_choice('{0} Nada por escribir.|{1} Una hoja en marcha.|[2,*] :count hojas en marcha.', count($links), ['count' => count($links)]));

        return self::SUCCESS;
    }

    /** @return list<stdClass> */
    private function due(): array
    {
        $pending = fn (Builder $q, bool $erase = false): Builder => $q->from('sheet_rows as r')->whereColumn('r.link_id', 'l.id')->where('r.pending', true)->when($erase, fn (Builder $w) => $w->whereNotNull('r.erase'))->select('r.id');

        return array_values($this->links()->where(fn (Builder $q) => $q->whereNull('l.next_at')->orWhere('l.next_at', '<=', now()))
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $on) => $on->where('l.status', 'on')->where(fn (Builder $w) => $w->whereNull('l.filled_at')->orWhereNotNull('l.problem')->orWhereExists(fn (Builder $e) => $pending($e))))
                // Una rota se vuelve a mirar cada tanto por si la arreglaron en la propia hoja. Sin permiso, solo al reconectar.
                ->orWhere(fn (Builder $broken) => $broken->where('l.status', 'broken')->where('l.problem', '<>', 'auth'))
                ->orWhere(fn (Builder $off) => $off->where('l.status', 'off')->whereExists(fn (Builder $e) => $pending($e, true))))
            ->orderBy('l.used_at')->limit(5000)->get()->all());
    }

    private function links(): Builder
    {
        return DB::table('sheet_links as l')->join('workspaces as w', 'w.id', '=', 'l.workspace_id')->where('l.use', 'export')->where('w.status', '<>', 'closed')->select(['l.id', 'l.workspace_id']);
    }

    /**
     * @param  list<stdClass>  $links
     * @return list<stdClass>
     */
    private function turns(array $links): array
    {
        [$turns, $seen] = [[], []];
        foreach ($links as $link) {
            $turns[$seen[$link->workspace_id] = ($seen[$link->workspace_id] ?? -1) + 1][] = $link;
        }

        return array_slice(array_merge(...$turns), 0, self::PER_MINUTE);
    }
}
