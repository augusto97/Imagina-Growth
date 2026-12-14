<?php

declare(strict_types=1);

namespace App\Domain\Consent\Policy;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * El marketing respeta los chats (0.47.0, paso 5c de `SendPolicy`, cumplimiento.md §4.2): **la** regla.
 *
 * - **Queja reciente** (`skip_complaints`, prendida de fábrica): si un chat del contacto tiene la intención `complaint` y
 *   se movió en los últimos `COMPLAINT_DAYS` días, no le sale ninguna promoción (deny `open_complaint`). Al que se queja
 *   no se le vende: primero se le resuelve.
 * - **Chat en curso** (`pause_active_chat`, prendida de fábrica): si tiene un chat abierto en el que escribió en las
 *   últimas `ACTIVE_HOURS` horas, la promoción espera hasta que pasen (defer `active_chat`): no se le cruza una campaña a
 *   media conversación.
 *
 * Solo marketing: los mensajes de servicio (respuestas, avisos de pedido) siempre pasan por aquí sin freno.
 */
final class ChatGuard
{
    public const COMPLAINT_DAYS = 7;

    public const ACTIVE_HOURS = 12;

    /** @return array{skip_complaints: bool, pause_active_chat: bool} */
    public static function settings(Workspace $workspace): array
    {
        $limits = (array) $workspace->setting('frequency', []);

        return [
            'skip_complaints' => (bool) ($limits['skip_complaints'] ?? true),
            'pause_active_chat' => (bool) ($limits['pause_active_chat'] ?? true),
        ];
    }

    public static function check(Workspace $workspace, string $contactId, CarbonImmutable $at): ?PolicyDecision
    {
        $settings = self::settings($workspace);
        $chats = fn () => DB::table('conversations')->where('workspace_id', $workspace->id)->where('contact_id', $contactId);
        if ($settings['skip_complaints'] && $chats()->where('intent', 'complaint')
            ->where('last_message_at', '>=', $at->subDays(self::COMPLAINT_DAYS))->exists()) {
            return PolicyDecision::deny(PolicyDecision::OPEN_COMPLAINT);
        }
        if ($settings['pause_active_chat']) {
            $last = $chats()->where('status', '!=', 'closed')->where('last_inbound_at', '>', $at->subHours(self::ACTIVE_HOURS))->max('last_inbound_at');
            if ($last !== null) {
                return PolicyDecision::defer(CarbonImmutable::parse((string) $last)->addHours(self::ACTIVE_HOURS)->addMinute(), PolicyDecision::ACTIVE_CHAT);
            }
        }

        return null;
    }
}
