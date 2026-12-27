<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Support\PersonalTalk;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * «La IA no respondió» (0.16.0): la IA debía contestar sola este chat (modo automático) y el cliente lleva un rato sin
 * respuesta. Dice por qué en una clave que la bandeja pone en palabras, con «Tomar el chat»: el horario del equipo, sin
 * saldo de IA, la IA apagada en la plataforma, el proveedor falló, sigue escuchando o mirando lo que mandó, no pudo
 * entenderlo, la ventana de 24 h se cerró, el contacto no es cliente, o no se sabe (la cola no corrió). También lo usa el
 * aviso al equipo (`WatchUnansweredChat`). Nunca cuando la IA ya va a responder (`reply_at`) o la conversación la atiende
 * una persona u otro asistente conectado al número (0.87.0).
 */
final class AiNoReply
{
    public const REASONS = ['team_hours', 'no_balance', 'own_budget', 'ai_disabled', 'provider', 'understanding', 'unreadable', 'window_closed', 'not_customer', 'blocked', 'reconnecting', 'channel_off', 'unknown'];

    /** @return array{reason: string, since: string}|null */
    public static function for(Conversation $c, AgentSettings $settings, Workspace $workspace, ?CarbonInterface $now = null): ?array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $since = $c->getAttribute('awaiting_since');
        $wait = max(0, (int) config('igr-ai.agent.no_reply_seconds', 45));
        if (! $settings->enabled || $c->ai_mode !== 'auto' || $c->ai_hold !== null || $c->status === 'closed' || $since === null || OtherAssistant::holds($c, $now)
            || CarbonImmutable::instance($since)->greaterThan($now->subSeconds($wait))) {
            return null;
        }
        $last = Message::query()->where('conversation_id', $c->id)->asked()->orderByDesc('id')->first();
        if ($last === null || RunConversationAgent::answered($c, $last)) {
            return null;
        }
        // Un correo lo contesta después de unos minutos, por si llega otro (0.96.0): todavía no falta nada.
        if ($c->isMail() && $last->created_at?->greaterThan($now->subSeconds($wait + MailTraffic::wait($last))) === true) {
            return null;
        }
        $status = AgentAttention::status($c, $settings, $workspace, $now);
        if ($status['reply_at'] !== null) {
            return null;
        }
        // El número no envía ahora (0.75.0): en pausa, desconectado o mientras Meta lo reconecta.
        $account = ChannelAccount::query()->find($c->channel_account_id);
        if ($account !== null && ! $account->isActive()) {
            return ['reason' => $account->acceptsSends() ? 'reconnecting' : 'channel_off', 'since' => CarbonImmutable::instance($since)->toIso8601String()];
        }
        $turn = AgentTurn::query()->where('conversation_id', $c->id)->where('inbound_message_id', $last->id)->where('is_test', false)->latest('id')->first();
        $reason = self::reason(
            // Un turno sin terminar (0.77.0) sigue en curso: todavía no hay falla que contar.
            turnStatus: $turn?->latency_ms === null ? null : $turn->status,
            turnReason: $turn?->handoff_reason,
            error: is_array($turn?->validation) ? ($turn->validation['error'] ?? null) : null,
            teamHours: $status['team_hours'],
            understanding: MediaUnderstanding::pending($last),
            windowOpen: $account?->isUnofficial() === true || $account?->channel->hasNoWindow() === true || ($c->window_expires_at !== null && $c->window_expires_at->isFuture()),
            customer: ContactRelationship::contactAiReplies(Contact::query()->find($c->contact_id)) && ! PersonalTalk::inChat($c),
        );

        return $reason === null ? null : ['reason' => $reason, 'since' => CarbonImmutable::instance($since)->toIso8601String()];
    }

    /**
     * La regla, sin base de datos (con pruebas): de lo que pasó con el último mensaje, el motivo; null si la IA sí atendió
     * (respondió, sugirió, pasó el chat o un mensaje más nuevo lo reemplazó).
     */
    public static function reason(?string $turnStatus, ?string $turnReason, mixed $error, bool $teamHours, bool $understanding, bool $windowOpen, bool $customer): ?string
    {
        if (in_array($turnStatus, ['replied', 'suggested', 'handoff', 'superseded'], true)) {
            return null;
        }
        if ($turnStatus === 'failed') {
            return match ($error) {
                'budget' => 'no_balance',
                'own_budget' => 'own_budget',
                'disabled' => 'ai_disabled',
                default => 'provider',
            };
        }
        if ($turnStatus === 'blocked') {
            return match (true) {
                $turnReason === 'no_text', str_starts_with((string) $turnReason, 'unreadable') => 'unreadable',
                default => 'blocked',
            };
        }
        if (! $customer) {
            return 'not_customer';
        }
        if ($teamHours) {
            return 'team_hours';
        }
        if ($understanding) {
            return 'understanding';
        }
        if (! $windowOpen) {
            return 'window_closed';
        }

        return 'unknown';
    }
}
