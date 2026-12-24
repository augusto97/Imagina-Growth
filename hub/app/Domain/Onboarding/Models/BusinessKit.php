<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un oficio aplicado en un negocio (0.89.0, docs/diseno/se-mantiene-solo.md §5.3). `created` dice qué creó cada parte y con
 * qué huella (`Kits\KitLedger` la lee y la escribe); `answers`, cifrado, los datos que la persona escribió (`values`) y lo
 * que había antes de cada cambio de la ficha y del tono (`before`), para poder deshacerlo.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $kit
 * @property string|null $country
 * @property list<array<string, mixed>> $created
 * @property array{values?: array<string, string>, before?: array<string, mixed>}|null $answers
 * @property string|null $applied_by
 * @property CarbonInterface|null $applied_at
 * @property string|null $undone_by
 * @property CarbonInterface|null $undone_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class BusinessKit extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'bkt';

    /** Días para deshacerlo, desde la última vez que se aplicó. */
    public const UNDO_DAYS = 7;

    protected $fillable = ['workspace_id', 'kit', 'country', 'created', 'answers', 'applied_by', 'applied_at', 'undone_by', 'undone_at'];

    protected $attributes = ['created' => '[]'];

    protected $hidden = ['answers'];

    protected function casts(): array
    {
        return ['created' => 'array', 'answers' => 'encrypted:array', 'applied_at' => 'datetime', 'undone_at' => 'datetime'];
    }

    /** La vigente de ese oficio (sin deshacer), o null. */
    public static function current(string $kit): ?self
    {
        return static::query()->where('kit', $kit)->whereNull('undone_at')->orderByDesc('applied_at')->orderByDesc('id')->first();
    }

    /** La última que sigue aplicada, del oficio que sea. */
    public static function lastApplied(): ?self
    {
        return static::query()->whereNull('undone_at')->orderByDesc('applied_at')->orderByDesc('id')->first();
    }

    /** @return array<string, string> los datos que escribió la persona (clave del oficio → texto) */
    public function values(): array
    {
        return array_map(strval(...), (array) ($this->answers['values'] ?? []));
    }

    /** @return array<string, mixed> lo que había antes de cada cambio (por clave de la entrada) */
    public function before(): array
    {
        return (array) ($this->answers['before'] ?? []);
    }

    public function undoUntil(): ?CarbonInterface
    {
        return $this->undone_at === null ? $this->applied_at?->copy()->addDays(self::UNDO_DAYS) : null;
    }

    public function canUndo(): bool
    {
        return $this->undoUntil()?->isFuture() ?? false;
    }
}
