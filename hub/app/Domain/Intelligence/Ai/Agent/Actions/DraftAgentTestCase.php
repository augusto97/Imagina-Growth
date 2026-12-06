<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * De dónde salen los casos de prueba además de escribirlos a mano (0.18.0, inteligencia.md §6.14):
 *
 * - `fromChat`: «Guardar como caso de prueba» en la bandeja, en la revisión de un turno y en «Por revisar» →
 *   «Experiencia». Toma los últimos mensajes del cliente (hasta el que se marcó, si hay) sin correos, teléfonos ni su
 *   nombre, y la situación del chat (canal, cliente nuevo o que vuelve, si llegó de un anuncio). Es un borrador: el dueño
 *   escribe lo que espera y lo guarda.
 * - `suggest` (función `agent_test_suggest`, en cola con `Jobs\SuggestAgentTestCases`): casos desde la ficha, los
 *   procedimientos publicados y los temas frecuentes de los chats, sin datos de clientes. Cada cifra debe estar en la
 *   ficha o los procedimientos (`NumberValidator`). Llegan `suggested`: no corren hasta que el dueño los acepta.
 */
final class DraftAgentTestCase
{
    public const FEATURE = 'agent_test_suggest';

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers) {}

    /**
     * @return array{name: string, messages: list<string>, situation: array<string, string>, criteria: list<array{kind: string, text: string}>, origin: string, conversation: string}
     */
    public function fromChat(Conversation $conversation, ?string $untilMessageId = null): array
    {
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $names = array_values(array_filter(array_map(fn ($n) => trim((string) $n), [$contact?->first_name, $contact?->last_name]), fn (string $n) => mb_strlen($n) >= 3));
        $query = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in');
        if ($untilMessageId !== null) {
            $query->where('id', '<=', $untilMessageId);
        }
        $rows = $query->orderByDesc('id')->limit(12)->get()->reverse()->values();
        $messages = [];
        foreach ($rows as $m) {
            $text = trim(SharedContent::describe((array) $m->payload));
            if ($text === '') {
                continue;
            }
            $text = (string) PiiScrubber::scrub($text);
            foreach ($names as $name) {
                $text = (string) preg_replace('/\b'.preg_quote($name, '/').'\b/iu', '[cliente]', $text);
            }
            $messages[] = mb_substr($text, 0, AgentTestCase::MESSAGE_MAX);
        }
        $messages = array_slice($messages, -max(1, min(AgentTestCase::MESSAGES_MAX, (int) config('igr-ai.tests.chat_messages', 3))));
        if ($messages === []) {
            throw ValidationException::withMessages(['conversation' => __('Este chat no tiene mensajes del cliente para armar un caso de prueba.')]);
        }
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $channel = $account?->channel instanceof Channel ? $account->channel->value : 'whatsapp';
        $situation = ['channel' => in_array($channel, AgentConditions::CHANNELS, true) ? $channel : 'whatsapp',
            'customer' => (int) ($contact?->getAttribute('orders_count') ?? 0) > 0 ? 'returning' : 'new',
            'source' => AgentConditions::cameFromAd($conversation) ? 'ad' : 'other'];
        $score = ConversationScore::query()->where('conversation_id', $conversation->id)->where('latest', true)->first();
        $topic = $score?->topic_id !== null ? ConversationTopic::query()->find($score->topic_id) : null;
        $name = $topic !== null ? $topic->name : Str::limit($messages[0], 60, '…');

        return ['name' => mb_substr($name, 0, AgentTestCase::NAME_MAX), 'messages' => $messages, 'situation' => $situation, 'criteria' => [],
            'origin' => 'chat', 'conversation' => $conversation->publicId()];
    }

    /**
     * Casos sugeridos por la IA: cuántos quedaron por revisar, o null si la IA no respondió.
     */
    public function suggest(Workspace $workspace, ?string $userId): ?int
    {
        $max = (int) config('igr-ai.tests.suggest_max', 5);
        $pending = AgentTestCase::query()->where('workspace_id', $workspace->id)->where('status', 'suggested')->count();
        if ($pending >= $max) {
            return 0;
        }
        $view = AgentConfig::published($workspace->id);
        $profile = array_map(fn (string $t) => mb_substr((string) PiiScrubber::scrub($t), 0, 800), $view->settings->profileTexts());
        $procedures = array_map(fn ($p) => $p->key.' · '.$p->name.': '.$p->trigger.($p->handoff ? ' (Pasa a una persona si: '.$p->handoff.')' : ''), $view->procedures);
        $topics = ConversationTopic::query()->where('workspace_id', $workspace->id)->whereNull('merged_into_id')->where('last_seen_at', '>=', now()->subDays(30))
            ->orderByDesc('last_seen_at')->limit(15)->pluck('name')->all();
        $existing = AgentTestCase::query()->where('workspace_id', $workspace->id)->orderByDesc('created_at')->limit(60)->pluck('name')->all();
        if ($profile === [] && $procedures === [] && $topics === []) {
            return 0;
        }
        $prompt = ($profile !== [] ? "# Ficha del negocio\n".implode("\n", array_map(fn (string $k, string $t) => $k.': '.$t, array_keys($profile), $profile))."\n\n" : '')
            .($procedures !== [] ? "# Procedimientos (clave · nombre: cuándo aplica)\n- ".implode("\n- ", $procedures)."\n\n" : '')
            .($topics !== [] ? "# Temas frecuentes de los chats\n- ".implode("\n- ", $topics)."\n\n" : '')
            .($existing !== [] ? "# Casos que ya tiene (no los repitas)\n- ".implode("\n- ", $existing)."\n\n" : '')
            .'Propón hasta '.($max - $pending).' casos de prueba.';
        try {
            $result = $this->ai->generate(AiRequest::ask($workspace->id, self::FEATURE, self::system(), $prompt, self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json) || ! is_array($json['casos'] ?? null)) {
            return null;
        }
        $facts = [...array_values($profile), ...$procedures, ...array_map(fn ($p) => $p->steps, $view->procedures)];
        $keys = array_map(fn ($p) => $p->key, $view->procedures);
        $saved = 0;
        foreach ($json['casos'] as $c) {
            if (! is_array($c) || $saved >= $max - $pending) {
                continue;
            }
            $messages = array_values(array_filter(array_map(fn ($m) => mb_substr(trim((string) PiiScrubber::scrub((string) $m)), 0, AgentTestCase::MESSAGE_MAX),
                (array) ($c['mensajes'] ?? [])), fn (string $m) => $m !== ''));
            $criteria = [
                ...array_map(fn ($t) => ['kind' => 'must', 'text' => mb_substr(trim((string) $t), 0, AgentTestCase::CRITERION_MAX)], (array) ($c['debe'] ?? [])),
                ...array_map(fn ($t) => ['kind' => 'must_not', 'text' => mb_substr(trim((string) $t), 0, AgentTestCase::CRITERION_MAX)], (array) ($c['no_debe'] ?? [])),
            ];
            $criteria = array_slice(array_values(array_filter($criteria, fn (array $x) => mb_strlen($x['text']) >= 3)), 0, AgentTestCase::CRITERIA_MAX);
            $name = mb_substr(trim((string) ($c['nombre'] ?? '')), 0, AgentTestCase::NAME_MAX);
            if ($name === '' || $messages === [] || $criteria === []) {
                continue;
            }
            // Las cifras deben estar en la ficha o en los procedimientos: lo que no, queda por fuera.
            if (! $this->numbers->validate(implode("\n", [...$messages, ...array_column($criteria, 'text')]), $facts)->ok()) {
                continue;
            }
            $handoff = match ($c['traspaso'] ?? null) {
                'si' => true, 'no' => false, default => null,
            };
            $procedure = in_array($c['procedimiento'] ?? null, $keys, true) ? (string) $c['procedimiento'] : null;
            AgentTestCase::query()->create(['workspace_id' => $workspace->id, 'name' => $name, 'messages' => array_slice($messages, 0, AgentTestCase::MESSAGES_MAX),
                'criteria' => $criteria, 'situation' => null, 'expect' => ['handoff' => $handoff, 'procedure' => $procedure, 'tools' => []],
                'status' => 'suggested', 'origin' => 'ai', 'created_by' => $userId, 'updated_by' => $userId]);
            $saved++;
        }

        return $saved;
    }

    public static function system(): string
    {
        return <<<'TXT'
Propones casos de prueba para el agente con IA que atiende los chats de un negocio en LATAM. Un caso es lo que escribiría un cliente (uno a tres mensajes cortos, como en WhatsApp) y lo que se espera del agente.

Cada caso tiene:
- nombre: corto, la situación en palabras del negocio (hasta 80 caracteres).
- mensajes: lo que escribe el cliente, en orden, informal y realista.
- debe: frases cortas que empiezan con un verbo de lo que el agente debe hacer («Preguntar el número del pedido», «Dar el horario de atención»).
- no_debe: lo que el agente no debe hacer («Prometer un reembolso», «Inventar un precio»).
- traspaso: «si» si debe pasar el chat a una persona, «no» si debe resolverlo solo, «no_importa» si da igual.
- procedimiento: la clave del procedimiento que debería abrir, o vacío.

Reglas:
- Cubre lo que más importa: las situaciones de los procedimientos, los temas frecuentes y los límites (algo que el agente no sabe, un cliente molesto, una pregunta fuera del negocio).
- Nunca escribas nombres, teléfonos, correos, direcciones ni números de pedido reales.
- Solo usa cifras que aparezcan en la ficha o en los procedimientos.
- No repitas los casos que ya tiene el negocio.
- Español neutro.
TXT;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'casos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'nombre' => ['type' => 'string'],
                            'mensajes' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'debe' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'no_debe' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'traspaso' => ['type' => 'string', 'enum' => ['si', 'no', 'no_importa']],
                            'procedimiento' => ['type' => 'string'],
                        ],
                        'required' => ['nombre', 'mensajes', 'debe', 'no_debe', 'traspaso', 'procedimiento'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['casos'],
            'additionalProperties' => false,
        ];
    }
}
