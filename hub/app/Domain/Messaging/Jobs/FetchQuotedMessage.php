<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Channels\Drivers\ImaginaWhatsDriver;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsClient;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ProviderMessages;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Pregunta a Imagina Whats qué decía el mensaje que alguien citó cuando ese mensaje no pasó por la bandeja (0.79.0): una
 * campaña o un flujo enviado desde Imagina Whats, o algo de antes de conectar el número. Imagina Whats sí lo tiene (el aviso
 * trae su ID) y `GET /messages/{id}` lo devuelve. Queda en `payload.quoted` (cifrado, como el resto del mensaje); vacío
 * significa «ya se preguntó y no está». La API de Meta no deja leer un mensaje por su ID: ahí el chat explica por qué no se ve.
 */
final class FetchQuotedMessage implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 40;

    public function __construct(public string $workspaceIdValue, public string $messageId)
    {
        $this->onQueue('default');
    }

    /** La pide si hace falta: solo Imagina Whats, con una cita que no está en la bandeja y que no se ha preguntado. */
    public static function whenMissing(?ChannelAccount $account, Message $message): void
    {
        $payload = (array) $message->payload;
        $id = $payload['context_id'] ?? null;
        if ($account?->provider !== 'imagina_whats' || ! is_string($id) || ! ctype_digit($id) || array_key_exists('quoted', $payload)
            || ProviderMessages::find($account->id, $id, $message->contact_id, ['id']) !== null
            // Abrir el chat la pide también para los mensajes de antes de esta versión: una vez, no en cada vista.
            || ! Cache::add('igr:quoted:'.$message->id, 1, now()->addMinutes(30))) {
            return;
        }
        self::dispatch($message->workspace_id, $message->id)->afterCommit();
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 180];
    }

    public function handle(): void
    {
        $message = Message::query()->find($this->messageId);
        $account = $message?->channel_account_id !== null ? ChannelAccount::query()->find($message->channel_account_id) : null;
        $id = $message !== null ? ((array) $message->payload)['context_id'] ?? null : null;
        $client = $account !== null ? ImaginaWhatsClient::for($account) : null;
        if ($message === null || $client === null || ! is_string($id)) {
            return;
        }
        try {
            $quoted = ImaginaWhatsDriver::quoted($client->message($id), Contact::query()->find($message->contact_id)?->phone);
        } catch (ImaginaWhatsError $e) {
            if ($e->status !== 404) {
                if ($e->retryable() && $this->attempts() < $this->tries) {
                    $this->release(max($e->retryAfter ?? 0, $this->backoff()[$this->attempts() - 1] ?? 180));
                }

                return; // sin permiso o sin respuesta: se vuelve a preguntar al abrir el chat
            }
            $quoted = [];
        }
        DB::transaction(function () use ($message, $quoted): void {
            $row = Message::query()->whereKey($message->id)->lockForUpdate()->first();
            $row?->forceFill(['payload' => ['quoted' => $quoted] + (array) $row->payload])->save();
        });
        $conversation = $quoted !== [] && $message->conversation_id !== null ? Conversation::query()->find($message->conversation_id) : null;
        if ($conversation !== null) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'media', $conversation->assignee_id));
        }
    }
}
