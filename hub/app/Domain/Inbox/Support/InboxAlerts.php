<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Notices\Support\NoticePreferences;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A quién se le avisa de la bandeja con la app cerrada (0.9.0), según «Mis avisos» → Chats de cada persona
 * (`NoticePreferences`, grupo `conversations`):
 *
 * - Un mensaje nuevo: a quien tiene el chat; sin dueño, a quienes ven todos los chats y eligieron «de todo el negocio»
 *   (`scope = all`; solo dueños y administradores lo eligen; si nadie, a todos los que ven todos los chats). Push
 *   del navegador (`push`), como mucho uno por chat y persona cada 2 minutos, sin texto del mensaje ni datos del cliente.
 * - Un chat que la IA pasó a una persona (`UpdateConversation::handoff`): a quien lo tiene o, sin dueño, a los mismos
 *   (`targets`); ese aviso sale por el centro de avisos con los canales que eligió cada uno (push, correo, WhatsApp).
 *
 * Con la app abierta, el aviso (sonido, ventana del sistema y el número en la pestaña) lo da la SPA con el evento en
 * tiempo real de la bandeja.
 */
final class InboxAlerts
{
    private const THROTTLE_SECONDS = 120;

    public function __construct(private readonly PushNotifier $push) {}

    public function inbound(Workspace $workspace, Conversation $conversation, ?string $assignee): int
    {
        $sent = 0;
        foreach (self::targets($workspace, $assignee, $conversation->team_id) as $userId) {
            if (! self::wants($workspace, $userId, 'push') || ! Cache::add('ws:'.$workspace->id.':inbox-push:'.$conversation->id.':'.$userId, 1, self::THROTTLE_SECONDS)) {
                continue;
            }
            // Botones del aviso (0.19.0): «Tomar» (te lo asigna y pausa la IA) y «Responder»; los hace la bandeja al abrir.
            $sent += $this->push->notify($workspace->id, $userId, __('Nuevo mensaje en la bandeja'), '/w/'.$workspace->publicId().'/bandeja/'.$conversation->publicId(), [
                ['action' => 'take', 'title' => __('Tomar')],
                ['action' => 'reply', 'title' => __('Responder')],
            ]);
        }

        return $sent;
    }

    /**
     * Quién se entera de un chat: su dueño o, sin dueño, quienes atienden la bandeja, ven todos los chats y eligieron «de
     * todo el negocio» (si nadie lo eligió, todos los que ven todos los chats: un chat sin dueño no puede quedar sin que
     * nadie lo vea). Un agente solo ve sus chats: no se le avisa de uno que no puede abrir. Un chat sin dueño en la cola de
     * un equipo (0.39.0) avisa a los miembros del equipo, que sí lo ven.
     *
     * @return list<string>
     */
    public static function targets(Workspace $workspace, ?string $assignee, ?string $teamId = null): array
    {
        // Quien ya no es del equipo no se entera de nada: el chat avisa como uno sin dueño (0.75.0).
        if (TeamMembership::has($workspace->id, $assignee)) {
            return [(string) $assignee];
        }
        // En la cola de un equipo (0.39.0): sus miembros que atienden la bandeja; un equipo vacío avisa como siempre.
        if ($teamId !== null) {
            $team = InboxTeam::query()->where('workspace_id', $workspace->id)->find($teamId);
            $members = $team !== null ? array_values(array_intersect($team->members(), AssignConversation::agents($workspace->id))) : [];
            if ($members !== []) {
                return $members;
            }
        }
        $seeAll = array_values(array_filter(AssignConversation::agents($workspace->id), fn (string $userId) => self::role($workspace, $userId)?->can('viewAllContacts') === true));
        $watchers = array_values(array_filter($seeAll, fn (string $userId) => self::scope($workspace, $userId) === 'all'));

        return $watchers !== [] ? $watchers : $seeAll;
    }

    /** ¿La persona quiere los avisos de chats por ese canal (`in_app`, `push`, `email`, `whatsapp`)? */
    public static function wants(Workspace $workspace, string $userId, string $channel): bool
    {
        return (bool) (self::prefs($workspace, $userId)[$channel] ?? false);
    }

    private static function scope(Workspace $workspace, string $userId): string
    {
        return (string) (self::prefs($workspace, $userId)['scope'] ?? 'mine');
    }

    /** @return array<string, bool|string> */
    private static function prefs(Workspace $workspace, string $userId): array
    {
        $saved = NoticePreference::query()->where('user_id', $userId)->first();

        return NoticePreferences::for($userId, self::role($workspace, $userId), $saved)['conversations'];
    }

    private static function role(Workspace $workspace, string $userId): ?WorkspaceRole
    {
        return WorkspaceRole::tryFrom((string) DB::table('workspace_user')->where('workspace_id', $workspace->id)->where('user_id', $userId)->value('role'));
    }
}
