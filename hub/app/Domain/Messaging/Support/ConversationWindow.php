<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Ventana de atención de una conversación (cumplimiento.md §5, M11):
 *
 * - `open`: menos de 24 h desde el último mensaje del cliente: se responde libre.
 * - `human_agent`: Messenger e Instagram (Instagram desde la 0.69.9), entre 24 h y 7 días: una persona del equipo
 *   puede responder con la etiqueta `HUMAN_AGENT` (nunca la IA, nunca marketing).
 * - `closed`: fuera de todo eso. En WhatsApp queda la plantilla aprobada; en
 *   Messenger e Instagram no queda nada hasta que el cliente vuelva a escribir.
 *
 * Un WhatsApp no oficial (Imagina Whats, Zender: WhatsApp Web) no tiene ventana de 24 h: siempre `open` (0.9.0).
 * El chat de la web tampoco (0.21.0): se le responde siempre a quien escribió en la página.
 */
final class ConversationWindow
{
    public const OPEN = 'open';

    public const HUMAN_AGENT = 'human_agent';

    public const CLOSED = 'closed';

    public const HUMAN_AGENT_DAYS = 7;

    /** Etiqueta de Messenger e Instagram para la respuesta de una persona fuera de las 24 h. */
    public const HUMAN_AGENT_TAG = 'HUMAN_AGENT';

    /**
     * Si en el canal una persona puede responder con `HUMAN_AGENT` hasta 7 días: Messenger e Instagram (0.69.9: «If a
     * human agent needs more time to respond, you can add a tag to your response», Instagram Messaging, Overview).
     */
    public static function allowsHumanAgent(Channel $channel): bool
    {
        return $channel->isSocial();
    }

    public static function state(Channel $channel, ?CarbonInterface $windowExpiresAt, ?CarbonInterface $lastInboundAt, ?CarbonInterface $at = null, bool $unofficial = false): string
    {
        if ($unofficial || $channel->hasNoWindow()) {
            return self::OPEN;
        }
        $at = $at ?? CarbonImmutable::now();
        if ($windowExpiresAt !== null && $windowExpiresAt->greaterThan($at)) {
            return self::OPEN;
        }
        if (self::allowsHumanAgent($channel) && $lastInboundAt !== null && $lastInboundAt->copy()->addDays(self::HUMAN_AGENT_DAYS)->greaterThan($at)) {
            return self::HUMAN_AGENT;
        }

        return self::CLOSED;
    }

    /** Estado de la conversación del contacto con la cuenta en el momento dado. */
    public static function forContact(string $workspaceId, string $contactId, ChannelAccount $account, CarbonInterface $at): string
    {
        $row = DB::table('conversations')->where('workspace_id', $workspaceId)->where('contact_id', $contactId)
            ->where('channel_account_id', $account->id)->first(['window_expires_at', 'last_inbound_at']);
        if ($row === null) {
            return self::CLOSED;
        }
        $parse = fn (mixed $v): ?CarbonImmutable => is_string($v) ? CarbonImmutable::parse($v, 'UTC') : null;

        return self::state($account->channel, $parse($row->window_expires_at), $parse($row->last_inbound_at), $at, $account->isUnofficial());
    }
}
