<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $filename
 * @property string|null $path
 * @property array<string, string> $mapping columna → campo; en `history`, por dónde va (`after`, el último contacto) mientras corre
 * @property string $kind csv o history (consentimiento declarado del historial del plugin)
 * @property string|null $site_id
 * @property array{channels: list<string>, source: string, date: string, legal_basis?: string}|null $consent
 * @property string $status
 * @property array<string, int>|null $totals
 * @property int $cursor última línea del archivo que ya se procesó
 * @property list<array{row: int, message: string, kind?: string}>|null $errors las primeras filas con problemas (`kind`: rejected, incomplete o stopped)
 * @property int $issue_parts partes del archivo de filas para corregir (`ImportIssues`)
 * @property CarbonInterface|null $finished_at
 */
class ContactImport extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'imp';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['mapping' => 'array', 'consent' => 'array', 'totals' => 'array', 'errors' => 'array', 'cursor' => 'integer', 'issue_parts' => 'integer', 'finished_at' => 'datetime'];
    }
}
