<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * «Traer mi embudo» (0.92.0, docs/diseno/venta-en-el-chat.md §8): una importación del embudo de otro programa.
 *
 * - `reading` → `draft`: se subió el archivo, se leyó y se están confirmando las columnas, las etapas, los responsables y los motivos.
 * - `checking` → `ready`: se revisó fila por fila sin guardar nada; `preview` dice cómo queda.
 * - `queued` → `running` → `completed`: se está trayendo. Si se corta, sigue desde `cursor`; si falla, queda `failed` con el
 *   archivo guardado para poder seguir. Un archivo que no se pudo leer también queda `failed`, sin `started_at`.
 * - `undoing` → `undone`: se está deshaciendo.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $user_id
 * @property string $source uno de `SOURCES`
 * @property string $filename
 * @property string|null $people_filename
 * @property string $file_hash
 * @property string|null $path la carpeta con sus filas
 * @property string $status
 * @property array<string, mixed>|null $facts
 * @property array<string, mixed>|null $choices
 * @property array<string, mixed>|null $preview
 * @property array<string, int>|null $totals
 * @property list<array{row: string, message: string, kind: string}>|null $errors
 * @property array{stages?: list<array{pipeline: string, key: string, label: string}>, pipelines?: list<string>}|null $created_stages
 * @property array<string, mixed>|null $undo
 * @property int $cursor
 * @property int $issue_parts
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $settled_at
 * @property Carbon|null $undone_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class LeadImport extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'lim';

    /** De dónde viene el embudo. */
    public const SOURCES = ['kommo', 'hubspot', 'pipedrive', 'zoho', 'bitrix24', 'clientify', 'sheet', 'other'];

    /** Mientras una de estas corre, no empieza otra en el mismo negocio. */
    public const BUSY = ['queued', 'running', 'undoing'];

    /** Todavía no trae nada: se puede cambiar lo que se decidió o descartarla. */
    public const OPEN = ['draft', 'ready'];

    /** Lo que se puede deshacer, el archivo y las filas para corregir se guardan estos días. */
    public const DAYS = 7;

    protected $guarded = [];

    protected $hidden = ['facts', 'choices', 'preview', 'errors'];

    protected function casts(): array
    {
        return [
            'facts' => 'encrypted:array', 'choices' => 'encrypted:array', 'preview' => 'encrypted:array', 'errors' => 'encrypted:array',
            'totals' => 'array', 'created_stages' => 'array', 'undo' => 'array', 'cursor' => 'integer', 'issue_parts' => 'integer',
            'started_at' => 'datetime', 'finished_at' => 'datetime', 'settled_at' => 'datetime', 'undone_at' => 'datetime',
        ];
    }

    /** La carpeta donde quedan sus filas y las que hay que corregir. */
    public function folder(): string
    {
        return "imports/{$this->workspace_id}/embudo-{$this->id}";
    }

    /** ¿Todavía se puede deshacer? */
    public function undoable(): bool
    {
        return in_array($this->status, ['completed', 'failed'], true) && $this->started_at !== null && $this->finished_at !== null && $this->finished_at->gt(now()->subDays(self::DAYS));
    }

    public function undoUntil(): ?Carbon
    {
        return $this->undoable() ? $this->finished_at?->copy()->addDays(self::DAYS) : null;
    }
}
