<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Calls\Models\CallPermission;
use App\Domain\Messaging\Calls\Models\CallPermissionRequest;
use App\Domain\Messaging\Calls\Support\CallPermissions;
use App\Domain\Messaging\Channels\Data\CallPermissionReply;
use App\Domain\Messaging\Coexistence\BusinessAppContacts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * La respuesta de una persona al permiso para llamarla (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2), desde el
 * webhook (`call_permission_reply`):
 *
 * - Aceptó: permiso temporal (con el vencimiento de Meta, 7 días) o permanente; origen `callback` si Meta lo dio porque
 *   la persona llamó, `request` si respondía a «¿Te podemos llamar?» y `profile` si lo dio desde el perfil del negocio.
 * - Lo negó: `denied`. Meta lo quitó solo por 4 llamadas sin contestar: `none` con `unanswered`.
 * - Queda en la historia del chat (`call_permission` con `granted`, `denied` o `revoked`; el temporal de quien llamó no
 *   se anota: ya se ve la llamada) y el último pedido sin respuesta queda contestado.
 *
 * Idempotente por el ID del mensaje de Meta (Meta reintenta el webhook). Sin datos personales en lo que se guarda.
 */
final class RecordCallPermissionReply
{
    /** Cuánto se busca hacia atrás el «¿Te podemos llamar?» que contesta. */
    private const REQUEST_DAYS = 30;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly BusinessAppContacts $appContacts,
    ) {}

    public function handle(ChannelAccount $account, CallPermissionReply $reply): ?CallPermission
    {
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return null;
        }

        return $this->current->run($workspace, fn (): ?CallPermission => $this->record($workspace, $account, $reply));
    }

    private function record(Workspace $workspace, ChannelAccount $account, CallPermissionReply $reply): ?CallPermission
    {
        $contact = $this->contact($workspace, $reply);
        if ($contact === null) {
            return null;
        }
        if ($reply->messageId !== '' && ! Cache::add(RedisKey::for($workspace->id, 'callperm:'.hash('sha256', $reply->messageId)), 1, now()->addDays(2))) {
            return CallPermissions::of($account->id, $contact->id); // Meta repitió el webhook
        }
        $request = CallPermissionRequest::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)
            ->whereNull('response')->where('sent_at', '>', now()->subDays(self::REQUEST_DAYS))->orderByDesc('sent_at')->first();

        if ($reply->accepted()) {
            $source = $reply->fromCall() ? 'callback' : ($request !== null ? 'request' : 'profile');
            $permission = CallPermissions::grant($account, $contact->id, $reply->permanent ? CallPermission::PERMANENT : CallPermission::TEMPORARY, $source, $reply->expiresAt, $reply->at);
            if (! $reply->fromCall()) {
                $request?->forceFill(['response' => 'accepted', 'responded_at' => $reply->at])->save();
                $this->history($workspace, $account, $contact, 'contact', [
                    'state' => 'granted', 'kind' => $permission->kind, 'source' => $source,
                    'expires_at' => $permission->kind === CallPermission::TEMPORARY ? $permission->expires_at?->toIso8601String() : null,
                ]);
            }

            return $permission;
        }

        $automatic = $reply->source === 'automatic';
        $permission = CallPermissions::end($account, $contact->id, $automatic ? 'unanswered' : 'customer');
        if (! $automatic) {
            $request?->forceFill(['response' => 'rejected', 'responded_at' => $reply->at])->save();
        }
        $this->history($workspace, $account, $contact, $automatic ? 'system' : 'contact', $automatic
            ? ['state' => 'revoked', 'reason' => 'unanswered']
            : ['state' => 'denied']);

        return $permission;
    }

    /** @param  array<string, mixed>  $data */
    private function history(Workspace $workspace, ChannelAccount $account, Contact $contact, string $actor, array $data): void
    {
        $conversation = Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->first();
        if ($conversation === null) {
            return;
        }
        ConversationEvent::record($workspace->id, $conversation->id, 'call_permission', $actor, array_filter($data, fn ($v) => $v !== null));
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'call', $conversation->assignee_id));
    }

    private function contact(Workspace $workspace, CallPermissionReply $reply): ?Contact
    {
        if ($reply->from !== null) {
            $e164 = Phone::toE164('+'.$reply->from, strtoupper((string) ($workspace->country ?: 'CO')));
            $contact = $e164 !== null ? PhoneContact::find($workspace, $e164) : null;
            if ($contact !== null) {
                return $contact;
            }
        }

        return $reply->userId !== null ? $this->appContacts->find($workspace, null, $reply->userId) : null;
    }
}
