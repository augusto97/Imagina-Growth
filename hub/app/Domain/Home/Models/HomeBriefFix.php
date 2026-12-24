<?php

declare(strict_types=1);

namespace App\Domain\Home\Models;

use App\Domain\Home\Brief\BriefPoint;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * El arreglo de un punto de «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2.4), uno por negocio y punto: el texto que se escribió al
 * abrirlo (una sola vez, el mismo para todo el equipo), si alguien se lo dejó a quien administra y qué quedó hecho.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $point_key
 * @property string $kind campaign | answer | flow | flow_change
 * @property string $status draft | done | requested | undone
 * @property array<string, mixed>|null $content lo preparado: el texto del correo y quién se lo dejó a quien administra
 * @property array<string, mixed>|null $result qué quedó hecho y lo que hace falta para deshacerlo
 * @property string|null $prepared_by
 * @property string|null $applied_by
 * @property CarbonInterface|null $applied_at
 */
class HomeBriefFix extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'hbf';

    public const DRAFT = 'draft';

    public const DONE = 'done';

    public const REQUESTED = 'requested';

    public const UNDONE = 'undone';

    protected $fillable = ['workspace_id', 'point_key', 'kind', 'status', 'content', 'result', 'prepared_by', 'applied_by', 'applied_at'];

    protected function casts(): array
    {
        return ['content' => 'array', 'result' => 'array', 'applied_at' => 'datetime'];
    }

    /** Lo preparado bajo ese nombre, o null. */
    public function kept(string $name): mixed
    {
        return ($this->content ?? [])[$name] ?? null;
    }

    /** Guarda algo de lo preparado: el arreglo se vuelve a abrir igual, también para otra persona del equipo. */
    public function keep(string $name, mixed $value): void
    {
        $this->content = array_filter([...($this->content ?? []), $name => $value], fn (mixed $v) => $v !== null);
        $this->save();
    }

    /** De qué habla el punto ahora: la misma clave puede pasar a otra cosa (la siguiente pregunta del agente). */
    public static function subjectOf(BriefPoint $point): string
    {
        return substr(sha1((string) json_encode([$point->fix['kind'], $point->fix['payload'] ?? []])), 0, 16);
    }

    /** ¿Ya quedó hecho y su fuente todavía no se entera? Entonces no sale en la lista (`FixResult::$hideDays`). */
    public function hides(BriefPoint $point): bool
    {
        $until = $this->result['hidden_until'] ?? null;

        return $this->status === self::DONE && is_string($until) && CarbonImmutable::parse($until)->isFuture() && $this->kept('subject') === self::subjectOf($point);
    }
}
