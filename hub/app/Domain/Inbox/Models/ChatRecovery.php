<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un mensaje para recuperar una venta que se quedó en un chat (0.50.0, `LostSales`): se escribió desde «Escribirles
 * uno por uno» de la lista. Se cuenta como recuperada si la persona paga un pedido en los `LostSales::RECOVERY_DAYS`
 * siguientes (`LostSales::recovered`). Sin datos personales.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string|null $conversation_id
 * @property string $cause no_reply | unpaid_order | cart_sent | slow_reply | complaint | went_quiet
 * @property string|null $value_ws el valor estimado al escribirle
 * @property string|null $channel
 * @property string|null $message_id
 * @property string|null $user_id
 * @property CarbonInterface $sent_at
 */
class ChatRecovery extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'rcv';

    protected $fillable = ['workspace_id', 'contact_id', 'conversation_id', 'cause', 'value_ws', 'channel', 'message_id', 'user_id', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'value_ws' => 'decimal:2'];
    }
}
