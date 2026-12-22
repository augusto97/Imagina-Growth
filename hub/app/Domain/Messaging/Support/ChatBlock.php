<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\Conversation;

/**
 * Bloquear a quien molesta (0.80.0): **la** regla de un chat bloqueado (`conversations.blocked_at`). Vale para esa persona en
 * esa cuenta. Lo que escriba se guarda callado (`InboundHandler`), no suena si llama, la IA no le responde y nada le sale por ahí
 * (`SendPolicy`), venga de donde venga. `blocked_scope` dice hasta dónde llega:
 *
 * - `provider`: también quedó bloqueada en el canal, y no puede escribir ni llamar.
 * - `window`: WhatsApp solo deja bloquear a quien escribió en las últimas 24 horas; se hace cuando vuelva a escribir.
 * - `here`: el canal no deja bloquear; solo queda en silencio aquí.
 * - `failed`: el canal no lo aceptó; se intenta otra vez cuando vuelva a escribir.
 */
final class ChatBlock
{
    public const PROVIDER = 'provider';

    public const WINDOW = 'window';

    public const HERE = 'here';

    public const FAILED = 'failed';

    /** El chat bloqueado de esa persona en esa cuenta, o null. `SendPolicy` también corre sin un espacio de trabajo activo. */
    public static function of(string $workspaceId, string $accountId, string $contactId): ?Conversation
    {
        return Conversation::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('channel_account_id', $accountId)->where('contact_id', $contactId)->whereNotNull('blocked_at')->first();
    }
}
