<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una ejecución de una acción propia (0.22.0, docs/diseno/acciones-revisor.md §3.2): una consulta que se hizo, o un
 * cambio que espera la confirmación del cliente y lo que pasó al confirmarlo. La entrada y la salida van cifradas
 * (pueden llevar datos del cliente) y la salida se recorta a 4 KB. Conserva la clave y el nombre de la acción aunque se
 * borre. Retención: 180 días (`igr:retention:purge`).
 *
 * Desde la 0.90.0 también lo que el agente ya sabía hacer (un cupón, un cobro, una cita): sin `action_id`, se reconoce por su clave
 * (`Support\OwnThings`). `decided_by` es la persona del equipo que la autorizó o dijo que no.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $action_id
 * @property string $action_key
 * @property string $action_name
 * @property string $kind read | write
 * @property string|null $conversation_id
 * @property string|null $contact_id
 * @property string|null $turn_id
 * @property string $status succeeded | failed | awaiting_confirmation | confirmed | declined | expired | simulated | rejected
 * @property array<string, mixed>|null $input
 * @property array<string, mixed>|null $output
 * @property int|null $http_status
 * @property int|null $ms
 * @property string|null $error
 * @property Carbon|null $expires_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $executed_at
 * @property string|null $confirmation_message_id
 * @property string|null $decided_by
 * @property bool $is_test
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentActionRun extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'aar';

    public const STATUSES = ['succeeded', 'failed', 'awaiting_confirmation', 'confirmed', 'declined', 'expired', 'simulated', 'rejected'];

    /** Lo que se guarda de la respuesta, como mucho. */
    public const OUTPUT_MAX = 4096;

    protected $table = 'ai_agent_action_runs';

    protected $fillable = ['workspace_id', 'action_id', 'action_key', 'action_name', 'kind', 'conversation_id', 'contact_id', 'turn_id', 'status', 'input', 'output',
        'http_status', 'ms', 'error', 'expires_at', 'confirmed_at', 'executed_at', 'confirmation_message_id', 'decided_by', 'is_test'];

    protected $hidden = ['input', 'output'];

    protected function casts(): array
    {
        return [
            'input' => 'encrypted:array',
            'output' => 'encrypted:array',
            'http_status' => 'integer',
            'ms' => 'integer',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'executed_at' => 'datetime',
            'is_test' => 'boolean',
        ];
    }

    /**
     * Lo que lleva el evento `action` del chat: la ejecución, el nombre, el estado, la clase y, si falló, la clave del
     * motivo. Nunca la entrada ni la salida.
     *
     * @return array{run: string, name: string, status: string, kind: string, error?: string}
     */
    public static function eventData(self $run): array
    {
        return ['run' => $run->publicId(), 'name' => $run->action_name, 'status' => $run->status, 'kind' => $run->kind]
            + ($run->status === 'failed' && $run->error !== null ? ['error' => $run->error] : []);
    }

    /**
     * La salida que se guarda: los valores y, si no caben en 4 KB, recortados.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    public static function clip(array $output): array
    {
        $json = (string) json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) <= self::OUTPUT_MAX) {
            return $output;
        }

        return ['truncated' => true, 'preview' => mb_strcut($json, 0, self::OUTPUT_MAX - 64)];
    }
}
