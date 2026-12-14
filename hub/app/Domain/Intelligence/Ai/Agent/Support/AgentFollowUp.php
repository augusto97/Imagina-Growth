<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Engine\Handlers\AiReactivateHandler;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\AdFreeWindow;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Seguimiento automático del agente (0.10.0, estudio → «Seguimiento»): si el cliente deja de responder después de un
 * mensaje de la IA, la IA retoma la conversación pasadas `after_hours` horas, como mucho `max` veces desde el último
 * mensaje del cliente. Solo cuando:
 *
 * - la IA responde sola en el chat (modo `auto`, sin pausa ni traspaso), el chat está abierto y es de un cliente (no de
 *   familia, amigos, equipo ni proveedores);
 * - lo último del chat lo escribió la IA (si respondió alguien del equipo, la IA no se mete) y fue hace entre
 *   `after_hours` y `after_hours + 24` horas (lo más viejo ya no se retoma);
 * - la ventana de 24 h sigue abierta (WhatsApp no oficial no tiene) y es de día en el negocio (8:00 a 20:00);
 * - o, desde la 0.45.0, la ventana de 24 h se cerró pero sigue la ventana gratis de un anuncio de clic a WhatsApp
 *   (`AdFreeWindow`) y hay plantilla de reactivación aprobada: el seguimiento sale con ella (`route()` = `template`),
 *   como marketing (consentimiento, horario y frecuencia por `SendPolicy`), y Meta no lo cobra.
 *
 * El modelo decide si hace falta: si la conversación ya terminó, no envía nada (`SalesAgent::followUp`).
 */
final class AgentFollowUp
{
    public const DAY_START = 8;

    public const DAY_END = 20;

    /** @return list<array{conversation: Conversation, attempt: int}> los chats que toca retomar ahora */
    public static function due(Workspace $workspace, AgentSettings $settings, ?CarbonInterface $now = null): array
    {
        $rules = $settings->followUpRules();
        $now = CarbonImmutable::instance($now ?? now());
        if (! $settings->enabled || $settings->default_mode === 'off' || ! $rules['enabled'] || ! self::daytime($workspace, $now)) {
            return [];
        }
        $hours = $rules['after_hours'];
        $candidates = Conversation::query()->where('status', 'open')->where('ai_mode', 'auto')->whereNull('ai_hold')->whereNull('ai_review_turn_id')
            ->whereNotNull('last_outbound_at')
            ->whereBetween('last_outbound_at', [$now->subHours($hours + 24), $now->subHours($hours)])
            ->where(fn ($q) => $q->whereNull('last_inbound_at')->orWhereColumn('last_inbound_at', '<', 'last_outbound_at'))
            ->whereNotIn('contact_id', ContactRelationship::idsWithout('ai'))
            ->orderBy('last_outbound_at')->limit(50)->get();
        $out = [];
        foreach ($candidates as $c) {
            $attempt = self::attempt($c, $rules['max'], $now);
            if ($attempt !== null) {
                $out[] = ['conversation' => $c, 'attempt' => $attempt];
            }
        }

        return $out;
    }

    /** El número de este seguimiento (1 o 2), o null si este chat no lo necesita ahora. */
    public static function attempt(Conversation $c, int $max, ?CarbonInterface $now = null): ?int
    {
        if (self::route($c, $now) === null) {
            return null;
        }
        $last = Message::query()->where('conversation_id', $c->id)->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($last === null || $last->direction !== 'out') {
            return null;
        }
        $author = ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'message')->where('message_id', $last->publicId())->value('actor');
        if ($author !== 'ai') {
            return null;
        }
        $since = $c->last_inbound_at ?? $c->getAttribute('opened_at');
        $done = ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'follow_up')
            ->when($since !== null, fn ($q) => $q->where('created_at', '>', $since))->count();

        return $done < $max ? $done + 1 : null;
    }

    /**
     * Por dónde sale el seguimiento ahora: `text` con la ventana de 24 h abierta, `template` en la ventana gratis de un
     * anuncio con la plantilla de reactivación (0.45.0), o null si no se puede.
     *
     * @return 'text'|'template'|null
     */
    public static function route(Conversation $c, ?CarbonInterface $now = null): ?string
    {
        $account = ChannelAccount::query()->find($c->channel_account_id);
        // El chat de la web no tiene seguimiento (0.21.0): el visitante ya no está en la página para leerlo.
        if ($account === null || $account->channel->hasNoWindow()) {
            return null;
        }
        if (ConversationWindow::state($account->channel, $c->window_expires_at, $c->last_inbound_at, $now, $account->isUnofficial()) === ConversationWindow::OPEN) {
            return 'text';
        }

        return AdFreeWindow::appliesTo($account) && AdFreeWindow::freeUntil($c, $now) !== null && self::template($c->workspace_id) !== null ? 'template' : null;
    }

    /** La plantilla del seguimiento fuera de las 24 h: la de reactivación aprobada (la misma de «Reactivar con IA»). */
    public static function template(string $workspaceId): ?string
    {
        return TemplateRef::resolve($workspaceId, 'whatsapp', null, AiReactivateHandler::TEMPLATE_KEY);
    }

    /** ¿Es de día en el negocio? (no se escribe de noche para retomar una conversación) */
    public static function daytime(Workspace $workspace, CarbonInterface $now): bool
    {
        $hour = (int) CarbonImmutable::instance($now)->setTimezone($workspace->timezone ?: 'America/Bogota')->format('G');

        return $hour >= self::DAY_START && $hour < self::DAY_END;
    }
}
