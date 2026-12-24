<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WebChatCheck;

/**
 * En qué va la comprobación, para el equipo (0.90.0, `ChatIdentity` en features/inbox/types.ts): «Comprobó su correo a las 10:42», o que
 * se lo pidieron y falta que termine. Aquí sí se dice si ese dato no es de nadie o si el código no salió: al navegador, nunca. El correo
 * y el número van tapados.
 *
 * @phpstan-type Card array{state: 'asked'|'proven', channel: string|null, to: string|null, at: string, until: string|null, problem: 'nobody'|'failed'|null}
 */
final class CheckForTeam
{
    /** @return Card|null null: nadie lo ha pedido o ya venció */
    public static function of(Conversation $chat): ?array
    {
        $proof = ChatIdentity::proof($chat);
        if ($proof !== null) {
            return ['state' => 'proven', 'channel' => $proof->channel, 'to' => $proof->to_mask, 'at' => (string) $proof->verified_at?->toIso8601String(), 'until' => $proof->valid_until?->toIso8601String(), 'problem' => null];
        }
        $open = ChatChecks::pending($chat);

        return $open === null ? null
            : ['state' => 'asked', 'channel' => $open->channel, 'to' => $open->to_mask, 'at' => (string) ($open->sent_at ?? $open->created_at)?->toIso8601String(), 'until' => null, 'problem' => self::problem($open)];
    }

    /** @return 'nobody'|'failed'|null `nobody`: ese dato no es de nadie. `failed`: no salió, o el correo lo devolvió después. */
    private static function problem(WebChatCheck $check): ?string
    {
        if ($check->send_error !== null) {
            return $check->send_error === 'nobody' ? 'nobody' : 'failed';
        }

        return $check->sent_at !== null && Message::query()->where('idempotency_key', CheckMessage::key($check))->whereIn('status', ['failed', 'bounced', 'denied', 'skipped'])->exists() ? 'failed' : null;
    }
}
