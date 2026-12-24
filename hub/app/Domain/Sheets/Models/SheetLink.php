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
        'status', 'problem', 'problem_detail', 'problem_at', 'used_at', 'created_by'];

    protected $attributes = ['status' => 'on'];

    protected function casts(): array
    {
        return ['tab_id' => 'integer', 'columns' => 'array', 'options' => 'array', 'problem_at' => 'datetime', 'used_at' => 'datetime'];
    }

    public function isOn(): bool
    {
        return $this->status === 'on';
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
        $this->forceFill(['status' => $this->status === 'broken' ? 'on' : $this->status, 'problem' => null, 'problem_detail' => null, 'problem_at' => null, 'used_at' => now()])->save();
    }
}
