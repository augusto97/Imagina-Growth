<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Models;

use App\Domain\Sheets\Support\SheetsError;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una hoja en uso (0.90.0, docs/diseno/conexiones-abiertas.md §9): qué archivo, qué pestaña (por su número) y para qué.
 *
 * `status`: `on` la usa, `off` la apagó una persona, `broken` dejó de servir y espera a que alguien la arregle (`problem`). Un límite
 * de Google o una caída no la rompen: solo lo que no se arregla solo (`SheetsError::NEEDS_SOMEONE`).
 *
 * En `export`, `layout`, `next_at`, `tries`, `swept_at` y `filled_at` son del proceso que guarda (`Exports\SheetWriter`) y `columns` y
 * `options`, de la persona, más unas marcas: `account` (con qué cuenta de Google se hizo), `paused_by` (la detuvo desconectarla), `dropped` (las
 * columnas que se quitaron), `asked` (las preguntas del formulario que ya se conocían), `restyle` (cambió la moneda), `closed` (se llenó) y
 * `after` (las llenas a las que sigue).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $use
 * @property string|null $subject
 * @property string|null $subject_id
 * @property string $file_id
 * @property string $file_name
 * @property int $tab_id
 * @property string $tab_name
 * @property array<array-key, mixed> $columns
 * @property array<string, mixed>|null $options
 * @property array{row?: int, at?: array<string, int>, renamed?: array<string, string>, marks?: array<string, array<string, string>>}|null $layout la fila de los títulos, en qué columna estaba cada cosa, cómo le puso la persona y la huella de unas filas
 * @property Carbon|null $since desde qué fecha entra un registro
 * @property Carbon|null $filled_at null: falta poner en la cola lo que ya existía
 * @property Carbon|null $next_at no intentar antes
 * @property int $tries
 * @property Carbon|null $swept_at
 * @property string $status
 * @property string|null $problem
 * @property string|null $problem_detail
 * @property Carbon|null $problem_at
 * @property Carbon|null $used_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class SheetLink extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'shl';

    public const USES = ['export', 'lookup', 'append'];

    protected $table = 'sheet_links';

    protected $fillable = ['workspace_id', 'use', 'subject', 'subject_id', 'file_id', 'file_name', 'tab_id', 'tab_name', 'columns', 'options',
        'status', 'problem', 'problem_detail', 'problem_at', 'used_at', 'created_by', 'since', 'filled_at', 'swept_at'];

    protected $attributes = ['status' => 'on', 'tries' => 0];

    protected function casts(): array
    {
        return ['tab_id' => 'integer', 'columns' => 'array', 'options' => 'array', 'layout' => 'array', 'problem_at' => 'datetime', 'used_at' => 'datetime',
            'since' => 'datetime', 'filled_at' => 'datetime', 'next_at' => 'datetime', 'tries' => 'integer', 'swept_at' => 'datetime'];
    }

    /** La pestaña acaba de nacer con estos títulos: dónde quedó cada uno. */
    public function startsWith(): void
    {
        $this->forceFill(['layout' => ['row' => 0, 'at' => array_flip(array_column((array) $this->columns, 'key'))]]);
    }

    public function isOn(): bool
    {
        return $this->status === 'on';
    }

    /** Llegó al tope de filas y lo nuevo va a otra hoja: esta solo corrige lo que ya tiene. */
    public function closed(): bool
    {
        return ($this->options['closed'] ?? false) === true;
    }

    /** La dirección que abre la pestaña. */
    public function url(): string
    {
        return 'https://docs.google.com/spreadsheets/d/'.$this->file_id.'/edit#gid='.$this->tab_id;
    }

    /** Otra vez en marcha, sin esperar. Si algo sigue mal, la próxima vuelta lo dice. */
    public function resume(): void
    {
        $this->forceFill(['status' => 'on', 'problem' => null, 'problem_detail' => null, 'problem_at' => null, 'next_at' => null, 'tries' => 0])->save();
    }

    /** Dejó de servir. Devuelve si es la primera vez: solo entonces se avisa. */
    public function broke(SheetsError|string $problem, ?string $detail = null): bool
    {
        $reason = $problem instanceof SheetsError ? $problem->reason : $problem;
        $first = $this->status !== 'broken' || $this->problem !== $reason;
        $this->forceFill(['status' => 'broken', 'problem' => $reason, 'problem_detail' => $detail, 'problem_at' => $first ? now() : $this->problem_at])->save();

        return $first;
    }

    /** Volvió a servir. Una que apagó la persona sigue apagada. */
    public function works(): void
    {
        $this->forceFill(['status' => $this->status === 'broken' ? 'on' : $this->status, 'problem' => null, 'problem_detail' => null, 'problem_at' => null, 'used_at' => now(),
            'next_at' => null, 'tries' => 0])->save();
    }

    /** Algo pasajero no dejó: se intenta otra vez a esa hora. Sigue prendida y nadie tiene que hacer nada. */
    public function waits(SheetsError $problem, int $seconds): void
    {
        $this->forceFill(['problem' => $problem->reason, 'problem_detail' => null, 'problem_at' => $this->problem === $problem->reason ? $this->problem_at : now(),
            'next_at' => now()->addSeconds($seconds), 'tries' => min(250, $this->tries + 1)])->save();
    }
}
