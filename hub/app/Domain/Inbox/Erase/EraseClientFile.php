<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Erase;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Intelligence\Ai\Agent\Actions\ResolveAgentReview;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewConflict;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * «Borrar este archivo» (0.88.0, docs/diseno/equipo-en-orden.md §8.2): una cédula, una tarjeta o una foto que el cliente mandó y que el
 * negocio no debe guardar. Lo quita del disco, del mensaje (con lo que la IA oyó o vio en él) y de donde la IA lo copió (`FileTraces`), y
 * deja la constancia de quién lo borró, cuándo y por qué (`ErasedFile`), sin el contenido. No se recupera.
 *
 * Todo o nada: el mensaje y su adjunto quedan bloqueados mientras tanto y el archivo se borra del disco de último. Si algo falla, sigue como
 * estaba y se dice. Lo que se estaba bajando, transcribiendo o mirando en ese momento no vuelve a guardarse (`ErasedFile::gone`).
 */
final class EraseClientFile
{
    /** En la historia del chat (`ConversationEvent`). */
    public const EVENT = 'file_erased';

    /** De cuántos mensajes del chat se mira si el cliente ya había dicho lo mismo por aparte. */
    private const KEPT = 500;

    public function __construct(private readonly FileTraces $traces, private readonly ResolveAgentReview $review, private readonly RecordAuditLog $audit) {}

    /** ¿Trae un archivo del cliente que siga guardado (o por bajar)? */
    public static function erasable(Message $message): bool
    {
        $payload = (array) $message->payload;

        return $message->direction === 'in' && ! ErasedFile::gone($payload)
            && (is_array($payload['media'] ?? null) || MessageAttachment::query()->where('message_id', $message->id)->exists());
    }

    /**
     * Lo que se sabe antes de borrarlo: qué es, si es el comprobante de un pago (`ReceiptInReview`) y lo que el cliente escribió junto a él.
     *
     * @return array{what: string, state: 'free'|'check'|'hold', state_text: string|null, text: string|null, text_too: bool}
     *
     * @throws FileNotErased
     */
    public function preview(Workspace $workspace, Conversation $chat, Message $message): array
    {
        if (! self::erasable($message)) {
            throw self::gone();
        }
        $payload = (array) $message->payload;
        $receipt = ReceiptInReview::of($message, $chat, $workspace);
        $text = self::written($payload);

        return ['what' => ErasedFile::kind($payload), 'state' => $receipt['state'], 'state_text' => $receipt['text'], 'text' => $text !== null ? mb_substr($text, 0, 300) : null,
            // Si junto a la foto escribió un número largo, casi siempre es el mismo del documento.
            'text_too' => $text !== null && preg_match('/\d(?:[ .\-]?\d){5,}/', $text) === 1];
    }

    /**
     * @param  bool  $text  también lo que escribió junto al archivo
     * @param  bool  $reviewed  la persona dice que ya revisó ese pago
     *
     * @throws FileNotErased
     */
    public function handle(Workspace $workspace, Conversation $chat, Message $message, string $userId, string $reason, ?string $note = null, bool $text = false, bool $reviewed = false): Message
    {
        self::allowed($workspace, $chat, $message, $reviewed);
        $this->withdraw($chat, self::words($message, $chat, $text), $userId);
        $message = DB::transaction(function () use ($workspace, $chat, $message, $userId, $reason, $note, $text, $reviewed): Message {
            $row = Message::query()->whereKey($message->id)->where('conversation_id', $chat->id)->lockForUpdate()->first() ?? throw self::gone();
            self::allowed($workspace, $chat, $row, $reviewed);
            $files = MessageAttachment::query()->where('message_id', $row->id)->lockForUpdate()->get();
            $this->traces->forget($workspace, $chat, $row, self::words($row, $chat, $text));
            $payload = (array) $row->payload;
            $kind = ErasedFile::kind($payload);
            $written = $text && self::written($payload) !== null;
            if (is_array($payload['mail'] ?? null)) { // los nombres de sus archivos (0.96.0) y, si se borra lo que escribió, lo que citaba
                $payload['mail'] = array_diff_key($payload['mail'], array_flip(['files', ...($written ? ['previous', 'signature'] : [])]));
            }
            $row->forceFill(['payload' => array_diff_key($payload, array_flip(['media', 'media_problem', 'transcript', 'vision', ...($written ? ['text'] : [])])) + ['erased' => array_filter([
                'what' => $kind, 'reason' => $reason, 'note' => $reason === 'other' && $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, ErasedFile::NOTE_MAX) : null,
                'by' => $userId, 'at' => now()->toIso8601String(), 'text' => $written ? true : null,
            ], fn (mixed $v): bool => $v !== null)]])->save();
            // Para quien ya tiene ese mensaje en la pantalla, aunque sea de más arriba: sin la nota, que solo está en el mensaje.
            ConversationEvent::record($workspace->id, $chat->id, self::EVENT, $userId, ['message' => $row->publicId(), 'what' => $kind, 'reason' => $reason]);
            $this->audit->handle('inbox.file_erased', $chat, ['file' => $kind, 'reason' => $reason], $workspace->id, null, $userId);
            MessageAttachment::query()->whereKey($files->modelKeys())->delete();
            // El correo como venía también lo traía adentro (0.96.0).
            InboundEmail::query()->where('message_id', $row->id)->update(['content' => null]);
            self::fromDisk($files);

            return $row;
        }, 3);
        event(new InboxUpdated($chat->workspace_id, $chat->publicId(), 'edited', $chat->assignee_id));
        $this->tell($workspace, $chat, $message, $userId);

        return $message;
    }

    /** @throws FileNotErased */
    private static function allowed(Workspace $workspace, Conversation $chat, Message $message, bool $reviewed): void
    {
        if (! self::erasable($message)) {
            throw self::gone();
        }
        $receipt = ReceiptInReview::of($message, $chat, $workspace);
        if ($receipt['state'] === ReceiptInReview::HOLD || ($receipt['state'] === ReceiptInReview::CHECK && ! $reviewed)) {
            throw new FileNotErased($receipt['state'], (string) $receipt['text']);
        }
    }

    /**
     * Lo que decía el archivo, menos lo que el cliente también escribió por aparte o el negocio había dicho antes: eso no salió de él.
     */
    private static function words(Message $message, Conversation $chat, bool $text): FileWords
    {
        $payload = (array) $message->payload;
        $vision = is_array($payload['vision'] ?? null) ? $payload['vision'] : [];
        $receipt = is_array($vision['receipt'] ?? null) ? $vision['receipt'] : [];
        $name = $payload['media']['filename'] ?? null;
        $written = self::written($payload);
        $said = [SharedContent::heard($payload), $vision['description'] ?? null, $receipt['amount'] ?? null, $receipt['reference'] ?? null, $receipt['date'] ?? null,
            is_string($name) ? str_replace(['_', '-'], ' ', pathinfo($name, PATHINFO_FILENAME)) : null, $text ? $written : null];
        $kept = (function () use ($message, $chat, $text, $written): iterable {
            $contact = $chat->contact_id !== null ? Contact::query()->find($chat->contact_id) : null;
            yield trim($contact?->first_name.' '.$contact?->last_name);
            if (! $text && $written !== null) {
                yield $written;
            }
            $others = Message::query()->where('conversation_id', $chat->id)->where('id', '!=', $message->id)
                ->where(fn ($q) => $q->where('direction', 'in')->orWhere('created_at', '<', $message->created_at))->orderByDesc('id')->limit(self::KEPT)->get(['id', 'payload']);
            foreach ($others as $other) {
                yield SharedContent::describe((array) $other->payload);
            }
        })();

        return FileWords::of(array_values(array_filter($said, fn (mixed $v): bool => is_string($v) && trim($v) !== '')), $kept);
    }

    /** @param array<string, mixed> $payload */
    private static function written(array $payload): ?string
    {
        $text = $payload['text'] ?? null;

        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }

    /** Una respuesta de la IA que espera aprobación y repite lo del archivo ya no se puede mandar: el chat queda con quien lo borra. */
    private function withdraw(Conversation $chat, FileWords $words, string $userId): void
    {
        $waiting = $words->isEmpty() ? null : ResolveAgentReview::pending($chat);
        if ($waiting === null || ! $words->in((string) $waiting->suggestion)) {
            return;
        }
        try {
            $this->review->discard($chat, $userId);
        } catch (ReviewConflict) {
            // Alguien la resolvió en ese instante.
        }
    }

    /**
     * Del disco, menos lo que también usa otro mensaje. Si no se puede borrar, nada cambia.
     *
     * @param  Collection<int, MessageAttachment>  $files
     */
    private static function fromDisk(Collection $files): void
    {
        $disk = Storage::disk(InboxMedia::DISK);
        foreach ($files as $file) {
            $path = $file->getAttribute('disk_path');
            // Las filas de este mensaje ya se borraron: si queda otra con la misma ruta, es de otro mensaje.
            if (! is_string($path) || $path === '' || MessageAttachment::query()->where('disk_path', $path)->exists()) {
                continue;
            }
            try {
                $disk->delete($path);
                $left = $disk->exists($path);
            } catch (Throwable $e) {
                report($e);
                $left = true;
            }
            if ($left) {
                throw new FileNotErased('disk', (string) __('No se pudo borrar el archivo. No cambió nada: inténtalo de nuevo en un momento.'));
            }
        }
    }

    private static function gone(): FileNotErased
    {
        return new FileNotErased('gone', (string) __('Ese archivo ya no está en el chat.'));
    }

    /** Si lo borró alguien que no administra la bandeja, quienes la administran se enteran: no se puede recuperar. */
    private function tell(Workspace $workspace, Conversation $chat, Message $message, string $userId): void
    {
        $team = AssignConversation::managers($workspace->id);
        $erased = ErasedFile::of((array) $message->payload);
        if ($erased === null || $team === [] || in_array($userId, $team, true)) {
            return;
        }
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.file_erased', group: 'conversations',
            title: (string) __(':name borró :what del chat de :contact', ['name' => (string) User::query()->whereKey($userId)->value('name'), 'what' => ErasedFile::what($erased['what']), 'contact' => ChatPreview::name($chat)]),
            body: (string) __('Motivo: :reason. No se puede recuperar.', ['reason' => ErasedFile::reason($erased['reason'])]),
            path: 'bandeja/'.$chat->publicId(), dedupe: 'message:'.$message->id.':erased', subjectType: 'conversation', subjectId: $chat->id, userIds: $team,
        ));
    }
}
