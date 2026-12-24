<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Outcomes\ClosedChats;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;

/**
 * Qué filtros de la lista de chats tienen sentido en este negocio (0.59.2): la bandeja solo ofrece lo que existe.
 *
 * - `channels`: los canales de chat con una cuenta conectada (activa, en pausa o con error), en el orden de `CHANNELS`.
 *   Una cuenta desconectada no cuenta: sus chats siguen en «Cualquier canal».
 * - `intents`: las intenciones que ya tiene algún chat (`INTENTS`); sin clasificar nada, el filtro no aparece.
 * - `quality`: hay chats calificados (la «Nota baja» sirve).
 * - `ai`: algún chat lo atiende o lo atendió la IA (la vista «Con IA»).
 * - `personal`: hay chats de familia, amigos, equipo o proveedores (la vista «No son clientes»).
 * - `outcomes` (0.88.0): cómo terminó ya algún chat, con `none` si alguno se cerró sin decirlo.
 *
 * Es de todo el negocio, no de lo que ve cada persona: solo dice si una opción puede traer algo. En caché `TTL` segundos.
 */
final class InboxFilterOptions
{
    public const CHANNELS = [Channel::WhatsApp, Channel::Messenger, Channel::Instagram, Channel::Web];

    public const INTENTS = ['purchase', 'support', 'complaint', 'personal', 'other'];

    public const TTL = 60;

    /**
     * @return array{channels: list<string>, intents: list<string>, quality: bool, ai: bool, personal: bool, outcomes: list<string>}
     */
    public function for(Workspace $workspace): array
    {
        /** @var array{channels: list<string>, intents: list<string>, quality: bool, ai: bool, personal: bool, outcomes: list<string>} */
        return Cache::remember("ws:{$workspace->id}:inbox:filter-options", self::TTL, fn (): array => $this->compute($workspace));
    }

    /**
     * @return array{channels: list<string>, intents: list<string>, quality: bool, ai: bool, personal: bool, outcomes: list<string>}
     */
    private function compute(Workspace $workspace): array
    {
        $values = array_map(fn (Channel $c): string => $c->value, self::CHANNELS);
        $connected = ChannelAccount::query()->whereIn('channel', $values)->whereIn('status', [...ChannelAccount::CONNECTED, 'paused', 'error'])
            ->distinct()->pluck('channel')->map(fn ($c): string => $c instanceof Channel ? $c->value : (string) $c)->all();
        $intents = Conversation::query()->whereIn('intent', self::INTENTS)->distinct()->pluck('intent')->map(fn ($i): string => (string) $i)->all();

        return [
            'channels' => array_values(array_intersect($values, $connected)),
            'intents' => array_values(array_intersect(self::INTENTS, $intents)),
            'quality' => ConversationScore::query()->where('latest', true)->exists(),
            'ai' => Conversation::query()->whereIn('ai_mode', ['assist', 'auto'])->exists(),
            'personal' => Conversation::query()->whereIn('contact_id', ContactRelationship::nonBusinessIds())->exists(),
            'outcomes' => [...CloseOutcomes::used($workspace->id), ...(Conversation::query()->whereNotNull('outcome_at')->whereNull('outcome')->exists() ? [ClosedChats::NONE] : [])],
        ];
    }
}
