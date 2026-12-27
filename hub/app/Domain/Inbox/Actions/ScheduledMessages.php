<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ScheduledInboxMessage;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\LaterRefused;
use App\Domain\Inbox\Support\LaterTimes;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Email\Mailbox\MailDraft;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * «Enviar más tarde» (0.32.0, revisión de módulos C7, modulos.md M11): el mensaje queda cifrado y sale solo a su hora por
 * `SendInboxMessage`, como si quien lo programó lo enviara en ese momento (autor, pausa de la IA salvo `keep_ai`).
 *
 * - **Ventana de 24 h:** un texto o un archivo solo se programa si a esa hora la ventana seguirá abierta
 *   (`ConversationWindow::state` con la hora del envío; un WhatsApp no oficial y el chat de la web no tienen ventana; en
 *   Messenger una persona tiene 7 días); si no, `LaterRefused` (`window`) con el motivo en palabras y, en WhatsApp, la
 *   oferta de programar una plantilla aprobada, que sale aunque la ventana esté cerrada.
 * - **Horario legal:** un mensaje de servicio sale a su hora; una plantilla de marketing la aplaza `SendPolicy` (el
 *   despachador responde `deferred` y el mensaje espera hasta esa hora, sin crear nada).
 * - **Nunca dos veces:** el comando (`igr:inbox:later`, cada minuto) y «Enviar ahora» toman el mensaje con un `UPDATE`
 *   condicionado (`scheduled` → `sending` con un alquiler de `LEASE_MINUTES`) y la clave del despachador es siempre
 *   `inbox:{conversación}:sched-{id}`: si el proceso muere a mitad, el siguiente intento recibe `duplicate` y lo da por
 *   enviado. `MAX_ATTEMPTS` intentos.
 * - **Si el cliente escribe antes** (`cancel_on_reply`, 0.84.0, desde `OnInboundMessage`): no sale y la historia del chat lo dice.
 * - **Un texto largo** sale en varios mensajes, 5 como mucho (0.85.0, `SendTextParts`): lo que no cabe no se programa. Si salió una
 *   parte y lo demás quedó para después, lo programado pasa a ser lo que falta (`payload.part`, con su propia clave).
 * - **Con una respuesta rápida** (0.88.0, `payload.quick_reply_id`): lo que dice «Y además» se hace cuando el mensaje sale
 *   (`RunQuickReplySteps::afterSend`); si algo de eso ya no se puede, quien lo programó recibe el aviso con lo que faltó.
 * - Si no sale (negado, la plantilla o el archivo ya no están), queda `failed` con el motivo y quien lo programó recibe
 *   el aviso `conversation.scheduled_failed`; si salió una parte, dice qué texto faltó.
 */
final class ScheduledMessages
{
    /** Con esto empieza el `client_id` con el que sale: `sched-{id}`. */
    public const KEY_PREFIX = 'sched-';

    public const MAX_PER_CHAT = 10;

    public const LEASE_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly SendInboxMessage $send,
        private readonly SendTextParts $parts,
        private readonly DriverRegistry $drivers,
        private readonly RecordAuditLog $audit,
        private readonly RunQuickReplySteps $steps,
    ) {}

    /**
     * @param  array<string, mixed>  $input  type (text|media|template), text, upload_id, template_id, variables, keep_ai, cancel_on_reply, quick_reply_id
     */
    public function schedule(Workspace $workspace, Conversation $conversation, string $userId, CarbonImmutable $at, array $input): ScheduledInboxMessage
    {
        $type = (string) ($input['type'] ?? 'text');
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $channel = $account->channel ?? Channel::WhatsApp;
        $pending = ScheduledInboxMessage::query()->where('conversation_id', $conversation->id)->whereIn('status', ['scheduled', 'sending'])->count();
        if ($pending >= self::MAX_PER_CHAT) {
            throw new LaterRefused('limit', __('Este chat ya tiene :count mensajes programados: cancela o envía uno antes.', ['count' => self::MAX_PER_CHAT]));
        }
        $text = trim((string) ($input['text'] ?? ''));
        $payload = [];
        if ($type === 'template') {
            if ($channel !== Channel::WhatsApp) {
                throw new LaterRefused('invalid', __('Las plantillas solo existen en WhatsApp.'));
            }
            $id = PrefixedId::decode(Template::ID_PREFIX, (string) ($input['template_id'] ?? ''));
            if ($id === null || ! Template::query()->where('channel', 'whatsapp')->whereKey($id)->exists()) {
                throw new LaterRefused('invalid', __('Elige una plantilla de WhatsApp.'));
            }
            $vars = [];
            foreach ((array) ($input['variables'] ?? []) as $k => $v) {
                $vars[mb_substr((string) $k, 0, 32)] = mb_substr(str_replace(["\r", "\n"], ' ', (string) $v), 0, 500);
            }
            $payload = ['template_id' => (string) $input['template_id'], 'variables' => $vars];
        } elseif ($type === 'text' || $type === 'media') {
            $this->checkWindow($workspace, $conversation, $account, $channel, $at);
            if ($type === 'media') {
                $upload = InboxMedia::pending($conversation->workspace_id, $conversation->id, (string) ($input['upload_id'] ?? ''));
                if ($upload === null) {
                    throw new LaterRefused('invalid', __('El archivo ya no está: vuelve a adjuntarlo.'));
                }
                if ($account === null || ! $this->drivers->capabilitiesOf($account)->sends($upload['kind'])) {
                    throw new LaterRefused('invalid', __('Este canal no permite enviar ese tipo de archivo.'));
                }
                $payload['upload'] = $upload;
            } elseif ($text === '') {
                throw new LaterRefused('invalid', __('Escribe el mensaje.'));
            }
            if ($account?->isMailbox() === true) {
                // Un correo (0.96.0): los demás archivos y su copia.
                try {
                    $draft = MailDraft::of($conversation, $input, $text);
                } catch (InvalidArgumentException $e) {
                    throw new LaterRefused('invalid', $e->getMessage());
                }
                $payload += array_filter(['uploads' => array_values(array_filter($draft->files, fn (array $f): bool => $f['id'] !== ($payload['upload']['id'] ?? null))), 'cc' => $draft->cc], fn (array $v): bool => $v !== []);
            }
            $this->checkLength($account, $text, $payload);
            $payload['text'] = $text;
        } else {
            throw new LaterRefused('invalid', __('Tipo de envío desconocido.'));
        }
        if (is_string($input['quick_reply_id'] ?? null)) {
            $payload['quick_reply_id'] = $input['quick_reply_id'];
        }

        $scheduled = ScheduledInboxMessage::query()->create([
            'workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'user_id' => $userId,
            'send_at' => $at, 'type' => $type, 'payload' => $payload, 'keep_ai' => (bool) ($input['keep_ai'] ?? false),
            'cancel_on_reply' => (bool) ($input['cancel_on_reply'] ?? false), 'status' => 'scheduled',
        ]);
        foreach (self::uploads($payload) as $one) {
            // El archivo ya no espera en el editor: queda con el mensaje programado.
            InboxMedia::forget($conversation->workspace_id, $conversation->id, (string) ($one['id'] ?? ''));
        }
        ConversationEvent::record($workspace->id, $conversation->id, 'scheduled', $userId, ['id' => $scheduled->publicId(), 'at' => $at->toIso8601String(), 'type' => $type]);
        $this->audit->handle('inbox.message_scheduled', $scheduled, ['conversation' => $conversation->publicId(), 'type' => $type, 'at' => $at->toIso8601String()], $workspace->id, null, $userId);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'scheduled', $conversation->assignee_id));

        return $scheduled;
    }

    /**
     * «Editar» (0.78.0): cambia el texto, la hora y si se cancela cuando el cliente escribe antes, sin volverlo a escribir. Sigue
     * saliendo a nombre de quien lo programó. Con la fila tomada: si el comando ya lo está enviando, no se toca.
     */
    public function edit(Workspace $workspace, Conversation $conversation, ScheduledInboxMessage $scheduled, string $userId, ?CarbonImmutable $at, ?string $text, ?bool $cancelOnReply = null): ScheduledInboxMessage
    {
        $fresh = DB::transaction(function () use ($workspace, $conversation, $scheduled, $at, $text, $cancelOnReply): ScheduledInboxMessage {
            $row = ScheduledInboxMessage::query()->whereKey($scheduled->id)->lockForUpdate()->first();
            if ($row === null || $row->status !== 'scheduled') {
                throw new LaterRefused('gone', __('Ese mensaje ya salió o se está enviando.'), 409);
            }
            $account = ChannelAccount::query()->find($conversation->channel_account_id);
            if ($at !== null && $row->type !== 'template') {
                $this->checkWindow($workspace, $conversation, $account, $account->channel ?? Channel::WhatsApp, $at);
            }
            if ($text !== null && $row->type !== 'template') {
                $text = trim($text);
                if ($text === '' && $row->type === 'text') {
                    throw new LaterRefused('invalid', __('Escribe el mensaje.'));
                }
                $this->checkLength($account, $text, (array) $row->payload);
                $row->payload = [...(array) $row->payload, 'text' => $text];
            }
            if ($at !== null) {
                // Una hora nueva: lo que se había corrido por el horario legal ya no aplica.
                $row->forceFill(['send_at' => $at, 'reason' => null]);
            }
            if ($cancelOnReply !== null) {
                $row->cancel_on_reply = $cancelOnReply;
            }
            $row->save();

            return $row;
        });
        $this->audit->handle('inbox.message_rescheduled', $fresh, ['conversation' => $conversation->publicId(), 'at' => $fresh->send_at->toIso8601String(), 'text' => $text !== null], $workspace->id, null, $userId);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'scheduled', $conversation->assignee_id));

        return $fresh;
    }

    public function cancel(Workspace $workspace, ScheduledInboxMessage $scheduled, string $userId): void
    {
        $done = ScheduledInboxMessage::query()->whereKey($scheduled->id)->where('status', 'scheduled')
            ->update(['status' => 'cancelled', 'cancelled_at' => now(), 'updated_at' => now()]);
        if ($done === 0) {
            throw new LaterRefused('gone', __('Ese mensaje ya salió o se está enviando.'), 409);
        }
        self::discardFile($scheduled);
        $this->audit->handle('inbox.message_unscheduled', $scheduled, ['conversation_id' => $scheduled->conversation_id], $workspace->id, null, $userId);
        $conversation = Conversation::query()->find($scheduled->conversation_id);
        if ($conversation !== null) {
            event(new InboxUpdated($workspace->id, $conversation->publicId(), 'scheduled', $conversation->assignee_id));
        }
    }

    /**
     * El cliente escribió antes de la hora: los que así se pidieron no salen. El que el comando ya tomó, sí. Devuelve cuántos.
     */
    public static function cancelOnReply(Conversation $conversation): int
    {
        $done = 0;
        foreach (ScheduledInboxMessage::query()->where('conversation_id', $conversation->id)->where('status', 'scheduled')->where('cancel_on_reply', true)->get() as $row) {
            $mine = ScheduledInboxMessage::query()->whereKey($row->id)->where('status', 'scheduled')
                ->update(['status' => 'cancelled', 'reason' => 'replied', 'cancelled_at' => now(), 'updated_at' => now()]);
            if ($mine === 0) {
                continue;
            }
            self::discardFile($row);
            ConversationEvent::record($row->workspace_id, $conversation->id, 'scheduled_cancelled', 'system', ['id' => $row->publicId(), 'user' => PrefixedId::encode(User::ID_PREFIX, $row->user_id)]);
            $done++;
        }

        return $done;
    }

    /**
     * «Enviar ahora»: lo toma como el comando (si el comando ya lo tomó, `gone`) y lo manda.
     *
     * @return array{status: string, message_id: string|null, until: string|null, reason: string|null}
     */
    public function sendNow(Workspace $workspace, ScheduledInboxMessage $scheduled): array
    {
        if (! $this->claim($scheduled->id, false)) {
            throw new LaterRefused('gone', __('Ese mensaje ya salió o se está enviando.'), 409);
        }

        return $this->deliver($workspace, $scheduled->id);
    }

    /**
     * Toma el mensaje para enviarlo: `scheduled` (y ya es la hora, si `due`) o `sending` con el alquiler vencido.
     */
    public function claim(string $id, bool $due = true): bool
    {
        $now = now();

        return DB::table('inbox_scheduled_messages')->where('id', $id)
            ->where(function ($q) use ($now, $due): void {
                $q->where(fn ($q) => $q->where('status', 'scheduled')->when($due, fn ($q) => $q->where('send_at', '<=', $now)))
                    ->orWhere(fn ($q) => $q->where('status', 'sending')->where('locked_until', '<', $now));
            })
            ->update(['status' => 'sending', 'locked_until' => $now->copy()->addMinutes(self::LEASE_MINUTES), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => $now]) === 1;
    }

    /**
     * Manda uno ya tomado (`claim`). Corre con el espacio de trabajo activo.
     *
     * @return array{status: string, message_id: string|null, until: string|null, reason: string|null}
     */
    public function deliver(Workspace $workspace, string $id): array
    {
        $scheduled = ScheduledInboxMessage::query()->find($id);
        if ($scheduled === null || $scheduled->status !== 'sending') {
            return ['status' => 'gone', 'message_id' => null, 'until' => null, 'reason' => null];
        }
        $conversation = Conversation::query()->find($scheduled->conversation_id);
        if ($conversation === null) {
            $scheduled->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'locked_until' => null, 'reason' => 'chat_gone'])->save();

            return ['status' => 'cancelled', 'message_id' => null, 'until' => null, 'reason' => 'chat_gone'];
        }
        if ($scheduled->attempts > self::MAX_ATTEMPTS) {
            return $this->fail($workspace, $conversation, $scheduled, 'too_many_attempts', __('No se pudo enviar después de varios intentos.'));
        }
        $payload = (array) $scheduled->payload;
        $clientId = self::KEY_PREFIX.$scheduled->id.(isset($payload['part']) ? '-'.$payload['part'] : '');
        $input = ['type' => $scheduled->type, 'client_id' => $clientId, 'keep_ai' => $scheduled->keep_ai];
        if ($scheduled->type === 'template') {
            $input += ['template_id' => $payload['template_id'] ?? null, 'variables' => (array) ($payload['variables'] ?? [])];
        } else {
            $input['text'] = (string) ($payload['text'] ?? '');
            $input['cc'] = $payload['cc'] ?? [];
        }
        if ($scheduled->type === 'media') {
            $uploads = self::uploads($payload);
            // Un reintento después de un envío que sí salió no necesita el archivo: el despachador responde `duplicate`.
            $sent = Message::query()->where('idempotency_key', 'inbox:'.$conversation->id.':'.$clientId)->exists();
            if (! $sent && ($uploads === [] || array_filter($uploads, fn (array $u): bool => ! InboxMedia::restore($conversation->workspace_id, $conversation->id, $u)) !== [])) {
                return $this->fail($workspace, $conversation, $scheduled, 'file_gone', __('El archivo ya no está.'));
            }
            $input['upload_id'] = (string) ($uploads[0]['id'] ?? '');
            $input['files'] = array_column(array_slice($uploads, 1), 'id');
        }

        try {
            $result = $this->send->handle($conversation, $input, $scheduled->user_id);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->fail($workspace, $conversation, $scheduled, 'invalid', $e->getMessage());
        }

        $out = ['status' => $result['status'], 'message_id' => $result['message_id'], 'until' => $result['until'], 'reason' => $result['reason']];
        if (in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true)) {
            $scheduled->forceFill([
                'status' => 'sent', 'sent_at' => now(), 'locked_until' => null, 'reason' => null,
                'message_id' => $result['message_id'] !== null ? PrefixedId::decode(Message::ID_PREFIX, $result['message_id']) : null,
            ])->save();
            event(new InboxUpdated($workspace->id, $conversation->publicId(), 'scheduled', $conversation->assignee_id));
            $this->afterSend($workspace, $conversation, $scheduled, $clientId, $result['status']);

            return $out;
        }
        if ($result['status'] === DispatchResult::DEFERRED && $result['until'] !== null) {
            // Fuera del horario legal (marketing) o un tope del proveedor: espera hasta esa hora con la misma clave.
            if (isset($result['rest'])) {
                // Ya salió una parte: editar o cancelar lo que falta no toca lo que el cliente recibió, ni el archivo.
                $scheduled->forceFill(['type' => 'text', 'payload' => ['text' => $result['rest'], 'part' => (int) ($payload['part'] ?? 1) + 1] + array_intersect_key($payload, ['quick_reply_id' => 0])]);
            }
            $scheduled->forceFill(['status' => 'scheduled', 'send_at' => CarbonImmutable::parse($result['until']), 'locked_until' => null, 'reason' => (string) $result['reason']])->save();
            event(new InboxUpdated($workspace->id, $conversation->publicId(), 'scheduled', $conversation->assignee_id));

            return $out;
        }
        $reason = (string) ($result['reason'] ?? 'denied');
        $this->fail($workspace, $conversation, $scheduled, mb_substr($reason, 0, 64), InboxController::denied($reason, ChannelAccount::query()->find($conversation->channel_account_id)?->channel), $result['rest'] ?? null);

        return $out;
    }

    /** «Y además» de la respuesta rápida (0.88.0): quien lo programó no está mirando, así que lo que faltó le llega en un aviso. */
    private function afterSend(Workspace $workspace, Conversation $conversation, ScheduledInboxMessage $scheduled, string $clientId, string $status): void
    {
        $steps = $this->steps->afterSend($workspace, $conversation, ((array) $scheduled->payload)['quick_reply_id'] ?? null, $clientId, $status, $scheduled->user_id);
        if ($steps === null || $steps['missing'] === []) {
            return;
        }
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.scheduled_failed', group: 'conversations', title: __('Salió tu mensaje programado para :name, pero faltó algo', ['name' => ChatPreview::name($conversation)]),
            body: implode('. ', $steps['missing']).'.', path: 'bandeja/'.$conversation->publicId(),
            dedupe: 'scheduled:'.$scheduled->id.':steps', subjectType: 'conversation', subjectId: $conversation->id,
            userIds: [$scheduled->user_id], contactId: $conversation->contact_id,
        ));
    }

    /** El motivo de un mensaje que no salió, en palabras (lo que guarda `payload.error`). */
    public static function failure(ScheduledInboxMessage $scheduled): ?string
    {
        $error = ((array) $scheduled->payload)['error'] ?? null;

        return is_string($error) && $error !== '' ? $error : null;
    }

    /**
     * @param  string|null  $rest  el texto que faltó, si ya salió una parte (0.85.0)
     * @return array{status: string, message_id: null, until: null, reason: string}
     */
    private function fail(Workspace $workspace, Conversation $conversation, ScheduledInboxMessage $scheduled, string $reason, string $words, ?string $rest = null): array
    {
        if ($rest !== null) {
            $words .= ' '.__('Faltó: «:text»', ['text' => Str::limit($rest, 200, '…')]);
        }
        $scheduled->forceFill([
            'status' => 'failed', 'locked_until' => null, 'reason' => $reason,
            'payload' => [...(array) $scheduled->payload, 'error' => mb_substr($words, 0, 500)],
        ])->save();
        if ($rest === null) {
            self::discardFile($scheduled); // si salió una parte, el archivo ya es de su mensaje
        }
        ConversationEvent::record($workspace->id, $conversation->id, 'scheduled_failed', 'system', ['id' => $scheduled->publicId(), 'reason' => $reason]);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'scheduled', $conversation->assignee_id));
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.scheduled_failed', group: 'conversations',
            title: __($rest === null ? 'No salió tu mensaje programado para :name' : 'Salió solo una parte de tu mensaje programado para :name', ['name' => ChatPreview::name($conversation)]),
            body: $words, path: 'bandeja/'.$conversation->publicId(),
            dedupe: 'scheduled:'.$scheduled->id.':failed', subjectType: 'conversation', subjectId: $conversation->id,
            userIds: [$scheduled->user_id], contactId: $conversation->contact_id,
        ));

        return ['status' => 'failed', 'message_id' => null, 'until' => null, 'reason' => $reason];
    }

    /**
     * Lo mismo que deja enviar el editor (0.85.0).
     *
     * @param  array<string, mixed>  $payload
     */
    private function checkLength(?ChannelAccount $account, string $text, array $payload): void
    {
        $file = is_array($payload['upload'] ?? null) ? (string) ($payload['upload']['kind'] ?? 'document') : null;
        $long = $this->parts->tooLong($account, $text, $file);
        if ($long !== null) {
            throw new LaterRefused('invalid', $long);
        }
    }

    private function checkWindow(Workspace $workspace, Conversation $conversation, ?ChannelAccount $account, Channel $channel, CarbonImmutable $at): void
    {
        $state = ConversationWindow::state($channel, $conversation->window_expires_at, $conversation->last_inbound_at, $at, $account?->isUnofficial() ?? false);
        if ($state !== ConversationWindow::CLOSED) {
            return;
        }
        $closes = $conversation->window_expires_at !== null && $conversation->window_expires_at->isFuture()
            ? LaterTimes::words($workspace, CarbonImmutable::parse($conversation->window_expires_at))
            : null;
        if ($channel === Channel::WhatsApp) {
            throw new LaterRefused('window', $closes !== null
                ? __('A esa hora ya habrán pasado 24 horas desde el último mensaje del cliente (la ventana cierra el :closes): WhatsApp solo deja enviar una plantilla aprobada. Elige una hora antes o programa una plantilla.', ['closes' => $closes])
                : __('Pasaron más de 24 horas desde el último mensaje del cliente: WhatsApp solo deja enviar una plantilla aprobada. Programa una plantilla.'), 422, true);
        }
        $name = $channel === Channel::Instagram ? 'Instagram' : 'Messenger';
        throw new LaterRefused('window', $closes !== null
            ? __('A esa hora ya habrá pasado el tiempo para responder por :channel (cierra el :closes): elige una hora antes.', ['channel' => $name, 'closes' => $closes])
            : __('Ya pasó el tiempo para responder por :channel: hay que esperar a que el cliente vuelva a escribir.', ['channel' => $name]));
    }

    /**
     * Borra los mensajes programados de esos chats y sus archivos (privacidad: `DeleteContactData`). Sin el espacio de
     * trabajo activo: lee las filas directo.
     *
     * @param  list<string>  $conversationIds
     */
    public static function purge(string $workspaceId, array $conversationIds): int
    {
        $rows = DB::table('inbox_scheduled_messages')->where('workspace_id', $workspaceId)->whereIn('conversation_id', $conversationIds)->get(['id', 'payload']);
        foreach ($rows as $row) {
            try {
                $payload = json_decode(Crypt::decryptString((string) $row->payload), true);
            } catch (Throwable) {
                $payload = null;
            }
            self::deleteFiles($workspaceId, is_array($payload) ? $payload : []);
        }

        return DB::table('inbox_scheduled_messages')->where('workspace_id', $workspaceId)->whereIn('conversation_id', $conversationIds)->delete();
    }

    /** El archivo de un mensaje que ya no va a salir se borra (solo los que el equipo subió para enviar). */
    private static function discardFile(ScheduledInboxMessage $scheduled): void
    {
        self::deleteFiles($scheduled->workspace_id, (array) $scheduled->payload);
    }

    /** @param array<array-key, mixed> $payload */
    private static function deleteFiles(string $workspaceId, array $payload): void
    {
        foreach (self::uploads($payload) as $file) {
            if (is_string($file['path'] ?? null) && str_starts_with($file['path'], 'inbox/'.$workspaceId.'/out/')) {
                Storage::disk(InboxMedia::DISK)->delete($file['path']);
            }
        }
    }

    /**
     * El archivo de siempre y, en un correo, los demás.
     *
     * @param  array<array-key, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public static function uploads(array $payload): array
    {
        return array_values(array_filter([$payload['upload'] ?? null, ...(is_array($payload['uploads'] ?? null) ? $payload['uploads'] : [])], 'is_array'));
    }
}
