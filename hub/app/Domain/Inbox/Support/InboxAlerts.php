<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Notices\Support\NoticePreferences;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A quién se le avisa de la bandeja con la app cerrada (0.9.0), según «Mis avisos» → Chats de cada persona
 * (`NoticePreferences`, grupo `conversations`):
 *
 * - Un mensaje nuevo: a quien tiene el chat; sin dueño, a quienes ven todos los chats y eligieron «de todo el negocio»
 *   (`scope = all`; solo dueños y administradores lo eligen; si nadie, a todos los que ven todos los chats). Push
 *   del celular o del navegador (`push`) con el nombre de la persona y el comienzo de lo que escribió (0.77.0), como
 *   WhatsApp. El aviso de cada chat es uno solo y se actualiza con cada mensaje; suena como mucho una vez cada 2 minutos.
 *   Con «Mostrar el mensaje en el aviso» apagado sale solo el nombre.
 * - Un chat que la IA pasó a una persona (`UpdateConversation::handoff`): a quien lo tiene o, sin dueño, a los mismos
 *   (`targets`); ese aviso sale por el centro de avisos con los canales que eligió cada uno (push, correo, WhatsApp).
 *
 * Con la app abierta, el aviso (sonido, ventana del sistema y el número en la pestaña) lo da la SPA con el evento en
 * tiempo real de la bandeja.
 */
final class InboxAlerts
{
    /** Cada cuánto suena, como mucho, el aviso de un mismo chat; entre tanto se actualiza en silencio. */
    private const RING_SECONDS = 120;

    public function __construct(private readonly PushNotifier $push) {}

    /** Avisa del último mensaje del cliente (cola `messages:push`, `PushInboundMessage`). */
    public function inbound(Workspace $workspace, Conversation $conversation, ?string $assignee): int
    {
        $last = ChatPreview::last($conversation);
        $channel = ChatPreview::channel($conversation);
        $unread = (int) $conversation->unread_count;
        $sent = 0;
        foreach (self::targets($workspace, $assignee, $conversation->team_id) as $userId) {
            $role = self::role($workspace, $userId);
            if ($role?->can('useInbox') !== true || ! self::wants($workspace, $userId, 'push')
                // Varios mensajes seguidos son varios trabajos: el primero que corre ya lleva el último texto.
                || ($last !== null && ! Cache::add('ws:'.$workspace->id.':inbox-pushed:'.$last->id.':'.$userId, 1, 3600))) {
                continue;
            }
            $who = ChatPreview::who($conversation, $role->can('exportContacts'));
            $line = $last !== null && self::showsMessage($workspace, $userId) ? ChatPreview::line((array) $last->payload) : null;
            $sent += $this->push->notify($workspace->id, $userId, new PushMessage(
                title: ($line !== null ? $who : __('Mensaje nuevo de :name', ['name' => $who])).($channel !== null ? ' · '.$channel : ''),
                url: self::path($workspace, $conversation),
                body: match (true) {
                    $line === null => $unread > 1 ? (string) __(':n mensajes sin leer', ['n' => $unread]) : null,
                    $unread > 1 => (string) __(':n mensajes · :text', ['n' => $unread, 'text' => $line]),
                    default => $line,
                },
                tag: self::tag($conversation->id),
                ring: Cache::add('ws:'.$workspace->id.':inbox-push:'.$conversation->id.':'.$userId, 1, self::RING_SECONDS),
                // Botones del aviso (0.19.0): «Tomar» (te lo asigna y pausa la IA) y «Responder»; los hace la bandeja al abrir.
                actions: [['action' => 'take', 'title' => __('Tomar')], ['action' => 'reply', 'title' => __('Responder')]],
                unread: $conversation->id,
            ));
        }

        return $sent;
    }

    /** La etiqueta de los avisos de un chat: el nuevo reemplaza al anterior del mismo chat y no tapa los de otros. */
    public static function tag(string $conversationId): string
    {
        return 'chat-'.PrefixedId::encode(Conversation::ID_PREFIX, $conversationId);
    }

    /** La de lo que la IA le pregunta al equipo en ese chat (0.87.0): un mensaje nuevo del cliente no la tapa. */
    public static function questionTag(string $conversationId): string
    {
        return 'pregunta-'.PrefixedId::encode(Conversation::ID_PREFIX, $conversationId);
    }

    public static function path(Workspace $workspace, Conversation $conversation): string
    {
        return '/w/'.$workspace->publicId().'/bandeja/'.$conversation->publicId();
    }

    /** ¿La persona deja ver en el aviso lo que escribió el cliente? («Mis avisos» → «Mostrar el mensaje en el aviso»). */
    public static function showsMessage(Workspace $workspace, string $userId): bool
    {
        return (bool) (self::prefs($workspace, $userId)['preview'] ?? true);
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

    /** ¿Puede abrir ese chat? (la misma regla de la lista, `InboxQuery::visible`): si no, un aviso nunca le muestra lo que dice. */
    public static function canSee(Workspace $workspace, Conversation $conversation, string $userId): bool
    {
        $role = self::role($workspace, $userId);
        if ($role?->can('useInbox') !== true) {
            return false;
        }

        return $role->can('viewAllContacts') || $conversation->assignee_id === $userId
            || ($conversation->assignee_id === null && $conversation->team_id !== null && in_array($conversation->team_id, InboxTeam::idsOf($userId), true));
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

    /** @return array<string, bool|int|string> */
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
