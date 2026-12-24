<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Data;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistantWords;
use App\Domain\Messaging\Support\SharedContent;
use Illuminate\Support\Facades\DB;

/**
 * Lo que el clasificador de entrantes sabe además del mensaje (lote 0.4.2): las últimas líneas de la conversación (sin
 * correos ni teléfonos) y hechos del contacto, sin su nombre: si compró, si tiene citas o leads, su relación con el
 * negocio, cómo llegó y si vino de la libreta de WhatsApp Business. Así «¿cómo estás, mija?» de la mamá del dueño no se
 * lee como un cliente, y «¿y el otro precio?» de quien ya preguntó por un producto sí.
 */
final class ClassificationContext
{
    public const LINES = 6;

    /**
     * @param  list<array{from: 'cliente'|'negocio'|'otro asistente (no es del negocio)', text: string}>  $lines
     * @param  array<string, mixed>  $contact
     */
    public function __construct(public readonly array $lines = [], public readonly array $contact = []) {}

    /** Corre con el espacio de trabajo activo. */
    public static function for(?Conversation $conversation, ?Contact $contact, ?string $exceptMessageId = null): self
    {
        $lines = [];
        if ($conversation !== null) {
            $messages = Undelivered::said(Message::query()->where('conversation_id', $conversation->id))
                ->when($exceptMessageId !== null, fn ($q) => $q->where('id', '!=', $exceptMessageId))
                ->latest('created_at')->latest('id')->limit(self::LINES)->get(['direction', 'payload', 'source_type'])->reverse();
            foreach ($messages as $m) {
                $text = is_array($m->payload) ? SharedContent::forAi($m->payload) : '';
                if ($text !== '') {
                    $from = $m->direction === 'in' ? 'cliente' : (OtherAssistantWords::wrote($m) ? 'otro asistente (no es del negocio)' : 'negocio');
                    $lines[] = ['from' => $from, 'text' => mb_substr((string) PiiScrubber::scrub($text), 0, 300)];
                }
            }
        }
        $facts = [];
        if ($contact !== null) {
            $source = (array) ($contact->getAttribute('first_source') ?? []);
            $relationship = $contact->getAttribute('relationship');
            $facts = [
                // Un tipo propio va con el nombre que le puso el negocio («Distribuidor»), no con su clave.
                'relacion' => is_string($relationship) ? (ContactRelationship::custom()[$relationship]['name'] ?? $relationship) : null,
                'pedidos' => (int) ($contact->getAttribute('orders_count') ?? 0),
                'citas' => DB::table('appointments')->where('workspace_id', $contact->workspace_id)->where('contact_id', $contact->id)->count(),
                'leads' => DB::table('leads')->where('workspace_id', $contact->workspace_id)->where('contact_id', $contact->id)->count(),
                'llego_por' => is_string($source['channel'] ?? null) ? $source['channel'] : null,
                'de_la_libreta_de_whatsapp_business' => ($source['via'] ?? null) === 'whatsapp_business_app',
            ];
        }

        return new self($lines, $facts);
    }

    /** Una huella para la caché: el mismo texto con otro contexto se vuelve a clasificar. */
    public function fingerprint(): string
    {
        return md5((string) json_encode([$this->lines, $this->contact]));
    }

    public function isEmpty(): bool
    {
        return $this->lines === [] && $this->contact === [];
    }
}
