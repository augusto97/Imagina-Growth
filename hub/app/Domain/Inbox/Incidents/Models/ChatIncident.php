<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un problema por el que escriben varias personas (0.93.0, docs/diseno/reglas-y-ritmo.md §4, `ReviewIncidents`). Sin mensajes ni datos de nadie:
 * qué chats fueron está en `chat_incident_chats`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $name el que le puso la IA, para seguir la frase «N personas escriben porque…»
 * @property list<string> $words
 * @property list<string> $labels
 * @property bool $failing algo no funciona, no llega o salió mal; si no, muchos preguntan lo mismo
 * @property int $people personas distintas desde que empezó
 * @property float $usual
 * @property int $threshold
 * @property int $round cuántas veces ha subido
 * @property Carbon $started_at el primer mensaje
 * @property Carbon $last_at
 * @property Carbon|null $ended_at
 * @property list<string>|null $known_by
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 */
class ChatIncident extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'inc';

    protected $table = 'chat_incidents';

    protected $fillable = ['workspace_id', 'name', 'words', 'labels', 'failing', 'people', 'usual', 'threshold', 'round', 'started_at', 'last_at', 'ended_at', 'known_by'];

    protected function casts(): array
    {
        return ['words' => 'array', 'labels' => 'array', 'failing' => 'boolean', 'people' => 'integer', 'usual' => 'float', 'threshold' => 'integer', 'round' => 'integer', 'known_by' => 'array',
            'started_at' => 'datetime', 'last_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    /** @param  Builder<self>  $query */
    public function scopeEndedSince(Builder $query, CarbonInterface $since): void
    {
        $query->where('ended_at', '>=', $since);
    }

    /** De qué se trata, en pocas palabras: «el cupón NAVIDAD no funciona» o, sin nombre, «cupón, navidad». */
    public function name(): string
    {
        return $this->name ?? implode(', ', $this->labels);
    }

    /** «12 personas escriben porque el cupón NAVIDAD no funciona». */
    public function title(): string
    {
        return $this->name !== null
            ? trans_choice('{1} Una persona escribe porque :name|[2,*] :count personas escriben porque :name', $this->people, ['name' => $this->name])
            : trans_choice('{1} Una persona escribe por esto: :name|[2,*] :count personas escriben por lo mismo: :name', $this->people, ['name' => $this->name()]);
    }

    public function knows(string $userId): bool
    {
        return in_array($userId, $this->known_by ?? [], true);
    }
}
