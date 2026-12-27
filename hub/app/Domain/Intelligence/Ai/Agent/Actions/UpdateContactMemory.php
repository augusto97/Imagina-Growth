<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Agent\Support\AgentMemory;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Messaging\Email\Mailbox\MailIdentity;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistantWords;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Services\Leads\Brief\LeadBrief;
use Throwable;

/**
 * Actualiza lo que el agente recuerda de una persona con la conversación (0.12.0, función `agent_memory`, económica;
 * inteligencia.md §6.9). La IA devuelve la lista completa de datos con la frase del cliente que respalda cada uno y lo
 * que quedó pendiente; aquí solo queda lo que se puede comprobar:
 *
 * - Cada dato nuevo necesita una frase que esté, tal cual, en un mensaje del cliente de esta conversación y que comparta
 *   al menos una palabra con el dato; uno de antes se conserva si vuelve con su misma frase.
 * - Las cifras de un dato deben estar en lo que escribió el cliente; las de lo pendiente, en la conversación.
 * - Sin correos ni teléfonos (PiiScrubber) y nada que la IA devuelva tapado.
 *
 * Sin IA o si falla, la memoria queda como estaba (nunca se inventa nada para llenarla).
 */
final class UpdateContactMemory
{
    public const FEATURE = 'agent_memory';

    private const HISTORY = 30;

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers) {}

    public function fromConversation(Conversation $conversation): ?ContactMemory
    {
        if ($conversation->contact_id === null) {
            return null;
        }
        $settings = AgentSettings::current($conversation->workspace_id);
        if (! $settings->enabled || ! $settings->learningRules()['memory'] || ! $this->ai->available($conversation->workspace_id)) {
            return null;
        }
        $owner = (string) AgentMemory::ownerId($conversation->contact_id);
        $memory = ContactMemory::query()->where('contact_id', $owner)->first();
        $rows = MailIdentity::theirs($conversation, Undelivered::said(Message::query()->where('conversation_id', $conversation->id))->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::HISTORY)->get()->reverse()->values());
        $lastIn = $rows->filter(fn (Message $m) => $m->direction === 'in')->last();
        // Nada nuevo de la persona desde la última vez que la leyó.
        if ($lastIn === null || ($memory !== null && $memory->last_message_id !== null && $memory->conversation_id === $conversation->id && strcmp((string) $lastIn->id, (string) $memory->last_message_id) <= 0)) {
            return $memory;
        }
        $lines = [];
        $customer = [];
        $all = [];
        foreach ($rows as $m) {
            $text = trim(SharedContent::forAi((array) $m->payload));
            if ($text === '') {
                continue;
            }
            // Lo que contestó otro asistente (0.87.0) se lee, pero no respalda una cifra de lo pendiente: no lo prometió el negocio.
            $other = OtherAssistantWords::wrote($m);
            if (! $other) {
                $all[] = $text;
            }
            if ($m->direction === 'in') {
                $customer[] = $text;
            }
            $who = $other ? OtherAssistantWords::SPEAKER : ($m->direction === 'in' ? 'Cliente' : 'Negocio');
            $lines[] = $who.': '.PiiScrubber::scrub(mb_substr($text, 0, 800));
        }
        if ($rows->contains(OtherAssistantWords::wrote(...))) {
            $lines[] = OtherAssistantWords::NOTE;
        }
        if ($customer === []) {
            return $memory;
        }
        /** @var list<array{text: string, quote: string}> $before */
        $before = array_values(array_filter((array) ($memory->facts ?? []), 'is_array'));
        $known = $before === [] ? '(nada todavía)' : implode("\n", array_map(fn (array $f) => '- '.($f['text'] ?? '').' (frase: «'.($f['quote'] ?? '').'»)', $before));
        $prompt = "Lo que ya sabías del cliente:\n{$known}\n\nConversación (la última línea es lo más reciente):\n".mb_substr(implode("\n", $lines), -9000);
        try {
            $result = $this->ai->generate(AiRequest::ask($conversation->workspace_id, self::FEATURE, self::system(), $prompt, self::schema()));
        } catch (AiUnavailable) {
            return $memory;
        } catch (Throwable $e) {
            report($e);

            return $memory;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json)) {
            return $memory;
        }

        $facts = $this->facts(is_array($json['datos'] ?? null) ? $json['datos'] : [], $before, $customer);
        $pending = $this->pending((string) ($json['pendiente'] ?? ''), $all);
        $memory ??= new ContactMemory(['workspace_id' => $conversation->workspace_id, 'contact_id' => $owner]);
        $memory->fill(['facts' => $facts, 'pending' => $pending, 'conversation_id' => $conversation->id, 'last_message_id' => $lastIn->id])->save();

        return $memory;
    }

    /**
     * @param  array<mixed>  $items
     * @param  list<array{text: string, quote: string}>  $before
     * @param  list<string>  $customer
     * @return list<array{text: string, quote: string}>
     */
    private function facts(array $items, array $before, array $customer): array
    {
        $beforeQuotes = [];
        foreach ($before as $f) {
            $beforeQuotes[LeadBrief::normalize((string) ($f['quote'] ?? ''))] = true;
        }
        $out = [];
        $seen = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $text = self::clean((string) ($item['dato'] ?? ''), ContactMemory::FACT_CHARS);
            $quote = trim(mb_substr(trim((string) ($item['frase'] ?? '')), 0, LeadBrief::QUOTE_MAX));
            if ($text === null || $quote === '') {
                continue;
            }
            $kept = isset($beforeQuotes[LeadBrief::normalize($quote)]);
            $grounded = $kept || collect($customer)->contains(fn (string $c) => LeadBrief::containsWords($c, $quote));
            // El dato tiene que hablar de lo que dice la frase (una palabra en común) y sus cifras salir del cliente.
            $related = array_intersect(self::stems($text), self::stems($quote)) !== [];
            $numbersOk = $this->numbers->validate($text, [implode("\n", [...$customer, ...array_keys($beforeQuotes), $quote])])->ok();
            $key = LeadBrief::normalize($text);
            if (! $grounded || ! $related || ! $numbersOk || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['text' => $text, 'quote' => $quote];
        }

        return array_slice($out, -ContactMemory::MAX_FACTS);
    }

    /** @param list<string> $all */
    private function pending(string $text, array $all): ?string
    {
        $text = self::clean($text, ContactMemory::FACT_CHARS);
        if ($text === null || ! $this->numbers->validate($text, [implode("\n", $all)])->ok()) {
            return null;
        }

        return $text;
    }

    /** Sin correos ni teléfonos, en una línea y recortado; null si queda vacío o la IA devolvió algo tapado. */
    private static function clean(string $text, int $max): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $scrubbed = (string) PiiScrubber::scrub($text);
        if ($text === '' || $scrubbed !== $text || str_contains($text, '[')) {
            return null;
        }

        return mb_substr($text, 0, $max);
    }

    /** @return list<string> */
    private static function stems(string $text): array
    {
        return array_map(fn (string $t) => mb_substr($t, 0, 5), KnowledgeText::terms($text));
    }

    public static function system(): string
    {
        return 'Llevas las notas de un asesor de ventas de un negocio de Latinoamérica sobre un cliente. Lees lo que ya sabías y la conversación, '
            .'y devuelves la lista completa y actualizada de lo que se sabe del cliente por lo que él mismo escribió: qué busca o necesita y para qué, '
            .'lo que ya respondió a las preguntas del negocio (por ejemplo, si ya tiene página o empieza desde cero), preferencias, objeciones, cantidades o plazos que dio. '
            .'Cada dato en una frase corta en tercera persona («Quiere una página informativa», «Empieza desde cero, todavía no tiene página»). '
            .'Una respuesta corta del cliente («desde cero», «informativo», «el martes») contesta la pregunta que el negocio le acababa de hacer: anótala con ese sentido. '
            .'frase: el fragmento exacto del mensaje del cliente que respalda el dato, copiado tal cual. '
            .'Conserva los datos de antes que sigan valiendo, con su misma frase, y cambia los que el cliente corrigió. '
            .'Nunca anotes nombres, correos, teléfonos, direcciones ni documentos; no deduzcas lo que el cliente no dijo y nada de lo que dijo el Negocio es un dato del cliente. '
            .'Máximo 12 datos, los más útiles para atenderlo y venderle. '
            .'pendiente: en una frase, lo que el negocio quedó de hacer o lo que falta para avanzar (por ejemplo «Enviarle los planes de página informativa»); vacío si no queda nada.';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'datos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['dato' => ['type' => 'string'], 'frase' => ['type' => 'string']],
                        'required' => ['dato', 'frase'],
                        'additionalProperties' => false,
                    ],
                ],
                'pendiente' => ['type' => 'string'],
            ],
            'required' => ['datos', 'pendiente'],
            'additionalProperties' => false,
        ];
    }
}
