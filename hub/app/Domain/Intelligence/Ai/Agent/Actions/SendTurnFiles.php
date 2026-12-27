<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\SentFiles;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\SendableFile;
use App\Domain\Knowledge\Support\SendableFiles;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Email\Mailbox\MailDraft;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use InvalidArgumentException;

/**
 * Los archivos que el agente eligió en un turno (0.87.0, `Tools\SendFileTools`): salen después de la respuesta, uno por mensaje,
 * con su nombre, y en el chat quedan como de la IA. En un canal que no recibe archivos sale el enlace (`SendableFiles::text`).
 *
 * La lista vive en `validation.files` y se guarda antes de que salga el texto. Por eso lo que falte se puede mandar después: si el
 * proceso se cayó a mitad (`InterruptedTurns`) o si la respuesta esperaba a una persona (`ResolveAgentReview`).
 *
 * - Justo antes de salir se vuelve a mirar la marca: el que quitaron, borraron o apagaron mientras tanto no sale (`skipped`), y el
 *   que reemplazaron sale en su última versión.
 * - La clave de idempotencia es del mensaje del cliente y del archivo: ni un trabajo repetido ni otro turno para el mismo mensaje
 *   lo mandan dos veces. Tampoco sale el que ya le llegó desde que empezó el turno (alguien lo mandó con «@» mientras esperaba).
 */
final class SendTurnFiles
{
    public function __construct(
        private readonly MessageDispatcher $dispatcher,
        private readonly DriverRegistry $drivers,
        private readonly SendInboxMessage $team,
    ) {}

    /**
     * @param  string|null  $agent  qué agente escribe, si el negocio tiene varios (0.23.0)
     * @param  string|null  $person  quien aprobó la respuesta (0.22.0): el archivo sale como ella, igual que el texto
     */
    public function handle(AgentTurn $turn, Conversation $conversation, ?string $agent = null, ?string $person = null): void
    {
        $files = self::of($turn);
        $account = $files !== [] && $conversation->contact_id !== null ? ChannelAccount::query()->find($conversation->channel_account_id) : null;
        if ($account === null || ! in_array('pending', array_column($files, 'status'), true)) {
            return;
        }
        $agent ??= $turn->ai_agent_id !== null ? AgentProfile::query()->whereKey($turn->ai_agent_id)->value('key') : null;
        $arrived = SentFiles::since($conversation, $turn->created_at ?? now());
        foreach ($files as $i => $chosen) {
            if ($chosen['status'] !== 'pending') {
                continue;
            }
            $file = SendableFiles::find($conversation->workspace_id, $chosen['source']);
            if ($file === null) {
                $files[$i]['status'] = 'skipped';

                continue;
            }
            $key = 'agent:'.($turn->inbound_message_id ?? $turn->id).':file:'.PrefixedId::decode(KnowledgeSource::ID_PREFIX, $file->id);
            $sent = SentFiles::times($arrived, $file) > 0 || ($person !== null
                ? $this->sendAs($person, $conversation, $account, $file, 'review-'.$turn->id.'-'.$file->id)
                : $this->send($conversation, $account, $file, $key, is_string($agent) ? $agent : null));
            if (! $sent) {
                // Lo que frenó a este frena a los demás (se cerró la ventana, bloquearon a la persona).
                $files[$i]['status'] = 'failed';
                break;
            }
            $files[$i]['status'] = 'sent';
        }
        $turn->forceFill(['validation' => [...(array) $turn->validation, 'files' => $files]])->save();
    }

    /**
     * Los mismos archivos dentro del correo que los nombra (0.96.0): uno por mensaje serían varios correos seguidos. Los que no caben van con su
     * enlace al final del texto. No anota nada: eso lo hace `enclosed`, si el correo salió.
     *
     * @return array{text: string, files: list<array{path: string, name: string, mime: string}>, chosen: list<array{n: int, file: SendableFile, path: string|null}>, skipped: list<int>}
     */
    public function enclose(AgentTurn $turn, Conversation $conversation, string $text): array
    {
        $out = ['text' => $text, 'files' => [], 'chosen' => [], 'skipped' => []];
        $arrived = SentFiles::since($conversation, $turn->created_at ?? now());
        $bytes = 0;
        foreach (self::of($turn) as $n => $chosen) {
            if ($chosen['status'] !== 'pending') {
                continue;
            }
            $file = SendableFiles::find($conversation->workspace_id, $chosen['source']);
            if ($file === null || SentFiles::times($arrived, $file) > 0) {
                $out['skipped'][] = $n;

                continue;
            }
            $fits = count($out['files']) < MailDraft::MAX_FILES && $bytes + $file->size <= MailDraft::MAX_BYTES;
            $path = $fits ? InboxMedia::fromLibrary($file) : null;
            if ($path !== null) {
                $bytes += $file->size;
                $out['files'][] = ['path' => $path, 'name' => $file->name, 'mime' => $file->mime];
            } else {
                $out['text'] = rtrim($out['text'])."\n\n".SendableFiles::text($file);
            }
            $out['chosen'][] = ['n' => $n, 'file' => $file, 'path' => $path];
        }

        return $out;
    }

    /**
     * El correo salió con ellos: quedan en su mensaje para abrirlos, y el turno sabe que ya van.
     *
     * @param  array{chosen: list<array{n: int, file: SendableFile, path: string|null}>, skipped: list<int>, ...}  $enclosed
     */
    public function enclosed(AgentTurn $turn, Conversation $conversation, string $messageId, array $enclosed): void
    {
        $files = self::of($turn);
        foreach ($enclosed['skipped'] as $n) {
            $files[$n]['status'] = 'skipped';
        }
        $known = MessageAttachment::query()->where('message_id', $messageId)->exists();
        foreach ($enclosed['chosen'] as $one) {
            $files[$one['n']]['status'] = 'sent';
            if ($one['path'] !== null && ! $known) {
                MessageAttachment::query()->create(['workspace_id' => $conversation->workspace_id, 'message_id' => $messageId, 'kind' => $one['file']->kind, 'mime' => $one['file']->mime,
                    'size' => $one['file']->size, 'disk_path' => $one['path'], 'name' => $one['file']->name, 'created_at' => now()]);
            }
        }
        $turn->forceFill(['validation' => [...(array) $turn->validation, 'files' => $files]])->save();
        $marks = array_map(fn (array $one): array => SentFiles::mark($one['file']), $enclosed['chosen']);
        $event = $marks !== [] ? ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')
            ->where('message_id', PrefixedId::encode(Message::ID_PREFIX, $messageId))->first() : null;
        $event?->forceFill(['data' => [...(array) $event->data, 'file' => $marks[0], 'files' => array_slice($marks, 1)]])->save();
    }

    /**
     * Los archivos de un turno.
     *
     * @return list<array{source: string, name: string, status: string}>
     */
    public static function of(AgentTurn $turn): array
    {
        $files = ((array) $turn->validation)['files'] ?? null;

        return array_values(array_map(fn (array $f): array => ['source' => (string) $f['source'], 'name' => (string) ($f['name'] ?? ''), 'status' => (string) ($f['status'] ?? 'pending')],
            array_filter(is_array($files) ? $files : [], fn (mixed $f): bool => is_array($f) && is_string($f['source'] ?? null))));
    }

    /**
     * Los que van a salir con una respuesta que todavía mira una persona (una sugerencia o una revisión), como están ahora: uno que
     * ya no se puede mandar no se ofrece.
     *
     * @return list<array{id: string, name: string}>
     */
    public static function shown(AgentTurn $turn): array
    {
        $files = array_map(fn (array $f): ?SendableFile => $f['status'] === 'pending' ? SendableFiles::find($turn->workspace_id, $f['source']) : null, self::of($turn));

        return array_values(array_map(fn (SendableFile $f): array => ['id' => $f->id, 'name' => $f->name], array_filter($files)));
    }

    /** Quien aprobó la respuesta manda también el archivo: con su nombre, y con el plazo que le da el canal a una persona. */
    private function sendAs(string $person, Conversation $conversation, ChannelAccount $account, SendableFile $file, string $clientId): bool
    {
        $upload = $this->drivers->capabilitiesOf($account)->sends($file->kind) ? InboxMedia::stageLibraryFile($conversation->id, $file) : null;
        try {
            $result = $this->team->handle($conversation, ['client_id' => $clientId, 'keep_ai' => true] + ($upload !== null
                ? ['type' => 'media', 'upload_id' => $upload['id']] : ['type' => 'text', 'text' => SendableFiles::text($file)]), $person);
        } catch (InvalidArgumentException) {
            return false;
        }

        return in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true);
    }

    private function send(Conversation $conversation, ChannelAccount $account, SendableFile $file, string $key, ?string $agent): bool
    {
        $id = Message::query()->where('idempotency_key', $key)->value('id');
        $path = null;
        if (! is_string($id)) {
            [$context, $path] = $this->content($account, $file);
            $result = $this->dispatcher->dispatch(new OutboundMessage(
                $conversation->workspace_id, $conversation->contact_id, $account->channel, MessageKind::Service, 'inbox',
                sourceId: $conversation->id, context: $context, idempotencyKey: $key, channelAccountId: $account->id,
            ));
            $id = $result->messageId;
            if (! $result->sent() || $id === null) {
                return false;
            }
        }
        $this->note($conversation, $id, $file, $path, $agent);

        return true;
    }

    /**
     * El archivo si el canal lo recibe (el proveedor lo baja de una dirección https); si no, su nombre y el enlace.
     *
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private function content(ChannelAccount $account, SendableFile $file): array
    {
        $caps = $this->drivers->capabilitiesOf($account);
        $path = $caps->sends($file->kind) ? InboxMedia::fromLibrary($file) : null;
        $url = $path !== null ? InboxMedia::publicUrl($path, $file->name) : '';
        if ($path === null || ! str_starts_with($url, 'https://')) {
            return [['text' => SendableFiles::text($file)], null];
        }

        // Un documento ya muestra su nombre; una foto lo lleva de pie, donde el canal tiene pie de foto.
        return [['text' => $file->kind === 'image' && $caps->maxCaption !== 0 ? $file->label : '', 'media' => ['type' => $file->kind, 'url' => $url, 'filename' => $file->name]], $path];
    }

    /** El mensaje queda en el chat como de la IA, con el archivo para abrirlo. Repetirlo no cambia nada: un proceso caído pudo dejarlo a mitad. */
    private function note(Conversation $conversation, string $messageId, SendableFile $file, ?string $path, ?string $agent): void
    {
        Message::query()->whereKey($messageId)->update(['conversation_id' => $conversation->id]);
        $message = Message::query()->findOrFail($messageId);
        $payload = (array) $message->payload;
        if ($agent !== null && ! isset($payload['ai_agent'])) {
            $message->forceFill(['payload' => [...$payload, 'ai_agent' => $agent]])->save();
        }
        if (is_array($payload['media'] ?? null) && ! MessageAttachment::query()->where('message_id', $messageId)->exists() && ($path ??= InboxMedia::fromLibrary($file)) !== null) {
            MessageAttachment::query()->create(['workspace_id' => $conversation->workspace_id, 'message_id' => $messageId, 'kind' => $file->kind, 'mime' => $file->mime,
                'size' => $file->size, 'disk_path' => $path, 'caption' => ($payload['text'] ?? '') !== '' ? (string) $payload['text'] : null, 'created_at' => now()]);
        }
        if (ConversationEvent::query()->where('conversation_id', $conversation->id)->where('message_id', $message->publicId())->exists()) {
            return;
        }
        $conversation->forceFill(['last_outbound_at' => now(), 'last_message_at' => now()])->save();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', 'ai', ['message' => $message->publicId(), 'type' => 'media', 'file' => SentFiles::mark($file)]);
        Undelivered::check($messageId);
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
    }
}
