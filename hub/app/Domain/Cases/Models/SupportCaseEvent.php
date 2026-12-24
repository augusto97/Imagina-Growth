<?php

declare(strict_types=1);

namespace App\Domain\Cases\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Algo que pasó en un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.1). Solo se agregan, y solo las agrega `CaseDesk`. Lo único que se
 * completa después es por dónde salió lo que se le escribió al cliente (`sentVia`). El orden es el de `id`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $case_id
 * @property string $kind uno de KINDS
 * @property string $actor team | customer | agent | app
 * @property string|null $user_id
 * @property bool $visible el cliente lo ve en su página
 * @property string|null $body cifrado
 * @property array<string, mixed>|null $data sin datos personales
 * @property string|null $sent_by uno de ROUTES o PENDING; null: no había nada que mandarle
 * @property string|null $message_id
 * @property string|null $client_id
 * @property CarbonInterface|null $created_at
 */
class SupportCaseEvent extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cev';

    /**
     * `note`: una nota del equipo. `told`: lo que el equipo le escribió al cliente. `added`: lo que agregó el cliente. `extended`: más tiempo.
     * `step`: un paso de la lista. `edited`: cambió de qué es, qué pasó o el pedido.
     */
    public const KINDS = ['opened', 'edited', 'assigned', 'reviewing', 'waiting', 'note', 'told', 'added', 'step', 'extended', 'resolved', 'reopened', 'cancelled', 'rated'];

    public const ACTORS = ['team', 'customer', 'agent', 'app'];

    /** Le falta salir al cliente. Si el proceso se cayó en ese momento, el reloj lo vuelve a intentar. */
    public const PENDING = 'pending';

    /** Por dónde salió. `page`: no había cómo escribirle y solo lo ve en su página. */
    public const ROUTES = ['chat', 'whatsapp', 'template', 'email', 'page'];

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'case_id', 'kind', 'actor', 'user_id', 'visible', 'body', 'data', 'sent_by', 'client_id'];

    protected $hidden = ['body'];

    protected static function booted(): void
    {
        static::updating(function (self $event): void {
            if (array_diff(array_keys($event->getDirty()), ['sent_by', 'message_id']) !== []) {
                throw new LogicException('support_case_events is append only');
            }
        });
    }

    protected function casts(): array
    {
        return ['visible' => 'boolean', 'body' => 'encrypted', 'data' => 'array', 'created_at' => 'datetime'];
    }

    public function sentVia(string $via, ?string $messageId): void
    {
        $this->forceFill(['sent_by' => $via, 'message_id' => $messageId])->save();
    }
}
