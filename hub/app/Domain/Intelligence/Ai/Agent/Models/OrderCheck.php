<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un pedido del que el agente quedó de avisar (0.87.0, docs/diseno/agente-pregunta-equipo.md §3). Lo mueve `Agent\Orders\OrderChecks`.
 *
 * `status`: `pending` (se espera la novedad, o ya la hay y falta contarla), `told` (se la contó la IA), `already_told` (se la contó un
 * flujo o una persona), `expired` (no hubo novedad: se le dijo y el chat pasó a una persona), `team` (se la cuenta una persona) o
 * `canceled` (ya no hay a quién contársela).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string|null $contact_id
 * @property string|null $turn_id
 * @property string $site_id
 * @property string|null $order_id el del hub (`Commerce\Models\Order`), si ya había llegado
 * @property string $order_number
 * @property string $waiting_for shipment | payment | status
 * @property array<string, mixed> $seen cómo estaba al prometerlo (`OrderState::seen`)
 * @property array<string, mixed>|null $news lo que contestó la tienda y el hub todavía no sabe: `{kind, order, at}`
 * @property int $attempts
 * @property Carbon|null $next_at
 * @property Carbon|null $telling_at
 * @property string $status pending | told | already_told | expired | canceled | team
 * @property string|null $reason window | taken | channel | gone | same | unknown
 * @property string|null $reply_turn_id
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 */
class OrderCheck extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'aoc';

    /** Lo que se puede esperar de un pedido. */
    public const WAITING_FOR = ['shipment', 'payment', 'status'];

    protected $table = 'ai_order_checks';

    protected $fillable = ['workspace_id', 'conversation_id', 'contact_id', 'turn_id', 'site_id', 'order_id', 'order_number', 'waiting_for', 'seen', 'news', 'attempts', 'next_at',
        'telling_at', 'status', 'reason', 'reply_turn_id'];

    protected function casts(): array
    {
        return [
            'seen' => 'array',
            'news' => 'array',
            'attempts' => 'integer',
            'next_at' => 'datetime',
            'telling_at' => 'datetime',
        ];
    }
}
