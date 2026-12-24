<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\OpenChat;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Los mensajes que entraron y quedaron sin chat (0.75.0): se guardaban, pero nadie los veía en la bandeja. Cada uno se une al
 * chat de esa persona con esa cuenta (o abre uno) con su hora de verdad. No despierta a la IA ni manda avisos: puede ser algo
 * de hace semanas, y lo que hay que hacer es que el equipo lo vea. Se puede repetir: un mensaje ya unido no se toca.
 *
 * La primera vez revisa toda la historia del negocio y después solo los últimos días.
 */
final class RecoverInboundWithoutChat
{
    public const BATCH = 500;

    public const RECENT_DAYS = 3;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** Cuántos mensajes quedaron en un chat (hasta `BATCH` por vuelta). */
    public function handle(Workspace $workspace): int
    {
        return $this->current->run($workspace, function () use ($workspace): int {
            $mark = RedisKey::for($workspace->id, 'inbound:recovered');
            $all = Cache::get($mark) === null;
            // Un correo se guarda siempre con su chat, y cuál le toca depende de su hilo (0.96.0).
            $channels = array_values(array_map(fn (Channel $c) => $c->value, array_filter(Channel::cases(), fn (Channel $c) => $c->isConversational() && $c !== Channel::Email)));
            $messages = Message::query()->where('direction', 'in')->whereNull('conversation_id')->whereIn('channel', $channels)
                ->when(! $all, fn ($q) => $q->where('created_at', '>=', now()->subDays(self::RECENT_DAYS)))
                // Lo de hace un momento puede estar entrando todavía.
                ->where('created_at', '<=', now()->subMinutes(5))
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('contacts')->whereColumn('contacts.id', 'messages.contact_id')->whereNull('contacts.deleted_at'))
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('channel_accounts')->whereColumn('channel_accounts.id', 'messages.channel_account_id'))
                ->orderBy('created_at')->limit(self::BATCH)->get();
            foreach ($messages as $message) {
                $this->recover($message);
            }
            if ($all && $messages->count() < self::BATCH) {
                Cache::forever($mark, 1);
            }

            return $messages->count();
        });
    }

    private function recover(Message $message): void
    {
        $contact = Contact::query()->find($message->contact_id);
        for ($hops = 0; $contact !== null && is_string($contact->getAttribute('merged_into_id')) && $hops < 5; $hops++) {
            $contact = Contact::query()->find($contact->getAttribute('merged_into_id'));
        }
        $account = ChannelAccount::query()->find($message->channel_account_id);
        if ($contact === null || $account === null) {
            return;
        }
        DB::transaction(function () use ($message, $contact, $account): void {
            $chat = OpenChat::for($account, $contact->id);
            // Sin cambiar `updated_at` del mensaje ni disparar nada: solo le faltaba su chat.
            if (Message::query()->whereKey($message->id)->whereNull('conversation_id')->toBase()->update(['conversation_id' => $chat->id]) === 0) {
                return;
            }
            $at = CarbonImmutable::instance($message->queued_at ?? $message->created_at ?? now());
            if ($chat->last_inbound_at === null || $chat->last_inbound_at->lessThan($at)) {
                $chat->fill(['last_inbound_at' => $at, 'window_expires_at' => $at->addDay()]);
            }
            if ($chat->last_message_at === null || $chat->last_message_at->lessThan($at)) {
                $chat->fill(['last_message_at' => $at]);
            }
            // Nadie le ha escrito desde entonces: queda sin leer y esperando respuesta.
            if ($chat->status !== 'closed' && ($chat->last_outbound_at === null || $chat->last_outbound_at->lessThan($at))) {
                $chat->fill(['unread_count' => (int) $chat->unread_count + 1, 'opened_at' => $chat->opened_at ?? $at, 'awaiting_since' => $chat->awaiting_since ?? $at]);
            }
            $chat->save();
        }, 3);
    }
}
