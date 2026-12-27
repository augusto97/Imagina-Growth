<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Brief;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Email\Mailbox\MailIdentity;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistantWords;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Close\ChatReading;
use App\Domain\Services\Leads\Close\LeadProposals;
use App\Domain\Services\Leads\Listeners\ChatLeadListener;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «La ficha se completa sola» (M18): con lo que el cliente escribe en la bandeja
 * (WhatsApp, Messenger, Instagram o el chat de la web) la IA llena la ficha del lead abierto del
 * contacto, y la ciudad del contacto si no la tenía. Si no hay lead y el cliente
 * quiere comprar o contratar, lo crea con la misma regla de los leads de los chats
 * (ChatLeadListener: origen = el canal, `whatsapp`, `messenger` o `instagram`;
 * referencia = la conversación; se apaga en Ajustes).
 *
 * Nunca pisa lo que editó una persona (LeadBrief::merge) y solo guarda valores que
 * aparecen en lo que escribió el cliente. Corre en la cola `ai` con el espacio de
 * trabajo activo; la historia del lead guarda qué campos cambió, no los valores.
 *
 * Con la misma lectura (0.92.0) quedan en qué va el lead y lo que se propone para cerrarlo (`Close\LeadProposals::remember`).
 */
final class UpdateLeadBrief
{
    /** Mensajes de la conversación que se leen (los más recientes, de los últimos 30 días). */
    public const HISTORY = 30;

    public function __construct(
        private readonly BriefExtractor $extractor,
        private readonly LeadIntake $intake,
        private readonly Entitlements $entitlements,
    ) {}

    /** @return list<string> los campos que cambiaron */
    public function fromConversation(Workspace $workspace, Conversation $conversation): array
    {
        $settings = LeadSettings::for($workspace->id);
        if (! $settings->ai_brief || ! $this->entitlements->allows($workspace, 'services')) {
            return [];
        }
        $channel = ChannelAccount::query()->find($conversation->channel_account_id)->channel ?? null;
        $origin = $channel instanceof Channel ? ChatLeadListener::originFor($channel->value) : null;
        if ($origin === null) {
            return [];
        }
        [$transcript, $lastInbound] = $this->transcript($conversation);
        if ($lastInbound === null) {
            return [];
        }
        $lead = self::openLead($conversation->contact_id);
        // Sin lead se crea uno desde el chat (con la misma regla de ChatLeadListener:
        // el modo de «Crear leads de los chats» y nunca de familia, amigos, equipo o proveedores), pero no de una
        // conversación de soporte, queja, baja o personal: ahí no vale la pena llamar al modelo.
        $chatMode = $lead === null ? app(ChatLeadListener::class)->chatLeadMode($workspace, $conversation) : null;
        if ($lead === null && ($chatMode === null || in_array($conversation->intent, ['support', 'complaint', 'optout', 'personal'], true))) {
            return [];
        }
        $contact = Contact::query()->find($conversation->contact_id);
        $result = $this->extractor->extract($workspace->id, $transcript, $workspace->name, ChatReading::for($workspace, $lead, $contact));
        if ($result === null) {
            return [];
        }
        if ($lead === null) {
            $wantsToBuy = $result['purchase'] || $conversation->intent === 'purchase';
            if (! $wantsToBuy) {
                return [];
            }
            if ($chatMode === 'suggest') {
                ChatLeadListener::suggest($conversation);

                return [];
            }
            $id = $this->intake->capture(new LeadIntakeInput(
                workspaceId: $workspace->id, contactId: $conversation->contact_id, origin: $origin, originRef: $conversation->id, source: ['channel' => $origin],
            ));
            $lead = $id !== null ? Lead::query()->find($id) : null;
            if ($lead === null || ! $lead->isOpen()) {
                return [];
            }
        }
        $found = [];
        foreach ($result['fields'] as $key => $item) {
            $found[$key] = array_filter(['value' => $item['value'], 'quote' => $item['quote'], 'reason' => $item['reason'] ?? null], fn ($v) => $v !== null);
        }
        /** @var array<string, array{value: string, quote: string, reason?: string}> $found */
        // Hasta dónde se leyó: un mensaje posterior deja vieja la línea de «en qué va».
        $until = CarbonImmutable::instance($transcript[count($transcript) - 1]['at'])->max($conversation->last_inbound_at ?? $transcript[0]['at']);

        return DB::transaction(function () use ($lead, $found, $result, $lastInbound, $until): array {
            // La IA tardó: mientras tanto alguien pudo editar la ficha o mover el lead.
            $fresh = Lead::query()->lockForUpdate()->find($lead->id);
            if ($fresh === null || ! $fresh->isOpen()) {
                return [];
            }
            LeadProposals::remember($fresh, $result['reading'] ?? null, $until);

            return $this->save($fresh, $found, $result['discarded'], $lastInbound);
        });
    }

    /**
     * @param  array<string, array{value: string, quote: string, reason?: string}>  $found
     * @param  list<string>  $discarded
     * @return list<string>
     */
    private function save(Lead $lead, array $found, array $discarded, Message $lastInbound): array
    {
        [$brief, $changed] = LeadBrief::merge($lead->brief, $found, now()->toIso8601String(), PrefixedId::encode(Message::ID_PREFIX, $lastInbound->id));
        if ($changed === []) {
            $lead->isDirty() && $lead->save();

            return [];
        }
        $city = in_array('city', $changed, true) ? LeadBrief::value($brief, 'city') : null;
        if ($city !== null) {
            $contact = Contact::query()->find($lead->contact_id);
            $current = $contact?->getAttribute('city');
            if ($contact !== null && (! is_string($current) || trim($current) === '')) {
                $contact->forceFill(['city' => mb_substr($city, 0, 80)])->save();
                $brief['city']['contact'] = true; // la puso la IA: en los datos de la etapa se confirma (0.92.0)
            }
        }
        $lead->brief = $brief;
        $lead->brief_updated_at = now();
        if ($lead->service === null && in_array('need', $changed, true)) {
            $lead->service = mb_substr((string) LeadBrief::value($brief, 'need'), 0, 160);
        }
        $lead->save();
        LeadActivity::log($lead, 'brief', 'ai', ['fields' => $changed, 'discarded' => $discarded]);

        return $changed;
    }

    /** @return Lead|null el lead abierto más reciente del contacto */
    public static function openLead(string $contactId): ?Lead
    {
        return Lead::query()->where('contact_id', $contactId)->whereNull('won_at')->whereNull('lost_at')->orderByDesc('created_at')->first();
    }

    /**
     * La conversación en texto, del mensaje más viejo al más nuevo, y el último entrante. Lo que contestó otro asistente
     * conectado al número (0.87.0) va aparte: no lo dijo el negocio.
     *
     * @return array{0: list<array{role: 'customer'|'business'|'other', text: string, at: CarbonImmutable}>, 1: Message|null}
     */
    public function transcript(Conversation $conversation): array
    {
        $rows = MailIdentity::theirs($conversation, Message::query()->where('conversation_id', $conversation->id)->where('created_at', '>=', now()->subDays(30))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse()->values());
        $out = [];
        $last = null;
        foreach ($rows as $m) {
            $text = trim((string) (((array) $m->payload)['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $inbound = $m->direction === 'in';
            $out[] = ['role' => $inbound ? 'customer' : (OtherAssistantWords::wrote($m) ? 'other' : 'business'), 'text' => $text, 'at' => CarbonImmutable::instance($m->created_at ?? now())];
            if ($inbound) {
                $last = $m;
            }
        }

        return [$out, $last];
    }
}
