<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Channels\Drivers\ImaginaWhatsDriver;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsClient;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Coexistence\RecordBusinessAppEcho;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Trae de Imagina Whats lo que el equipo le escribió a este cliente por fuera de la plataforma (desde la app de
 * WhatsApp, WhatsApp Web o Imagina Whats) en los últimos días (`GET /messages`, permiso `wa.read`) y lo suma al chat
 * como «Desde la app de WhatsApp» (0.8.1). Cubre lo que no llegó por webhook y los chats que quedaron «en espera»
 * aunque ya los habían respondido. Repetirlo no duplica nada (la clave es el ID del mensaje en Imagina Whats).
 *
 * Lo despachan abrir un chat de Imagina Whats en la bandeja (como mucho una vez cada 90 s por chat) y
 * `igr:imagina-whats:sync-replies` (cada 10 minutos, los chats que esperan respuesta).
 *
 * Único por conversación (0.42.0): con la cola atrasada, la vuelta de cada 10 minutos y abrir el chat no apilan
 * revisiones repetidas del mismo chat (cada una es una llamada a la API de Imagina Whats).
 */
final class SyncImaginaWhatsReplies implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Días hacia atrás que se revisan. */
    public const DAYS = 7;

    public int $tries = 1;

    public int $timeout = 60;

    /** Respaldo del candado de único si el proceso muere sin soltarlo: lo que tarda en volver la vuelta de cada 10 minutos. */
    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue, public string $conversationId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return RedisKey::for($this->workspaceIdValue, 'iwsync:'.$this->conversationId);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(RecordBusinessAppEcho $echoes): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        $account = $conversation !== null ? ChannelAccount::query()->find($conversation->channel_account_id) : null;
        if ($conversation === null || $account === null || $account->provider !== ChannelAccount::IMAGINA_WHATS || ! $account->isActive()) {
            return;
        }
        $client = ImaginaWhatsClient::for($account);
        $contact = Contact::query()->find($conversation->contact_id);
        $phone = $contact !== null ? (string) ($contact->phone ?? '') : '';
        if ($client === null || $phone === '') {
            return;
        }
        try {
            $rows = $client->messages(['direction' => 'out', 'to' => $phone, 'since' => CarbonImmutable::now()->subDays(self::DAYS)->toIso8601String(), 'limit' => 50]);
        } catch (ImaginaWhatsError $e) {
            // Sin permiso de lectura (`wa.read`), sin conexión o con límite: queda para la próxima vez.
            Log::info('igr.messaging.iw_sync_skipped', ['account' => $account->id, 'code' => $e->errorCode]);

            return;
        }
        $digits = ltrim($phone, '+');
        // Del más viejo al más nuevo, para que el chat quede en orden y la última respuesta sea la que cuenta.
        foreach (array_reverse($rows) as $row) {
            $echo = ImaginaWhatsDriver::echoFrom($row, $account->identity !== null ? (string) $account->identity : null);
            if ($echo !== null && $echo->phone === $digits) {
                $echoes->handle($account, $echo, onlyExisting: true);
            }
        }
    }
}
