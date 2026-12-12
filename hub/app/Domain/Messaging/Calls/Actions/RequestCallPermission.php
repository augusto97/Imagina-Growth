<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Actions;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Calls\Models\CallPermissionRequest;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Calls\Support\CallPermissions;
use App\Domain\Messaging\Calls\Support\CallUnavailable;
use App\Domain\Messaging\Calls\Support\OutboundCalls;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * «¿Te podemos llamar?» desde el chat (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): una persona del equipo le pide
 * a la persona del chat permiso para llamarla por WhatsApp. La IA nunca lo pide.
 *
 * - Con la ventana de 24 h abierta: el mensaje interactivo de Meta (`call_permission_request`) con el texto elegido.
 * - Fuera de ella: una plantilla aprobada de ese número con el componente de permiso (`OutboundCalls::permissionTemplates`),
 *   que pasa por `SendPolicy` como cualquier plantilla (la de marketing pide el consentimiento de marketing).
 * - Topes de Meta: 1 pedido cada 24 h y 2 cada 7 días por persona (`CallPermissions::requestLimit`).
 *
 * El mensaje sale por `SendInboxMessage` (queda en el chat como cualquier envío, sin pausar la IA) y el pedido se anota
 * en `call_permission_requests` y en la historia (`call_permission` `requested`). La respuesta llega por el webhook
 * (`RecordCallPermissionReply`).
 */
final class RequestCallPermission
{
    public function __construct(private readonly SendInboxMessage $send) {}

    /**
     * @return array{request: CallPermissionRequest, message_id: string|null, via: string}
     *
     * @throws CallUnavailable
     */
    public function handle(Workspace $workspace, Conversation $conversation, string $userId, ?string $text = null, ?string $templateId = null): array
    {
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $contact = Contact::query()->find($conversation->contact_id);
        if ($account === null || $contact === null || ! CallingAccount::receives($account)) {
            throw new CallUnavailable('not_enabled', OutboundCalls::message('not_enabled'));
        }
        if (OutboundCalls::phone($contact, $workspace) === null) {
            throw new CallUnavailable('no_phone', OutboundCalls::message('no_phone'));
        }
        if (CallPermissions::valid(CallPermissions::of($account->id, $contact->id))) {
            throw new CallUnavailable('has_permission', OutboundCalls::message('has_permission'));
        }
        $limit = CallPermissions::requestLimit($account->id, $contact->id);
        if ($limit !== null) {
            throw new CallUnavailable('request_limit', OutboundCalls::message('request_limit'), $limit['until']);
        }

        $open = $conversation->window_expires_at !== null && $conversation->window_expires_at->isFuture();
        if ($open) {
            $via = 'interactive';
            $text = trim((string) $text) !== '' ? trim((string) $text) : OutboundCalls::defaultRequestText($workspace);
            $input = ['type' => 'call_permission', 'text' => $text];
        } else {
            $via = 'template';
            $templates = OutboundCalls::permissionTemplates($account);
            $id = $templateId !== null ? PrefixedId::decode(Template::ID_PREFIX, $templateId) : ($templates[0]->id ?? null);
            $template = collect($templates)->first(fn (Template $t) => $t->id === $id);
            if ($template === null) {
                throw new CallUnavailable('needs_template', OutboundCalls::message('needs_template'));
            }
            $input = ['type' => 'template', 'template_id' => $template->publicId()];
        }
        $input += ['client_id' => 'callperm-'.Str::uuid()->toString(), 'keep_ai' => true];

        try {
            $result = $this->send->handle($conversation, $input, $userId);
        } catch (InvalidArgumentException $e) {
            throw new CallUnavailable('policy', $e->getMessage());
        }
        if (! in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true)) {
            $reason = (string) ($result['reason'] ?? '');
            $until = is_string($result['until'] ?? null) ? CarbonImmutable::parse($result['until']) : null;
            throw new CallUnavailable($result['status'] === DispatchResult::DEFERRED ? 'later' : 'policy',
                __('No se pudo pedir el permiso: :reason.', ['reason' => mb_strtolower(PolicyDecision::label($reason))]), $until);
        }

        $request = CallPermissionRequest::query()->create([
            'workspace_id' => $workspace->id, 'channel_account_id' => $account->id, 'contact_id' => $contact->id,
            'conversation_id' => $conversation->id, 'requested_by' => $userId, 'via' => $via,
            'message_id' => $result['message_id'], 'sent_at' => now(),
        ]);
        ConversationEvent::record($workspace->id, $conversation->id, 'call_permission', $userId, [
            'state' => 'requested', 'via' => $via, 'user' => PrefixedId::encode(User::ID_PREFIX, $userId),
        ]);

        return ['request' => $request, 'message_id' => $result['message_id'], 'via' => $via];
    }
}
