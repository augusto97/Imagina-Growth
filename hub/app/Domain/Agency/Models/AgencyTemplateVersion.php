<?php

declare(strict_types=1);

namespace App\Domain\Agency\Models;

use App\Domain\Agency\Rollout\PieceParts;
use App\Domain\Agency\Rollout\TemplateUnits;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Una versión de una plantilla de la agencia (0.94.0, docs/diseno/para-la-agencia.md §2): cada «Guardar esta mejora».
 *
 * @phpstan-import-type UnitRow from TemplateUnits
 *
 * @property string $id
 * @property string $template_id
 * @property string $account_id
 * @property int $number
 * @property array<string, mixed> $payload
 * @property array<string, array<string, string>> $parts pieza => parte => huella ({@see PieceParts})
 * @property string $hash
 * @property list<UnitRow>|null $changes lo que trajo, en palabras
 * @property string|null $source_workspace_id
 * @property string|null $created_by
 */
class AgencyTemplateVersion extends Model
{
    use HasUlids;

    protected $fillable = ['template_id', 'account_id', 'number', 'payload', 'parts', 'hash', 'changes', 'source_workspace_id', 'created_by'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'parts' => 'array', 'changes' => 'array', 'number' => 'integer'];
    }
}
