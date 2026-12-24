<?php

declare(strict_types=1);

namespace App\Domain\Segments\OneByOne;

use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Engine\Handlers\AiReactivateHandler;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Services\Leads\Assistant\LeadReach;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «Escribirles uno por uno» (0.27.0, K4): por dónde le escribe una persona del equipo a alguien de un grupo, y si se puede
 * ahora. Es el mismo camino de «Hoy» y del nodo «Reactivar con IA»:
 *
 * - `text`: hay una conversación con la ventana de 24 h abierta: texto libre en ese chat (servicio, `SendInboxMessage`).
 * - `template`: WhatsApp con la ventana cerrada: la plantilla de **marketing** aprobada de reactivación
 *   (`wa_reactivation`) o, si no hay, la de seguimientos (`wa_lead_followup`), en su chat (se abre como «Nuevo chat»).
 * - `email`: sin WhatsApp posible, correo de marketing.
 * - `none`: no hay por dónde (`no_contact`, `no_channel`, `no_template`, `window_closed`, y `no_account` si tiene
 *   WhatsApp o correo pero el negocio no tiene ese canal conectado).
 *
 * `policy` es `SendPolicy::check()` **sin reservar** con lo que saldría: consentimiento, horario legal del país del
 * contacto, ventana de 24 h, frecuencia y supresión. Lo mismo vuelve a revisar el despachador al enviar. Corre con el
 * espacio de trabajo activo.
 */
final class OneByOneReach
{
    public function __construct(private readonly SendPolicy $policy) {}

    /**
     * @return array{mode: 'text'|'template'|'email'|'none', channel: string|null, conversation: Conversation|null, account: ChannelAccount|null, template_id: string|null, reason: string|null}
     */
    public static function route(string $workspaceId, Contact $contact, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $conversations = Conversation::query()->where('contact_id', $contact->id)->orderByDesc('last_message_at')->orderByDesc('updated_at')->limit(5)->get();
        $accounts = ChannelAccount::query()->whereIn('id', $conversations->pluck('channel_account_id')->all())->whereIn('status', ChannelAccount::CONNECTED)->get()->keyBy('id');
        $socialClosed = false;
        foreach ($conversations as $c) {
            $account = $accounts->get($c->channel_account_id);
            // En un hilo de correo (0.96.0) no se retoma a nadie con otro tema: le va un correo aparte.
            if (! $account instanceof ChannelAccount || $account->isMailbox()) {
                continue;
            }
            if (ConversationWindow::state($account->channel, $c->window_expires_at, $c->last_inbound_at, $at, $account->isUnofficial()) === ConversationWindow::OPEN) {
                return ['mode' => 'text', 'channel' => $account->channel->value, 'conversation' => $c, 'account' => $account, 'template_id' => null, 'reason' => null];
            }
            $socialClosed = $socialClosed || $account->channel->isSocial() || $account->channel === Channel::Web;
        }
        $hasPhone = is_string($contact->phone_bidx) && $contact->phone_bidx !== '';
        $wa = $hasPhone ? ChannelAccount::defaultFor(Channel::WhatsApp) : null;
        if ($wa !== null) {
            $template = self::template($workspaceId);
            if ($template !== null) {
                // Su chat, si por ese número se puede enviar la plantilla (0.77.0); si no, por el que sí la tiene aprobada.
                $sender = new WhatsAppSender($workspaceId);
                $chat = $conversations->first(fn (Conversation $c) => ($own = $accounts->get($c->channel_account_id))?->channel === Channel::WhatsApp && $sender->sends($own, $template));
                $account = $chat !== null ? $accounts->get($chat->channel_account_id) : $sender->pick($contact->id, $template, true);

                return ['mode' => 'template', 'channel' => 'whatsapp', 'conversation' => $chat, 'account' => $account, 'template_id' => $template, 'reason' => null];
            }
        }
        $hasEmail = is_string($contact->email_bidx) && $contact->email_bidx !== '';
        $email = $hasEmail ? ChannelAccount::defaultFor(Channel::Email) : null;
        if ($email !== null) {
            return ['mode' => 'email', 'channel' => 'email', 'conversation' => null, 'account' => $email, 'template_id' => null, 'reason' => null];
        }

        return ['mode' => 'none', 'channel' => null, 'conversation' => null, 'account' => null, 'template_id' => null,
            'reason' => $wa !== null ? 'no_template' : ($socialClosed ? 'window_closed' : ($hasPhone || $hasEmail ? 'no_account' : 'no_channel'))];
    }

    /**
     * El camino y si sale ahora (`allow`), se aplaza (`defer`, con `until`) o no sale (`deny`, con el motivo).
     *
     * @return array{mode: string, channel: string|null, conversation: Conversation|null, account: ChannelAccount|null, template_id: string|null, reason: string|null, policy: array{status: string, reason: string|null, until: string|null}}
     */
    public function check(Workspace $workspace, Contact $contact, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $route = self::route($workspace->id, $contact, $at);
        if ($route['mode'] === 'none' || $route['channel'] === null) {
            return $route + ['policy' => ['status' => 'deny', 'reason' => $route['reason'], 'until' => null]];
        }
        $decision = $this->policy->check(new PolicyRequest($workspace, $contact, Channel::from($route['channel']), self::kind($route['mode']), 'inbox',
            $route['account'], $at, humanAgent: true));

        return $route + ['policy' => [
            'status' => $decision->allowed() ? 'allow' : ($decision->deferred() ? 'defer' : 'deny'),
            'reason' => $decision->allowed() ? null : $decision->reason,
            'until' => $decision->until?->toIso8601String(),
        ]];
    }

    /** Dentro de la ventana es una respuesta en el chat; fuera, escribirle a alguien de un grupo es comercial (cumplimiento.md §4.1). */
    public static function kind(string $mode): MessageKind
    {
        return $mode === 'text' ? MessageKind::Service : MessageKind::Marketing;
    }

    /** La plantilla de marketing de reactivación y, si no hay, la de seguimientos (solo de marketing: no se disfraza de utilidad). */
    public static function template(string $workspaceId): ?string
    {
        $reactivation = AiReactivateHandler::template($workspaceId, null);
        if ($reactivation !== null) {
            return $reactivation;
        }
        $followUp = TemplateRef::resolve($workspaceId, 'whatsapp', null, LeadReach::TEMPLATE_KEY);

        return $followUp !== null && DB::table('templates')->where('workspace_id', $workspaceId)->where('id', $followUp)->value('category') === 'marketing' ? $followUp : null;
    }
}
